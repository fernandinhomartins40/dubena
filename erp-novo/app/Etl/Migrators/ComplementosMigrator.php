<?php

namespace App\Etl\Migrators;

use App\Etl\Contracts\Migrator;
use App\Etl\Support\MigrationContext;
use App\Etl\Support\MigrationResult;
use App\Etl\Support\PreservaIdsDoLegado;
use App\Models\Financeiro\CondicaoPagamento;
use Illuminate\Support\Facades\DB;

/**
 * Funcionalidades do legado que ficaram de fora da reescrita e ganharam tabela
 * na migration `2026_08_14_000100_tabelas_esquecidas_na_refatoracao`.
 *
 * Cada bloco é independente: origem ausente simplesmente não migra aquele
 * pedaço, sem derrubar os demais. Roda por último porque depende de quase todo
 * o resto (estoque, financeiro, fiscal, cobrança, satélites).
 */
final class ComplementosMigrator implements Migrator
{
    use PreservaIdsDoLegado;

    private ?MigrationContext $ctxAtual = null;

    /** @var list<string> */
    private array $avisos = [];

    private int $lidos = 0;

    private int $gravados = 0;

    private int $pulados = 0;

    public function nome(): string
    {
        return 'complementos';
    }

    public function dependeDe(): array
    {
        return ['estoque', 'financeiro', 'fiscal', 'caixa', 'cobranca', 'satelites'];
    }

    public function migrar(MigrationContext $ctx): MigrationResult
    {
        $this->usarConexaoDe($ctx);

        $this->ctxAtual = $ctx;
        $this->avisos = [];
        $this->lidos = $this->gravados = $this->pulados = 0;

        $origens = [
            'estoquetransferencias', 'contatransferencias', 'nfemitidavolumes',
            'boletohistoricos', 'estoquesetoracertos', 'valegasvendas',
            'condicaopagamentoparcelas', 'promotorvendas',
            'contamovimentoestornos', 'vendaativas', 'vendaativaclientes',
        ];
        if (array_filter($origens, fn ($t) => $this->tabelaExiste($ctx, $t)) === []) {
            return new MigrationResult($this->nome(), 0, 0, 0,
                ['legado indisponível ou sem as tabelas complementares']);
        }

        $this->transferenciasEstoque($ctx);
        $this->acertosEstoque($ctx);
        $this->transferenciasConta($ctx);
        $this->volumesNota($ctx);
        $this->historicoBoleto($ctx);
        $this->vendasValeGas($ctx);
        $this->parcelasCondicaoPagamento($ctx);
        $this->visitasPromotor($ctx);
        $this->estornosConta($ctx);
        $this->vendaAtiva($ctx);
        // Blocos pós-auditoria 2026-08-14 (dados que ficavam para trás):
        $this->historicoSituacaoPedido($ctx);
        $this->pedidosFechamentoConvenio($ctx);
        $this->fechamentosConta($ctx);
        $this->fechamentosEstoque($ctx);
        $this->cheques($ctx);
        $this->precosPorCliente($ctx);

        if ($this->pulados > 0) {
            $this->avisos[] = "{$this->pulados} registro(s) descartado(s): referência "
                .'obrigatória ausente no destino';
        }

        return new MigrationResult(
            migrator: $this->nome(),
            lidos: $this->lidos,
            gravados: $ctx->dryRun ? 0 : $this->gravados,
            pulados: $this->pulados,
            avisos: $this->avisos,
        );
    }

    public function invariantes(): array
    {
        return [];
    }

