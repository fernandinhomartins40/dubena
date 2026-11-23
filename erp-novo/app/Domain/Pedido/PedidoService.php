<?php

namespace App\Domain\Pedido;

use App\Domain\Auditoria\RegistroAcao;
use App\Domain\Cobranca\PagamentoOnlineDoPedido;
use App\Domain\Estoque\EstoqueService;
use App\Domain\Financeiro\FinanceiroService;
use App\Domain\Fiscal\SituacaoNota;
use App\Domain\Logistica\Events\PedidoEntrouNaFila;
use App\Domain\Logistica\Jobs\AtribuirPedidoJob;
use App\Domain\Pedido\Events\PedidoStatusAtualizado;
use App\Domain\Satelite\ValeGasService;
use App\Domain\Venda\AlcadaDescontoService;
use App\Models\AuditLog;
use App\Models\Pedido\Pedido;
use App\Models\Pedido\PedidoItem;
use App\Models\Pedido\PedidoSituacao;
use App\Models\Produto\Produto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PedidoService (N4) — orquestra a venda.
 *
 * A regra central do legado (matriz situação×operação×setor que decidia INSERE/
 * EXCLUI financeiro e SAÍDA/ENTRADA estoque) vira uma MÁQUINA DE ESTADOS EXPLÍCITA:
 * a transição de efeito (PENDENTE↔CONCLUIDO↔CANCELADO) decide a movimentação.
 *
 *   → CONCLUIDO : baixa estoque (SAÍDA) [+ gera financeiro — gancho N5]
 *   → CANCELADO : devolve estoque (ENTRADA) [+ estorna financeiro — N5]
 *   → PENDENTE  : sem efeito patrimonial
 *
 * Idempotência: `estoque_movimentado` evita baixar/devolver em dobro.
 */
class PedidoService
{
    public function __construct(
        private EstoqueService $estoque,
        private FinanceiroService $financeiro,
        private AlcadaDescontoService $alcada,
        private PagamentoOnlineDoPedido $pagamentoOnline,
        private ValeGasService $valeGas,
    ) {}

    /** @param array<string, mixed> $dados @param list<array<string,mixed>> $itens */
    public function criar(array $dados, array $itens): Pedido
    {
        $pedido = DB::transaction(function () use ($dados, $itens) {
            $situacao = $this->situacao((int) $dados['pedidosituacao_id']);

            $pedido = Pedido::create(array_merge($dados, [
                'datahora' => $dados['datahora'] ?? now(),
                'estoque_movimentado' => false,
            ]));

            $this->sincronizarItens($pedido, $itens, $this->contextoAlcada($dados));
            $this->recalcularTotais($pedido);
            $this->registrarHistorico($pedido, $situacao, $dados['user_id'] ?? null);

            // Se já nasce CONCLUIDO, aplica o efeito (baixa estoque).
            $this->aplicarEfeito($pedido, $situacao, null, $dados['user_id'] ?? null);

            return $pedido->refresh()->load(['itens', 'situacao', 'cliente']);
        });

        // L2/L3 — se o pedido nasce PENDENTE, entra na FILA de distribuição:
        // avisa a Central (tempo real) e dispara a auto-atribuição (só age em modo
        // `auto`; em `sugerir`, é no-op). Fora da transação (após commit).
        if ($pedido->situacao?->efeito === EfeitoPedido::PENDENTE && $pedido->entregador_user_id === null) {
            PedidoEntrouNaFila::dispatch($pedido);
            AtribuirPedidoJob::dispatch($pedido->id, (int) $pedido->empresa_id, (int) $pedido->grupo_id);
        }

        return $pedido;
    }

    /** @param array<string, mixed> $dados @param list<array<string,mixed>>|null $itens */
    public function atualizar(Pedido $pedido, array $dados, ?array $itens = null): Pedido
    {
        return DB::transaction(function () use ($pedido, $dados, $itens) {
            // PIE R3-01: mesmo lock da `mudarSituacao` — a trava abaixo lê
            // `estoque_movimentado`, e sem lock perdia para um "Concluir"
            // simultâneo.
            Pedido::withoutTenant()->whereKey($pedido->id)->lockForUpdate()->first();
            $pedido->refresh();

            // PIE R3-01: a situação só muda pela máquina de estados. Gravada
            // por `fill`, o pedido ficava CONCLUIDO sem baixa de estoque, sem
            // título e sem histórico. Reenviar a MESMA situação é inofensivo.
            if (array_key_exists('pedidosituacao_id', $dados)
                && (int) $dados['pedidosituacao_id'] !== (int) $pedido->pedidosituacao_id) {
                throw ValidationException::withMessages([
                    'pedidosituacao_id' => 'A situação do pedido muda pela ação de situação, não pela edição.',
                ]);
            }
            unset($dados['pedidosituacao_id']);

            // PIE R3-01: concretizado, estes campos já produziram efeito — o
            // setor foi a origem da baixa (o cancelamento devolveria ao setor
            // NOVO) e taxa/condição/cliente formaram o título. Mudá-los aqui
            // descasaria pedido, ledger e financeiro.
            if ($pedido->estoque_movimentado) {
                foreach (['setor_id', 'entrega_taxa', 'condicaopagamento_id', 'cliente_id'] as $campo) {
                    if (array_key_exists($campo, $dados) && ! $this->mesmoValor($dados[$campo], $pedido->getRawOriginal($campo))) {
                        throw ValidationException::withMessages([
                            $campo => 'Pedido concretizado: cancele-o para alterar este campo.',
                        ]);
                    }
                }
            }

            // Não permite editar itens de pedido já concretizado (estoque baixado).
            if ($itens !== null) {
                if ($pedido->estoque_movimentado) {
                    throw ValidationException::withMessages(['itens' => 'Pedido concretizado: itens não podem ser alterados.']);
                }
                // O contexto cai para o do próprio pedido quando `$dados` não
                // traz — numa edição, condição/setor costumam vir só do registro.
                $this->sincronizarItens($pedido, $itens, $this->contextoAlcada($dados, $pedido));
            }

            $pedido->fill($dados);
            $pedido->save();
            $this->recalcularTotais($pedido);

            return $pedido->refresh()->load('itens');
        });
    }

    /**
     * Transição de situação — o ponto onde a máquina de estados age.
     */
    /**
     * @param  list<EfeitoPedido>|null  $origensPermitidas  efeitos de que a
     *         transição pode partir, conferidos DEPOIS do lock. Os canais do
     *         app passam a sua regra (cliente só cancela PENDENTE; entregador
     *         não conclui CANCELADO) — conferida antes do lock, ela lia a tela
     *         velha e perdia a corrida (PIE R3-10). Null = sem restrição (admin).
     */
    public function mudarSituacao(Pedido $pedido, int $novaSituacaoId, ?int $userId = null, ?array $origensPermitidas = null): Pedido
    {
        $atualizado = DB::transaction(function () use ($pedido, $novaSituacaoId, $userId, $origensPermitidas) {
            // F4-01: o `estoque_movimentado` que decide se baixa o estoque era
            // lido do model EM MEMÓRIA, carregado antes da transação. Dois
            // "Concluir" simultâneos (painel e app do entregador, duplo clique,
            // reenvio do app após timeout) liam ambos `false` e baixavam o
            // estoque e geravam o financeiro DUAS vezes. O lock serializa as
            // transições do mesmo pedido, e o refresh faz a segunda enxergar o
            // que a primeira gravou.
            Pedido::withoutTenant()->whereKey($pedido->id)->lockForUpdate()->first();
            $pedido->refresh();

            $anterior = $pedido->situacao; // efeito atual
            $nova = $this->situacao($novaSituacaoId);

            if ($origensPermitidas !== null && ! in_array($anterior?->efeito, $origensPermitidas, true)) {
                throw ValidationException::withMessages([
                    'pedido' => 'O pedido mudou de situação ('.($anterior?->descricao ?? '—').') e esta ação não vale mais.',
                ]);
            }

            // PIE R3-07: cancelar devolvia estoque e estornava o financeiro com
            // a NF-e/NFC-e ainda AUTORIZADA — o documento fiscal declarava uma
            // venda que estoque e financeiro diziam não existir. A nota sai
            // primeiro (cancelamento fiscal), depois o pedido.
            if ($nova->efeito->cancela()) {
                $fiscalViva = $pedido->notasVivas()
                    ->whereIn('situacao', [SituacaoNota::AUTORIZADA->value, SituacaoNota::EMITIDA->value])
                    ->exists();
                if ($fiscalViva) {
                    throw ValidationException::withMessages([
                        'pedido' => 'Pedido com nota fiscal autorizada ou em transmissão: cancele a nota antes do pedido.',
                    ]);
                }
            }

            $pedido->pedidosituacao_id = $nova->id;
            $pedido->datahora_acao = now();
            $pedido->save();

            $this->registrarHistorico($pedido, $nova, $userId);
            $this->aplicarEfeito($pedido, $nova, $anterior?->efeito, $userId);

            return $pedido->refresh();
        });

        // Tempo real (P5): notifica o canal da empresa e do pedido APÓS o commit
        // (não emite em caso de rollback). Em dev/CI (broadcast=null/log) é no-op.
        PedidoStatusAtualizado::dispatch($atualizado->load('situacao'));

        return $atualizado;
    }