    private function transferenciasEstoque(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'estoquetransferencias')) {
            return;
        }
        $setores = $this->idsDe('setores');
        $users = $this->idsDe('users');
        $empresas = $this->idsDe('empresas');

        $lote = [];
        foreach ($ctx->legado()->table('estoquetransferencias')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $origem = (int) $r->origemsetor_id;
            $destino = (int) $r->destinosetor_id;
            if (! isset($empresas[(int) $r->empresa_id], $setores[$origem], $setores[$destino])) {
                $this->pulados++;

                continue;
            }
            $user = (int) ($r->user_id ?? 0);
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => (int) $r->empresa_id,
                'grupo_id' => (int) $r->grupo_id,
                'origem_setor_id' => $origem,
                'destino_setor_id' => $destino,
                'user_id' => isset($users[$user]) ? $user : null,
                'datahora' => $r->datahora,
                'data_competencia' => $r->datahoracompetencia ?? null,
                'observacoes' => $r->observacoes ?? null,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'estoque_transferencias', $lote);

        // Itens (dependem da transferência gravada).
        if (! $this->tabelaExiste($ctx, 'estoquetransferenciaitems')) {
            return;
        }
        $empresaDaTransf = $this->mapa('estoque_transferencias', 'empresa_id');
        $produtos = $this->idsDe('produtos');

        $ctx->legado()->table('estoquetransferenciaitems')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresaDaTransf, $produtos) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $transf = (int) $r->estoquetransferencia_id;
                    $produto = (int) $r->produto_id;
                    if (! isset($empresaDaTransf[$transf], $produtos[$produto])) {
                        $this->pulados++;

                        continue;
                    }
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => $empresaDaTransf[$transf],
                        'estoque_transferencia_id' => $transf,
                        'produto_id' => $produto,
                        'quantidade' => (float) $r->quantidade,
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'estoque_transferencia_itens', $lote);
            });
    }

    private function acertosEstoque(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'estoquesetoracertos')) {
            return;
        }
        $setores = $this->idsDe('setores');
        $produtos = $this->idsDe('produtos');
        $users = $this->idsDe('users');

        $lote = [];
        foreach ($ctx->legado()->table('estoquesetoracertos')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $setor = (int) $r->setor_id;
            $produto = (int) $r->produto_id;
            if (! isset($setores[$setor], $produtos[$produto])) {
                $this->pulados++;

                continue;
            }
            $user = (int) ($r->user_id ?? 0);
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => (int) $r->empresa_id,
                'setor_id' => $setor,
                'produto_id' => $produto,
                'user_id' => isset($users[$user]) ? $user : null,
                'quantidade_anterior' => (float) $r->quantidadeantiga,
                'quantidade_nova' => (float) $r->quantidadenova,
                'observacao' => mb_substr((string) ($r->observacao ?? ''), 0, 255) ?: null,
                'datahora' => $r->datahora,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'estoque_acertos', $lote);
    }

    private function transferenciasConta(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'contatransferencias')) {
            return;
        }
        $contas = $this->idsDe('contas');
        $tipos = $this->tabelaDestinoExiste('contamovimentotipos')
            ? $this->idsDe('contamovimentotipos') : [];

        $lote = [];
        foreach ($ctx->legado()->table('contatransferencias')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $origem = (int) $r->origemconta_id;
            $destino = (int) $r->destinoconta_id;
            if (! isset($contas[$origem], $contas[$destino])) {
                $this->pulados++;

                continue;
            }
            $tipo = (int) ($r->contamovimentotipo_id ?? 0);
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => (int) $r->empresa_id,
                'grupo_id' => (int) $r->grupo_id,
                'origem_conta_id' => $origem,
                'destino_conta_id' => $destino,
                'contamovimentotipo_id' => isset($tipos[$tipo]) ? $tipo : null,
                'valor' => round((float) $r->valor, 2),
                'datahora_processo' => $r->datahoraprocesso,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'conta_transferencias', $lote);
    }

    private function volumesNota(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'nfemitidavolumes')) {
            return;
        }
        $empresaDaNota = $this->mapa('notas_fiscais', 'empresa_id');
        $produtos = $this->idsDe('produtos');

        $ctx->legado()->table('nfemitidavolumes')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresaDaNota, $produtos) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $nota = (int) $r->nfemitida_id;
                    if (! isset($empresaDaNota[$nota])) {
                        $this->pulados++;

                        continue;
                    }
                    $produto = (int) ($r->produto_id ?? 0);
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => $empresaDaNota[$nota],
                        'nota_fiscal_id' => $nota,
                        'produto_id' => isset($produtos[$produto]) ? $produto : null,
                        'quantidade' => (float) ($r->quantidadevolume ?? 0),
                        'especie' => mb_substr((string) ($r->produtoespecie ?? ''), 0, 60) ?: null,
                        'marca' => mb_substr((string) ($r->produtomarca ?? ''), 0, 60) ?: null,
                        'peso_liquido' => (float) ($r->pesoliquido ?? 0),
                        'peso_bruto' => (float) ($r->pesobruto ?? 0),
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'nota_volumes', $lote);
            });
    }

    private function historicoBoleto(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'boletohistoricos')) {
            return;
        }
        $empresaDoBoleto = $this->mapa('boletos', 'empresa_id');
        $users = $this->idsDe('users');

        $ctx->legado()->table('boletohistoricos')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresaDoBoleto, $users) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $boleto = (int) $r->boleto_id;
                    if (! isset($empresaDoBoleto[$boleto])) {
                        $this->pulados++;

                        continue;
                    }
                    $user = (int) ($r->alteracaouser_id ?? 0);
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => $empresaDoBoleto[$boleto],
                        'boleto_id' => $boleto,
                        'user_id' => isset($users[$user]) ? $user : null,
                        'nosso_numero' => mb_substr((string) ($r->nossonumero ?? ''), 0, 30) ?: null,
                        'cancelado' => $this->booleano($r->cancelado ?? null),
                        'gerou_boleto' => $this->booleano($r->gerouboleto ?? null),
                        'gerou_remessa' => $this->booleano($r->gerouremessa ?? null),
                        'alterou_vencimento' => $this->booleano($r->alterouvencimento ?? null),
                        'info_cancelamento' => mb_substr((string) ($r->info_cancelamento ?? ''), 0, 255) ?: null,
                        'datahora' => $r->datahora,
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'boleto_historicos', $lote);
            });
    }

    private function vendasValeGas(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'valegasvendas')) {
            return;
        }
        $clientes = $this->idsDe('clientes');
        $produtos = $this->idsDe('produtos');

        $lote = [];
        foreach ($ctx->legado()->table('valegasvendas')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $cliente = (int) $r->cliente_id;
            if (! isset($clientes[$cliente])) {
                $this->pulados++;

                continue;
            }
            $produto = (int) ($r->produto_id ?? 0);
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => (int) $r->empresa_id,
                'grupo_id' => (int) $r->grupo_id,
                'cliente_id' => $cliente,
                'produto_id' => isset($produtos[$produto]) ? $produto : null,
                'quantidade' => (float) ($r->quantidade ?? 0),
                'valor_unitario' => round((float) ($r->valorunitario ?? 0), 2),
                'valor_total' => round((float) ($r->valortotal ?? 0), 2),
                'data_venda' => $r->datavenda ?? null,
                'cancelado' => $this->booleano($r->cancelado ?? null),
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'vale_gas_vendas', $lote);
    }

    /**
     * Condição de pagamento + suas parcelas.
     *
     * A condição não é migrada por nenhum outro migrador (o CadastrosApoio
     * cobre só os cadastros de forma "descricao/ativo", e esta tem estrutura
     * própria). Sem ela, as 88 parcelas ficariam órfãs e o cadastro de
     * "à vista / 30 / 30-60" apareceria vazio na tela.
     */
    private function parcelasCondicaoPagamento(MigrationContext $ctx): void
    {
        // O remap duplicada→canônica é calculado SEMPRE (mesmo quando as
        // condições já foram carregadas em execução anterior): sem ele, as
        // parcelas da condição descartada eram puladas em vez de seguirem a
        // canônica — 61 de 88 parcelas se perdiam (auditoria 2026-08-14).
        $remapCondicao = [];
        if ($this->tabelaExiste($ctx, 'condicaopagamentos')) {
            $grupoPadrao = (int) ($this->destino()->table('grupos')->min('id') ?? 1);
            $lote = [];
            // O destino tem UNIQUE (grupo_id, descricao) e o legado repete
            // descrições ("NÃO USAR" aparece várias vezes). Fica a primeira;
            // as demais são REMAPEADAS para ela.
            $canonicaDaDescricao = [];
            foreach ($ctx->legado()->table('condicaopagamentos')->orderBy('id')->get() as $r) {
                $this->lidos++;
                $grupo = (int) ($r->grupo_id ?? 0) ?: $grupoPadrao;
                $descricao = mb_substr(trim((string) $r->descricao), 0, 255);
                $chave = $grupo.'|'.mb_strtolower($descricao);
                if (isset($canonicaDaDescricao[$chave])) {
                    $remapCondicao[(int) $r->id] = $canonicaDaDescricao[$chave];
                    $this->pulados++;

                    continue;
                }
                $canonicaDaDescricao[$chave] = (int) $r->id;

                // O legado não tem flag "à vista": é à vista quando a
                // condição tem uma parcela sem prazo.
                $aVista = (int) ($r->num_parcelas ?? 1) <= 1
                    && (int) ($r->dias_primeira ?? 0) === 0;
                $lote[] = [
                    'id' => (int) $r->id,
                    'grupo_id' => $grupo,
                    'descricao' => $descricao,
                    'num_parcelas' => (int) ($r->num_parcelas ?? 1) ?: 1,
                    'intervalo_dias' => (int) ($r->intervalo ?? 30),
                    'dias_primeira' => (int) ($r->dias_primeira ?? 0),
                    'a_vista' => $aVista,
                    'ativo' => $this->booleano($r->ativo ?? '1'),
                    'created_at' => $r->created_at ?? null,
                    // Mesma regra da migration e do PedidosMigrator (21/11).
                ] + CondicaoPagamento::classificacaoInicial($descricao, $aVista);
            }
            if ($this->destino()->table('condicaopagamentos')->count() === 0) {
                $this->gravar($ctx, 'condicaopagamentos', $lote);
            }
        }

        if (! $this->tabelaExiste($ctx, 'condicaopagamentoparcelas')) {
            return;
        }
        $condicoes = $this->idsDe('condicaopagamentos');

        $lote = [];
        $vistos = [];
        foreach ($ctx->legado()->table('condicaopagamentoparcelas')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $cond = (int) $r->condicaopagamento_id;
            $cond = $remapCondicao[$cond] ?? $cond;
            $dias = (int) ($r->dias ?? 0);
            // O destino tem unique (condicao, dias).
            if (! isset($condicoes[$cond]) || isset($vistos[$cond.':'.$dias])) {
                $this->pulados++;

                continue;
            }
            $vistos[$cond.':'.$dias] = true;
            $lote[] = [
                'id' => (int) $r->id,
                'condicaopagamento_id' => $cond,
                'dias' => $dias,
                'percentual_valor' => round((float) ($r->percentualvalor ?? 0), 4),
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'condicaopagamento_parcelas', $lote);
    }

    private function visitasPromotor(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'promotorvendas')) {
            return;
        }
        $empresas = $this->idsDe('empresas');
        $users = $this->idsDe('users');
        $clientes = $this->idsDe('clientes');
        $cidades = $this->idsDe('cidades');
        $bairros = $this->idsDe('bairros');
        $ruas = $this->idsDe('ruas');
        $setores = $this->idsDe('setores');

        $ctx->legado()->table('promotorvendas')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresas, $users, $clientes, $cidades, $bairros, $ruas, $setores) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    if (! isset($empresas[(int) $r->empresa_id])) {
                        $this->pulados++;

                        continue;
                    }
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => (int) $r->empresa_id,
                        'user_id' => $this->ou($users, $r->user_id ?? null),
                        'cliente_id' => $this->ou($clientes, $r->cliente_id ?? null),
                        'cidade_id' => $this->ou($cidades, $r->cidade_id ?? null),
                        'bairro_id' => $this->ou($bairros, $r->bairro_id ?? null),
                        'rua_id' => $this->ou($ruas, $r->rua_id ?? null),
                        'setor_id' => $this->ou($setores, $r->setor_id ?? null),
                        'ausente' => $this->booleano($r->ausente ?? null),
                        'uf' => mb_substr((string) ($r->uf ?? ''), 0, 2) ?: null,
                        'numero' => mb_substr((string) ($r->numero ?? ''), 0, 20) ?: null,
                        'complemento' => mb_substr((string) ($r->complemento ?? ''), 0, 120) ?: null,
                        'ponto_referencia' => mb_substr((string) ($r->ponto_referencia ?? ''), 0, 160) ?: null,
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'promotor_visitas', $lote);
            });
    }

    /** Estorno de movimento de conta: o lançamento revertido, preservado. */
    private function estornosConta(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'contamovimentoestornos')) {
            return;
        }
        $empresaDaConta = $this->mapa('contas', 'empresa_id');
        $users = $this->idsDe('users');
        $parcelas = $this->idsDe('financeiroparcelas');
        $transferencias = $this->idsDe('conta_transferencias');

        $lote = [];
        foreach ($ctx->legado()->table('contamovimentoestornos')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $conta = (int) ($r->conta_id ?? 0);
            if (! isset($empresaDaConta[$conta])) {
                $this->pulados++;

                continue;
            }
            $pr = mb_strtoupper(trim((string) ($r->pagarreceber ?? '')));
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => $empresaDaConta[$conta],
                'conta_id' => $conta,
                'financeiroparcela_id' => $this->ou($parcelas, $r->financeiroparcela_id ?? null),
                'conta_transferencia_id' => $this->ou($transferencias, $r->contatransferencia_id ?? null),
                'user_id' => $this->ou($users, $r->user_id ?? null),
                'valor' => round((float) ($r->valor ?? 0), 2),
                'valor_efetivado' => round((float) ($r->valorefetivado ?? 0), 2),
                'juros' => round((float) ($r->juros ?? 0), 2),
                'multa' => round((float) ($r->multa ?? 0), 2),
                'desconto' => round((float) ($r->desconto ?? 0), 2),
                'pagarreceber' => $pr !== '' ? mb_substr($pr, 0, 1) : null,
                'motivo' => mb_substr((string) ($r->motivo ?? ''), 0, 255) ?: null,
                'descricao' => mb_substr((string) ($r->descricao ?? ''), 0, 255) ?: null,
                'datahora_baixa' => $r->datahorabaixa ?? null,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'contamovimento_estornos', $lote);
    }

    /** Venda ativa (telemarketing): a campanha e os clientes trabalhados. */
    private function vendaAtiva(MigrationContext $ctx): void
    {
        $empresaPadrao = (int) ($this->destino()->table('empresas')->min('id') ?? 0);

        if ($this->tabelaExiste($ctx, 'vendaativas') && $empresaPadrao > 0) {
            $empresas = $this->idsDe('empresas');
            $lote = [];
            foreach ($ctx->legado()->table('vendaativas')->orderBy('id')->get() as $r) {
                $this->lidos++;
                $empresa = (int) ($r->empresa_id ?? 0);
                $lote[] = [
                    'id' => (int) $r->id,
                    'empresa_id' => isset($empresas[$empresa]) ? $empresa : $empresaPadrao,
                    'descricao' => mb_substr(
                        trim((string) ($r->descricao ?? "Campanha {$r->id}")), 0, 255
                    ),
                    'ativo' => $this->booleano($r->ativo ?? '1'),
                    'created_at' => $r->created_at ?? null,
                ];
            }
            $this->gravar($ctx, 'venda_ativas', $lote);
        }

        if (! $this->tabelaExiste($ctx, 'vendaativaclientes')) {
            return;
        }
        $campanhas = $this->mapa('venda_ativas', 'empresa_id');
        $clientes = $this->idsDe('clientes');
        $pedidos = $this->idsDe('pedidos');

        $lote = [];
        foreach ($ctx->legado()->table('vendaativaclientes')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $campanha = (int) ($r->vendaativa_id ?? 0);
            $cliente = (int) ($r->cliente_id ?? 0);
            if (! isset($campanhas[$campanha], $clientes[$cliente])) {
                $this->pulados++;

                continue;
            }
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => $campanhas[$campanha],
                'venda_ativa_id' => $campanha,
                'cliente_id' => $cliente,
                'pedido_id' => $this->ou($pedidos, $r->pedido_id ?? null),
                'datahora' => $r->datahora ?? null,
                'ligar_novamente' => $this->booleano($r->ligarnovamente ?? null),
                'previsao_proxima_compra' => $r->previsaoproxcompra ?? null,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'venda_ativa_clientes', $lote);
    }

    /**
     * Timeline do pedido (2 milhões de linhas no dump auditado) — a tabela
     * destino `pedidosituacaohistorico` existia VAZIA. O `efeito` (NOT NULL no
     * destino) vem da situação já migrada; o legado não guarda o user da ação.
     */
    private function historicoSituacaoPedido(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'pedidosituacaohistoricos')) {
            return;
        }
        $empresaDoPedido = $this->mapa('pedidos', 'empresa_id');
        $efeitoDaSituacao = [];
        foreach ($this->destino()->table('pedidosituacoes')->get(['id', 'efeito']) as $s) {
            $efeitoDaSituacao[(int) $s->id] = (string) $s->efeito;
        }

        $ctx->legado()->table('pedidosituacaohistoricos')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresaDoPedido, $efeitoDaSituacao) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $pedido = (int) $r->pedido_id;
                    $situacao = (int) $r->pedidosituacao_id;
                    if (! isset($empresaDoPedido[$pedido], $efeitoDaSituacao[$situacao])
                        || ($r->datahora ?? null) === null) {
                        $this->pulados++;

                        continue;
                    }
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => $empresaDoPedido[$pedido],
                        'pedido_id' => $pedido,
                        'pedidosituacao_id' => $situacao,
                        'efeito' => $efeitoDaSituacao[$situacao],
                        'datahora' => $r->datahora,
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'pedidosituacaohistorico', $lote);
            });
    }

    /**
     * Composição dos fechamentos de convênio (28 mil vínculos pedido↔fechamento).
     *
     * O destino tem UNIQUE(pedido_id) — um pedido pertence a UM fechamento. O
     * legado repete o pedido quando o fechamento foi refeito: vale o VÍNCULO
     * MAIS RECENTE (maior id), que é o fechamento vigente.
     */
    private function pedidosFechamentoConvenio(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'conveniofechamentopedidos')) {
            return;
        }
        $fechamentos = $this->idsDe('convenio_fechamentos');
        $pedidos = $this->idsDe('pedidos');

        $porPedido = [];
        $ctx->legado()->table('conveniofechamentopedidos')->orderBy('id')->chunk(5000,
            function ($rows) use (&$porPedido, $fechamentos, $pedidos) {
                foreach ($rows as $r) {
                    $this->lidos++;
                    $fechamento = (int) $r->conveniofechamento_id;
                    $pedido = (int) $r->pedido_id;
                    if (! isset($fechamentos[$fechamento], $pedidos[$pedido])) {
                        $this->pulados++;

                        continue;
                    }
                    if (isset($porPedido[$pedido])) {
                        $this->pulados++; // vínculo antigo substituído pelo refeito
                    }
                    // orderBy id: a última ocorrência é o fechamento vigente.
                    $porPedido[$pedido] = [
                        'id' => (int) $r->id,
                        'convenio_fechamento_id' => $fechamento,
                        'pedido_id' => $pedido,
                        'valor' => round((float) ($r->pedidovalor ?? 0), 2),
                        'created_at' => $r->created_at ?? null,
                    ];
                }
            });

        foreach (array_chunk(array_values($porPedido), 5000) as $lote) {
            $this->gravar($ctx, 'convenio_fechamento_pedidos', $lote);
        }
    }

    /** Fechamentos de caixa (abertura/fechamento de conta com saldos). */
    private function fechamentosConta(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'contafechamentos')) {
            return;
        }
        $empresaDaConta = $this->mapa('contas', 'empresa_id');
        $users = $this->idsDe('users');

        $ctx->legado()->table('contafechamentos')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $empresaDaConta, $users) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $conta = (int) $r->conta_id;
                    if (! isset($empresaDaConta[$conta]) || ($r->datahoraabertura ?? null) === null) {
                        $this->pulados++;

                        continue;
                    }
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => $empresaDaConta[$conta],
                        'conta_id' => $conta,
                        'user_id' => $this->ou($users, $r->abertura_user_id ?? null),
                        'abertura' => $r->datahoraabertura,
                        'fechamento' => $r->datahorafechamento ?? null,
                        'saldo_inicial' => round((float) ($r->saldoinicial ?? 0), 2),
                        'saldo_final' => isset($r->saldofinal) ? round((float) $r->saldofinal, 2) : null,
                        'aberto' => ! $this->booleano($r->fechado ?? null),
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'contafechamentos', $lote);
            });
    }

    /**
     * Fechamentos de estoque: o legado tem cabeçalho (ESTOQUEFECHAMENTOS) +
     * uma linha por setor/produto (ESTOQUEFECHAMENTOSETORS); o destino é plano
     * (empresa/setor/produto/data/saldos) — cada linha de setor vira um registro,
     * com a data e o estado (reaberto) herdados do cabeçalho.
     */
    private function fechamentosEstoque(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'estoquefechamentosetors')) {
            return;
        }
        $cabecalhos = [];
        if ($this->tabelaExiste($ctx, 'estoquefechamentos')) {
            foreach ($ctx->legado()->table('estoquefechamentos')->get() as $c) {
                $cabecalhos[(int) $c->id] = [
                    'data' => $c->datahorafechamento ?? ($c->fechamentomensal ?? null),
                    'aberto' => $this->booleano($c->reaberto ?? null),
                ];
            }
        }
        $setores = $this->idsDe('setores');
        $produtos = $this->idsDe('produtos');

        $ctx->legado()->table('estoquefechamentosetors')->orderBy('id')->chunk(5000,
            function ($rows) use ($ctx, $cabecalhos, $setores, $produtos) {
                $lote = [];
                foreach ($rows as $r) {
                    $this->lidos++;
                    $setor = (int) $r->setor_id;
                    $produto = (int) $r->produto_id;
                    $cab = $cabecalhos[(int) ($r->estoquefechamento_id ?? 0)] ?? null;
                    $data = $cab['data'] ?? ($r->created_at ?? null);
                    if (! isset($setores[$setor], $produtos[$produto]) || $data === null) {
                        $this->pulados++;

                        continue;
                    }
                    $quantidade = (float) ($r->quantidade ?? 0);
                    $lote[] = [
                        'id' => (int) $r->id,
                        'empresa_id' => (int) $r->empresa_id,
                        'setor_id' => $setor,
                        'produto_id' => $produto,
                        'data_fechamento' => $data,
                        'saldo_inicial' => $quantidade,
                        'saldo_final' => $quantidade,
                        'aberto' => $cab['aberto'] ?? false,
                        'created_at' => $r->created_at ?? null,
                    ];
                }
                $this->gravar($ctx, 'estoquefechamentos', $lote);
            });
    }

    /**
     * Cheques recebidos → `cheques`. A situação legada é FK (CHEQUESITUACAOS) e
     * vira o texto da situação; o titular/cliente o legado não guarda.
     */
    private function cheques(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'chequerecebidos')) {
            return;
        }
        $situacoes = [];
        if ($this->tabelaExiste($ctx, 'chequesituacaos')) {
            foreach ($ctx->legado()->table('chequesituacaos')->get(['id', 'descricao']) as $s) {
                $situacoes[(int) $s->id] = mb_strtoupper(trim((string) $s->descricao));
            }
        }
        $bancos = $this->idsDe('bancos');
        $empresas = $this->idsDe('empresas');

        $lote = [];
        foreach ($ctx->legado()->table('chequerecebidos')->orderBy('id')->get() as $r) {
            $this->lidos++;
            if (! isset($empresas[(int) $r->empresa_id])) {
                $this->pulados++;

                continue;
            }
            $lote[] = [
                'id' => (int) $r->id,
                'empresa_id' => (int) $r->empresa_id,
                'grupo_id' => (int) $r->grupo_id,
                'banco_id' => $this->ou($bancos, $r->banco_id ?? null),
                'especie' => 'R', // char(1): R = recebido, E = emitido
                'numero' => mb_substr((string) ($r->numerocheque ?? ''), 0, 30) ?: null,
                'agencia' => mb_substr((string) ($r->agencia ?? ''), 0, 20) ?: null,
                'conta_corrente' => mb_substr((string) ($r->numeroconta ?? ''), 0, 30) ?: null,
                'valor' => round((float) ($r->valor ?? 0), 2),
                'bom_para' => $r->datavencimento ?? null,
                'situacao' => mb_substr($situacoes[(int) ($r->chequesituacao_id ?? 0)] ?? 'RECEBIDO', 0, 20),
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'cheques', $lote);
    }

    /** Preço negociado por cliente (CLIENTEPRODUTOS) → clienteprecos. */
    private function precosPorCliente(MigrationContext $ctx): void
    {
        if (! $this->tabelaExiste($ctx, 'clienteprodutos')) {
            return;
        }
        $empresaDoCliente = $this->mapa('clientes', 'empresa_id');
        $produtos = $this->idsDe('produtos');

        // O destino tem UNIQUE (cliente, produto); o legado repete o par quando
        // o preço foi renegociado — vale o registro MAIS RECENTE (maior id).
        $porPar = [];
        foreach ($ctx->legado()->table('clienteprodutos')->orderBy('id')->get() as $r) {
            $this->lidos++;
            $cliente = (int) $r->cliente_id;
            $produto = (int) $r->produto_id;
            if (! isset($empresaDoCliente[$cliente], $produtos[$produto])) {
                $this->pulados++;

                continue;
            }
            if (isset($porPar[$cliente.':'.$produto])) {
                $this->pulados++; // preço antigo substituído pelo renegociado
            }
            $porPar[$cliente.':'.$produto] = [
                'id' => (int) $r->id,
                'empresa_id' => $empresaDoCliente[$cliente],
                'cliente_id' => $cliente,
                'produto_id' => $produto,
                'preco' => isset($r->preco) ? round((float) $r->preco, 2) : null,
                'desconto' => isset($r->desconto) ? round((float) $r->desconto, 2) : null,
                'created_at' => $r->created_at ?? null,
            ];
        }
        $this->gravar($ctx, 'clienteprecos', array_values($porPar));
    }

    /** id se existir no conjunto, senão null (FK opcional). */
    private function ou(array $conjunto, mixed $valor): ?int
    {
        $id = (int) ($valor ?? 0);

        return isset($conjunto[$id]) ? $id : null;
    }

    /** @param list<array<string,mixed>> $lote */
    private function gravar(MigrationContext $ctx, string $tabela, array $lote): void
    {
        if ($lote === [] || $ctx->dryRun) {
            return;
        }
        $this->gravados += $this->gravarPreservandoId($tabela, $lote, ['id'], 1000);
    }

    /** @return array<int,int> id => valor da coluna */
    private function mapa(string $tabela, string $coluna): array
    {
        $out = [];
        foreach ($this->destino()->table($tabela)->select('id', $coluna)->cursor() as $r) {
            $out[(int) $r->id] = (int) $r->{$coluna};
        }

        return $out;
    }

    /** @return array<int,true> */
    private function idsDe(string $tabela): array
    {
        $ids = [];
        foreach ($this->destino()->table($tabela)->select('id')->cursor() as $r) {
            $ids[(int) $r->id] = true;
        }

        return $ids;
    }

    private function booleano(mixed $v): bool
    {
        $v = mb_strtoupper(trim((string) ($v ?? '')));

        return in_array($v, ['1', 'S', 'T', 'TRUE', 'Y'], true);
    }

    private function tabelaDestinoExiste(string $tabela): bool
    {
        try {
            return DB::getSchemaBuilder()->hasTable($tabela);
        } catch (\Throwable) {
            return false;
        }
    }

    private function tabelaExiste(MigrationContext $ctx, string $tabela): bool
    {
        try {
            return $ctx->legado()->getSchemaBuilder()->hasTable($tabela);
        } catch (\Throwable) {
            return false;
        }
    }
}