    /** "10" e 10.00 são o mesmo valor; o formulário reenvia o que leu. */
    private function mesmoValor(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }

        return (string) $a === (string) $b;
    }

    public function excluir(Pedido $pedido): void
    {
        if ($pedido->estoque_movimentado) {
            throw ValidationException::withMessages(['pedido' => 'Pedido concretizado não pode ser excluído; cancele-o primeiro.']);
        }
        $pedido->delete();
    }

    /**
     * Aplica o efeito da NOVA situação considerando o efeito ANTERIOR.
     * - vira CONCLUIDO (e ainda não movimentou) → SAÍDA de estoque.
     * - vira CANCELADO (e havia movimentado)    → ENTRADA (devolve) estoque.
     */
    private function aplicarEfeito(Pedido $pedido, PedidoSituacao $nova, ?EfeitoPedido $efeitoAnterior, ?int $userId): void
    {
        $efeito = $nova->efeito;

        if ($efeito->concretiza() && ! $pedido->estoque_movimentado) {
            $this->registrarPrecoAbaixoDoMinimo($pedido);
            $this->baixarEstoque($pedido, $userId);
            $financeiro = $this->financeiro->gerarDoPedido($pedido);
            // PIE R3-08: pago online (PIX/cartão) → o título nasce baixado.
            // Sem isto nascia em aberto, o cliente era cobrado como vencido e
            // o malote esperava do entregador um dinheiro que já estava no banco.
            $pagamento = $financeiro ? $this->pagamentoOnline->confirmado($pedido) : null;
            if ($financeiro && $pagamento !== null) {
                $this->pagamentoOnline->baixarTitulo($pedido, $financeiro, $pagamento);
            }
            $pedido->forceFill([
                'estoque_movimentado' => true,
                'financeiro_id' => $financeiro?->id,
            ])->save();
        }

        // Cancelamento de pedido pago online: aceito, e o estorno vira alerta
        // na central (regra do dono). Antes do estorno do título: reabre as
        // parcelas que o pagamento online baixou, senão o cancelamento do
        // título recusaria ("parcela baixada").
        if ($efeito->cancela() && ! $efeitoAnterior?->cancela()) {
            $this->pagamentoOnline->aoCancelar($pedido);
        }

        if ($efeito->cancela() && $pedido->estoque_movimentado) {
            // A parte quitada pelo vale na entrega não tem caixa a estornar.
            $this->valeGas->aoCancelarPedido($pedido);
            $this->devolverEstoque($pedido, $userId);
            $this->financeiro->estornarDoPedido($pedido);
            $pedido->forceFill(['estoque_movimentado' => false, 'financeiro_id' => null])->save();
        }
    }

    private function baixarEstoque(Pedido $pedido, ?int $userId): void
    {
        $mercadorias = $this->itensComEstoque($pedido);

        // Pedido SÓ de serviço/taxa (uma manutenção avulsa, por exemplo) não
        // precisa de setor: não há armazém envolvido. Exigi-lo travaria a venda.
        if ($mercadorias === []) {
            return;
        }

        if (! $pedido->setor_id) {
            throw ValidationException::withMessages(['setor_id' => 'Defina o setor para baixar o estoque.']);
        }

        foreach ($mercadorias as $item) {
            $this->estoque->saida($pedido->setor_id, $item->produto_id, (float) $item->quantidade, 'pedido', $pedido->id, $userId, (int) $pedido->empresa_id);
        }
    }

    private function devolverEstoque(Pedido $pedido, ?int $userId): void
    {
        foreach ($this->itensComEstoque($pedido) as $item) {
            $this->estoque->entrada($pedido->setor_id, $item->produto_id, (float) $item->quantidade, null, 'pedido-cancelado', $pedido->id, $userId, (int) $pedido->empresa_id);
        }
    }

    /**
     * Só os itens que são MERCADORIA — os que existem no armazém.
     *
     * Antes disto o estoque era baixado para TODOS os itens, sem perguntar a
     * natureza. Medido em produção: o item "Manutenção e Instalação" ficou com
     * saldo de −2 unidades — baixa de algo que nunca entrou e nunca vai entrar.
     * Serviço e taxa aparecem no pedido, no cupom e no financeiro; no armazém,
     * não.
     *
     * @return list<PedidoItem>
     */
    private function itensComEstoque(Pedido $pedido): array
    {
        // `load` explícito: sem a relação carregada, `$item->produto` viria
        // nulo e o fallback trataria SERVIÇO como mercadoria — exatamente o
        // bug que este método existe para corrigir, só que silencioso.
        $pedido->loadMissing('itens.produto:id,natureza');

        return $pedido->itens
            // Item sem produto (dado inconsistente) é tratado como mercadoria:
            // errar baixando é recuperável, errar NÃO baixando some com o saldo.
            ->filter(fn ($item) => $item->produto?->natureza?->movimentaEstoque() ?? true)
            ->values()
            ->all();
    }

    /** @param list<array<string,mixed>> $itens */
    /**
     * Contexto da alçada a partir do que já chega no pedido — assim os
     * chamadores existentes (controllers admin, app, ETL) não precisam mudar.
     *
     * `usuario` sai de `auth()->user()` e não de `user_id` dos dados: a alçada é
     * de quem está lançando AGORA, e aceitar um id do payload deixaria o
     * vendedor escolher a própria alçada — que é o buraco do legado
     * (NfwebController::savePedido:329 confia no `colaborador_id` do corpo).
     *
     * @param  array<string,mixed>  $dados
     * @return array<string,mixed>
     */
    private function contextoAlcada(array $dados, ?Pedido $pedido = null): array
    {
        return [
            'usuario' => auth()->user(),
            'setor_id' => $dados['setor_id'] ?? $pedido?->setor_id,
            'condicaopagamento_id' => $dados['condicaopagamento_id'] ?? $pedido?->condicaopagamento_id,
            'desconto_aprovado' => (bool) ($dados['desconto_aprovado'] ?? false),
        ];
    }

    /**
     * @param  array<string,mixed>  $contexto  quem lança e sob qual condição — a
     *                                         alçada é da pessoa, e o teto pode
     *                                         variar por setor/condição de pagamento
     */
    private function sincronizarItens(Pedido $pedido, array $itens, array $contexto = []): void
    {
        $pedido->itens()->delete();
        foreach ($itens as $i) {
            $produto = Produto::query()->findOrFail($i['produto_id']);
            $qtd = (float) $i['quantidade'];
            $preco = isset($i['preco_unitario']) ? (float) $i['preco_unitario'] : (float) $produto->preco_venda;
            $desc = (float) ($i['desconto'] ?? 0);

            // F2 — teto de desconto. Antes disto o desconto entrava sem nenhuma
            // verificação, reproduzindo o legado (onde o campo de preço é livre:
            // PedidoFragment2.java:80). Só verifica quando HÁ desconto: pedido a
            // preço de tabela não paga o custo da consulta.
            if ($desc > 0) {
                $this->verificarAlcada($produto, $qtd, $preco, $desc, $i, $contexto);
            }

            $pedido->itens()->create([
                'produto_id' => $produto->id,
                // F3-03: congela o nome do produto NO MOMENTO da venda. Sem
                // isto, renomear um produto reescreve o historico — o pedido de
                // tres meses atras passa a dizer que o cliente comprou algo que
                // nao existia com aquele nome.
                'descricao_snapshot' => $produto->descricao,
                'quantidade' => $qtd,
                'preco_unitario' => $preco,
                'desconto' => $desc,
                'valor_total' => round($qtd * $preco - $desc, 2),
            ]);
        }
    }

    /**
     * Recusa desconto acima do teto de quem está lançando.
     *
     * Lança DomainException (→ 422 pelo handler em bootstrap/app.php), não
     * ValidationException: isto é regra de negócio negando a operação, e a
     * mensagem é para o vendedor ler. Quem quiser desconto maior usa a
     * solicitação para a Central (F3/F4), não força por aqui.
     *
     * @param  array<string,mixed>  $item
     * @param  array<string,mixed>  $contexto
     */
    /**
     * F4-06 — o preco e reconferido no momento em que a venda se CONCRETIZA.
     *
     * A alcada roda na criacao do item. Entre criar e concluir pode passar dias,
     * e nesse intervalo o `preco_venda_minimo` do produto pode ter subido — o
     * pedido entao conclui abaixo do piso, sem que ninguem tenha feito nada
     * errado e sem que ninguem saiba.
     *
     * Aqui NAO se bloqueia, e a razao importa: quando o efeito concretiza, a
     * mercadoria em geral ja saiu (o entregador ja entregou). Recusar a
     * conclusao deixaria o pedido travado num limbo, com o estoque fisico ja
     * baixado na rua e o sistema dizendo que a venda nao aconteceu.
     *
     * O que se faz e REGISTRAR na trilha, com o motivo. A margem perdida vira
     * um fato consultavel — "quais vendas fecharam abaixo do piso, e quanto isso
     * custou" — em vez de sumir.
     */
    private function registrarPrecoAbaixoDoMinimo(Pedido $pedido): void
    {
        foreach ($pedido->itens as $item) {
            $produto = $item->produto;
            $minimo = $produto?->preco_venda_minimo;
            $qtd = (float) $item->quantidade;

            if ($minimo === null || $qtd <= 0) {
                continue;
            }

            $unitarioFinal = ($qtd * (float) $item->preco_unitario - (float) $item->desconto) / $qtd;

            // Mesma tolerancia da alcada: centavo de arredondamento nao e
            // venda abaixo do piso.
            if ($unitarioFinal >= (float) $minimo - 0.001) {
                continue;
            }

            app(RegistroAcao::class)->registrar(
                $pedido,
                'pedido.preco_abaixo_do_minimo',
                sprintf(
                    'Item "%s" concluido a R$ %s, abaixo do minimo de R$ %s vigente hoje.',
                    $item->descricao_snapshot ?? $produto?->descricao ?? ('produto '.$item->produto_id),
                    number_format($unitarioFinal, 2, ',', '.'),
                    number_format((float) $minimo, 2, ',', '.'),
                ),
            );
        }
    }

    private function verificarAlcada(Produto $produto, float $qtd, float $preco, float $desc, array $item, array $contexto): void
    {
        // 1) Piso do produto — vale para TODOS, inclusive desconto já aprovado
        // pela Central. `preco_venda_minimo` vem migrado do legado e é exposto na
        // API, mas nenhuma regra o aplicava: é limite do PRODUTO, não da pessoa,
        // então nem o supervisor passa por cima.
        $minimo = $produto->preco_venda_minimo !== null ? (float) $produto->preco_venda_minimo : null;
        if ($minimo !== null && $qtd > 0) {
            $unitarioFinal = ($qtd * $preco - $desc) / $qtd;
            if ($unitarioFinal < $minimo - 0.001) {
                throw new \DomainException(sprintf(
                    'Desconto deixaria "%s" a R$ %s, abaixo do preço mínimo de R$ %s.',
                    $produto->descricao ?? ('produto '.$produto->id),
                    number_format($unitarioFinal, 2, ',', '.'),
                    number_format($minimo, 2, ',', '.'),
                ));
            }
        }

        // 2) Teto da pessoa — este sim a Central pode liberar. Desconto já
        // aprovado não é reavaliado: a aprovação É a autorização, e reavaliar
        // derrubaria o que o supervisor acabou de conceder.
        if (($contexto['desconto_aprovado'] ?? false) === true) {
            return;
        }

        $usuario = $contexto['usuario'] ?? null;

        $r = $this->alcada->tetoDoItem($usuario, [
            'produto_id' => $produto->id,
            'quantidade' => $qtd,
            'preco_unitario' => $preco,
            'setor_id' => $contexto['setor_id'] ?? ($item['setor_id'] ?? null),
            'condicaopagamento_id' => $contexto['condicaopagamento_id'] ?? ($item['condicaopagamento_id'] ?? null),
        ], (float) $produto->preco_venda);

        if ($desc <= $r['teto'] + 0.001) {   // tolerância de arredondamento
            return;
        }

        // Trilha (F2): a RECUSA é o dado que ninguém teria de outro jeito. Pedido
        // aprovado deixa rastro no próprio pedido; tentativa barrada some — e é
        // justamente ela que mostra onde a margem está sendo pressionada, quem
        // está pedindo além do teto e se a política está calibrada.
        try {
            AuditLog::create([
                'empresa_id' => $produto->empresa_id,
                'entidade' => 'alcada_desconto',
                'entidade_id' => $r['regra_id'],
                'acao' => 'recusado',
                'user_id' => $usuario?->id,
                'antes' => ['teto' => $r['teto']],
                'depois' => [
                    'desconto_pedido' => round($desc, 2),
                    'produto_id' => $produto->id,
                    'quantidade' => $qtd,
                    'preco_unitario' => $preco,
                ],
                'ip' => request()?->ip(),
                'criado_em' => now(),
            ]);
        } catch (\Throwable $e) {
            // Trilha não pode derrubar a venda: se o log falhar, a recusa vale
            // do mesmo jeito — ela é a regra, o registro é o acessório. Mas a
            // falha vai ao log, senão a trilha some sem ninguém saber.
            report($e);
        }

        $sugestao = $r['permite_solicitar']
            ? ' Para conceder mais, envie a solicitação à central de vendas.'
            : '';

        throw new \DomainException(sprintf(
            'Desconto de R$ %s em "%s" passa da sua alçada (máximo R$ %s).%s',
            number_format($desc, 2, ',', '.'),
            $produto->descricao ?? ('produto '.$produto->id),
            number_format($r['teto'], 2, ',', '.'),
            $sugestao,
        ));
    }

    private function recalcularTotais(Pedido $pedido): void
    {
        $itens = $pedido->itens()->get();
        $valor = (float) $itens->sum('valor_total') + (float) $pedido->entrega_taxa;
        $desconto = (float) $itens->sum('desconto');

        $pedido->forceFill([
            'valor_venda' => round($valor, 2),
            'valor_desconto' => round($desconto, 2),
        ])->save();
    }

    private function registrarHistorico(Pedido $pedido, PedidoSituacao $situacao, ?int $userId): void
    {
        $pedido->historico()->create([
            'pedidosituacao_id' => $situacao->id,
            'user_id' => $userId,
            'efeito' => $situacao->efeito,
            'datahora' => Carbon::now(),
        ]);
    }

    private function situacao(int $id): PedidoSituacao
    {
        return PedidoSituacao::query()->findOrFail($id);
    }
}
