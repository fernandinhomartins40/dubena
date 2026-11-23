<?php

namespace App\Domain\Caixa;

use App\Domain\Cobranca\SituacaoBoleto;
use App\Domain\Cobranca\SituacaoPix;
use App\Domain\Financeiro\BaixaService;
use App\Models\Caixa\Conta;
use App\Models\Cobranca\Boleto;
use App\Models\Cobranca\PixCobranca;
use App\Models\Caixa\ContaFechamento;
use App\Models\Caixa\ContaMovimento;
use App\Models\Financeiro\Financeiro;
use App\Models\Financeiro\FinanceiroParcela;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CaixaService (N6) — o componente de RISCO MÁXIMO. Saldo auditável.
 *
 * INVARIANTE (princípio #5, caso #1 do baseline): Σ contamovimentos.valor =
 * conta.saldo_atual. Toda mutação passa por movimentar(), que num MESMO lock:
 *   1) grava o movimento (valor assinado + saldo_resultante);
 *   2) atualiza conta.saldo_atual.
 * Baixa de título recebe valor líquido = parcela.valor + juros + multa - desconto;
 * o que entra no caixa é o líquido (sensível a centavo).
 */
class CaixaService
{
    public const BAIXA = 'BAIXA';

    public const TRANSFERENCIA = 'TRANSFERENCIA';

    public const ESTORNO = 'ESTORNO';

    public const AJUSTE = 'AJUSTE';

    public const ABERTURA = 'ABERTURA';

    public function __construct(private BaixaService $baixas) {}

    /**
     * Movimento atômico de conta. `valor` ASSINADO (+entrada / -saída).
     *
     * Regra do legado: NÃO se lança em caixa fechado, salvo "lançamento em caixa
     * fechado" explícito (com permissão). Aqui isso é o flag `permitir_fechado` em
     * `$extra` — só os callers internos legítimos (abertura, lançamento autorizado)
     * o setam; o caminho normal recusa o movimento num caixa fechado.
     *
     * @param  array<string,mixed>  $extra  juros/multa/desconto/origem/origem_id/permitir_fechado/...
     */
    public function movimentar(
        int $contaId,
        float $valor,
        string $tipo,
        int $empresaId,
        array $extra = [],
    ): ContaMovimento {
        $permitirFechado = (bool) ($extra['permitir_fechado'] ?? false);

        return DB::transaction(function () use ($contaId, $valor, $tipo, $empresaId, $extra, $permitirFechado) {
            $conta = Conta::withoutTenant()
                ->whereKey($contaId)
                ->where('empresa_id', $empresaId)
                ->lockForUpdate()
                ->first();
            if (! $conta) {
                throw ValidationException::withMessages(['conta' => 'Conta não pertence à empresa da operação.']);
            }

            if ($conta->fechado && ! $permitirFechado) {
                throw ValidationException::withMessages([
                    'conta' => 'Caixa fechado: abra o caixa antes de lançar (ou use lançamento em caixa fechado autorizado).',
                ]);
            }

            $novoSaldo = round((float) $conta->saldo_atual + $valor, 2);
            $conta->saldo_atual = $novoSaldo;
            $conta->save();

            return ContaMovimento::create(array_merge([
                'empresa_id' => $conta->empresa_id,
                'conta_id' => $conta->id,
                'tipo' => $tipo,
                'valor' => round($valor, 2),
                'saldo_resultante' => $novoSaldo,
                'datahora' => $extra['datahora'] ?? now(),
            ], array_intersect_key($extra, array_flip([
                'contamovimentotipo_id', 'financeiroparcela_id', 'pagarreceber', 'juros',
                'multa', 'desconto', 'descricao', 'origem', 'origem_id', 'estorno_de_id', 'user_id',
            ]))));
        });
    }

    /** Abre o caixa de uma conta (registra fechamento aberto com saldo inicial). */
    public function abrir(int $contaId, int $empresaId, ?string $datahora = null, ?int $userId = null): ContaFechamento
    {
        return DB::transaction(function () use ($contaId, $empresaId, $datahora, $userId) {
            $conta = Conta::withoutTenant()->whereKey($contaId)->where('empresa_id', $empresaId)->lockForUpdate()->firstOrFail();
            if (! $conta->fechado && ContaFechamento::withoutTenant()->where('conta_id', $conta->id)->where('aberto', true)->exists()) {
                throw ValidationException::withMessages(['conta' => 'Caixa já está aberto.']);
            }

            $conta->update(['fechado' => false]);

            return ContaFechamento::create([
                'empresa_id' => $conta->empresa_id,
                'conta_id' => $conta->id,
                'user_id' => $userId,
                'abertura' => $datahora ?? now(),
                'saldo_inicial' => $conta->saldo_atual,
                'aberto' => true,
            ]);
        });
    }

    /** Fecha o caixa: grava saldo final no fechamento aberto. */
    public function fechar(int $contaId, int $empresaId, ?string $datahora = null): ContaFechamento
    {
        return DB::transaction(function () use ($contaId, $empresaId, $datahora) {
            $conta = Conta::withoutTenant()->whereKey($contaId)->where('empresa_id', $empresaId)->lockForUpdate()->firstOrFail();
            $fechamento = ContaFechamento::withoutTenant()
                ->where('conta_id', $conta->id)->where('aberto', true)
                ->orderByDesc('abertura')->first();

            if (! $fechamento) {
                throw ValidationException::withMessages(['conta' => 'Não há caixa aberto para fechar.']);
            }

            $fechamento->update([
                'fechamento' => $datahora ?? now(),
                'saldo_final' => $conta->saldo_atual,
                'aberto' => false,
            ]);
            $conta->update(['fechado' => true]);

            return $fechamento->refresh();
        });
    }

    /**
     * Baixa uma parcela de financeiro numa conta. O líquido que entra no caixa é
     * valor + juros + multa - desconto. Atualiza a parcela (baixado/efetivado).
     */
    public function baixarParcela(
        int $contaId,
        int $parcelaId,
        int $empresaId,
        float $juros = 0,
        float $multa = 0,
        float $desconto = 0,
        ?int $userId = null,
        ?float $valorRecebido = null,
    ): ContaMovimento {
        return DB::transaction(function () use ($contaId, $parcelaId, $empresaId, $juros, $multa, $desconto, $userId, $valorRecebido) {
            $parcela = FinanceiroParcela::query()->with('financeiro')->lockForUpdate()->findOrFail($parcelaId);

            // F00.5 — revalidação de tenant: `financeiroparcelas` não tem empresa_id
            // próprio (é filha de `financeiros`). Como o id vem do request, garantimos
            // que o título-pai pertence à empresa ativa (Financeiro é tenant-scoped),
            // evitando baixar parcela de OUTRA empresa (IDOR apontado na auditoria).
            if (! Financeiro::withoutTenant()->whereKey($parcela->financeiro_id)->where('empresa_id', $empresaId)->exists()) {
                throw ValidationException::withMessages(['parcela' => 'Parcela não pertence à empresa ativa.']);
            }

            if ($parcela->baixado) {
                throw ValidationException::withMessages(['parcela' => 'Parcela já baixada.']);
            }

            $pagarReceber = $parcela->financeiro->pagarreceber; // P / R
            // PIE R2-08: juros/multa/desconto negativos ou desconto maior que a
            // parcela produziam um "recebimento" negativo — o caixa SAÍA
            // dinheiro numa baixa de conta a receber. Líquido zero (perdão
            // integral) continua permitido.
            if ($juros < 0 || $multa < 0 || $desconto < 0) {
                throw ValidationException::withMessages(['baixa' => 'Juros, multa e desconto não podem ser negativos.']);
            }
            $liquido = round((float) $parcela->valor + $juros + $multa - $desconto, 2);
            if ($liquido < 0) {
                throw ValidationException::withMessages(['desconto' => 'Desconto maior que o valor da parcela com juros e multa.']);
            }
            if ($valorRecebido !== null) {
                $liquido = $this->separarRecebimentoParcial($parcela, $liquido, round($valorRecebido, 2), $juros, $multa, $desconto);
            }
            // Recebimento entra (+) no caixa; pagamento sai (-).
            $valorAssinado = $pagarReceber === 'R' ? $liquido : -$liquido;

            $mov = $this->movimentar($contaId, $valorAssinado, self::BAIXA, $empresaId, [
                'financeiroparcela_id' => $parcela->id,
                'pagarreceber' => $pagarReceber,
                'juros' => $juros,
                'multa' => $multa,
                'desconto' => $desconto,
                'origem' => 'baixa',
                'origem_id' => $parcela->id,
                'descricao' => "Baixa parcela #{$parcela->numero} do título #{$parcela->financeiro_id}",
                'user_id' => $userId,
            ]);

            $this->baixas->baixar($parcela->id, $empresaId, $liquido, 'caixa');

            return $mov;
        });
    }

    /**
     * Quita `valor` de uma parcela SEM movimento de conta — para o que já foi
     * pago por outro título (vale-gás resgatado na entrega, decisão do dono
     * 22/11). O dinheiro do vale entrou quando o título DO VALE foi baixado;
     * lançar de novo no caixa contaria a mesma receita duas vezes.
     *
     * Mesma divisão do recebimento parcial: a parte quitada fica baixada e o
     * resto nasce como parcela aberta do mesmo título, que é o que o malote
     * cobra. Valor acima da parcela é recusado (quem chama distribui).
     */
    public function quitarSemMovimento(int $parcelaId, int $empresaId, float $valor, string $origem): void
    {
        DB::transaction(function () use ($parcelaId, $empresaId, $valor, $origem) {
            $parcela = FinanceiroParcela::withoutTenant()->lockForUpdate()->findOrFail($parcelaId);
            if (! Financeiro::withoutTenant()->whereKey($parcela->financeiro_id)->where('empresa_id', $empresaId)->exists()) {
                throw ValidationException::withMessages(['parcela' => 'Parcela não pertence à empresa ativa.']);
            }
            if ($parcela->baixado) {
                throw ValidationException::withMessages(['parcela' => 'Parcela já baixada.']);
            }

            $quitado = $this->separarRecebimentoParcial($parcela, round((float) $parcela->valor, 2), round($valor, 2), 0, 0, 0);
            $this->baixas->baixar($parcela->id, $empresaId, $quitado, $origem);
        });
    }

    /**
     * Recebimento PARCIAL (PIE P2-D-16): o cliente pagou só parte. Mesmo modelo
     * do legado (`CaixaController::baixar` com `parcial`): a parcela se divide
     * em duas — a parte paga é baixada e o restante nasce como parcela nova do
     * MESMO título, com o mesmo vencimento. Σ parcelas do título não muda, e o
     * estorno da parte paga reabre só ela (o total em aberto volta ao original).
     *
     * Juros e multa são quitados primeiro (Código Civil, art. 354: havendo
     * capital e juros, o pagamento imputa-se primeiro nos juros); o desconto
     * concedido vale para este recebimento. O que sobra abate o principal.
     *
     * Fail-closed: com boleto registrado ou PIX ativo na parcela, recusa — o
     * banco ainda pode liquidar o valor cheio, e a baixa externa cairia numa
     * parcela já reduzida (recebimento em dobro que só a conciliação acharia).
     *
     * Chamado já dentro da transação e com a parcela travada. Devolve o
     * líquido que entra no caixa.
     */
    private function separarRecebimentoParcial(
        FinanceiroParcela $parcela,
        float $liquido,
        float $recebido,
        float $juros,
        float $multa,
        float $desconto,
    ): float {
        if ($recebido <= 0) {
            throw ValidationException::withMessages(['valor_recebido' => 'O valor recebido precisa ser maior que zero.']);
        }
        if ($recebido > $liquido) {
            throw ValidationException::withMessages(['valor_recebido' => 'O valor recebido é maior que o total da parcela com juros, multa e desconto.']);
        }
        if ($recebido === $liquido) {
            return $liquido; // é o integral
        }

        $principalPago = round($recebido - $juros - $multa + $desconto, 2);
        if ($principalPago <= 0) {
            throw ValidationException::withMessages(['valor_recebido' => 'O valor recebido não cobre os juros e a multa: aumente o valor ou retire os encargos.']);
        }

        $cobrancaViva = Boleto::withoutTenant()->where('financeiroparcela_id', $parcela->id)
            ->whereIn('situacao', [SituacaoBoleto::PENDENTE->value, SituacaoBoleto::REGISTRADO->value])->exists()
            || PixCobranca::withoutTenant()->where('financeiroparcela_id', $parcela->id)
                ->where('situacao', SituacaoPix::ATIVA->value)->exists();
        if ($cobrancaViva) {
            throw ValidationException::withMessages(['valor_recebido' => 'Esta parcela tem boleto ou PIX em aberto no banco: receba o valor integral ou cancele a cobrança antes do recebimento parcial.']);
        }

        $restante = round((float) $parcela->valor - $principalPago, 2);
        $numero = (int) FinanceiroParcela::withoutTenant()->where('financeiro_id', $parcela->financeiro_id)->max('numero') + 1;

        FinanceiroParcela::create([
            'tenant_account_id' => $parcela->tenant_account_id,
            'financeiro_id' => $parcela->financeiro_id,
            'numero' => $numero,
            'vencimento' => $parcela->vencimento->toDateString(),
            'valor' => $restante,
            'desconto' => 0,
        ]);
        $parcela->update(['valor' => $principalPago]);

        return $recebido;
    }

    /**
     * Baixa VÁRIAS parcelas numa conta, em UMA transação (tudo-ou-nada). Espelha
     * o `baixarTitulos` do legado: o operador seleciona N títulos e baixa em lote.
     *
     * @param  list<array{parcela_id:int, juros?:float, multa?:float, desconto?:float}>  $itens
     * @return list<ContaMovimento>
     */
    public function baixarTitulos(int $contaId, array $itens, int $empresaId, ?int $userId = null): array
    {
        if ($itens === []) {
            throw ValidationException::withMessages(['itens' => 'Selecione ao menos um título para baixar.']);
        }

        return DB::transaction(function () use ($contaId, $itens, $empresaId, $userId) {
            $movimentos = [];
            foreach ($itens as $i) {
                $movimentos[] = $this->baixarParcela(
                    $contaId,
                    (int) $i['parcela_id'],
                    $empresaId,
                    (float) ($i['juros'] ?? 0),
                    (float) ($i['multa'] ?? 0),
                    (float) ($i['desconto'] ?? 0),
                    $userId,
                );
            }

            return $movimentos;
        });
    }

    /**
     * Lançamento AUTORIZADO em caixa fechado (retroativo) — espelha o
     * `movimentarCaixaFechado` do legado. Exige decisão de quem chama (controller
     * valida a permissão 'caixa.edit' + a intenção explícita).
     *
     * @param  array<string,mixed>  $extra
     */
    public function lancarEmCaixaFechado(int $contaId, float $valor, string $tipo, int $empresaId, array $extra = []): ContaMovimento
    {
        return $this->movimentar($contaId, $valor, $tipo, $empresaId, array_merge($extra, ['permitir_fechado' => true]));
    }

    /**
     * Transferência entre contas (saída de uma, entrada na outra) — atômica.
     *
     * @return array{saida: ContaMovimento, entrada: ContaMovimento}
     */
    public function transferir(
        int $contaOrigem,
        int $contaDestino,
        float $valor,
        int $empresaId,
        ?int $userId = null,
    ): array {
        if ($contaOrigem === $contaDestino) {
            throw ValidationException::withMessages(['conta_destino' => 'Contas de origem e destino devem ser diferentes.']);
        }
        $valor = abs(round($valor, 2));

        // Contenção F0-04/A-12.2: validar o owner no serviço, antes do primeiro
        // movimento. `movimentar()` usa withoutTenant para o lock; sem esta
        // pré-condição, dois ids globais permitiriam transferir em outro tenant.
        $contasValidas = Conta::withoutTenant()
            ->where('empresa_id', $empresaId)
            ->whereIn('id', [$contaOrigem, $contaDestino])
            ->count();
        if ($contasValidas !== 2) {
            throw ValidationException::withMessages([
                'contas' => 'As contas de origem e destino devem pertencer à empresa ativa.',
            ]);
        }

        return DB::transaction(function () use ($contaOrigem, $contaDestino, $valor, $empresaId, $userId) {
            $saida = $this->movimentar($contaOrigem, -$valor, self::TRANSFERENCIA, $empresaId, [
                'origem' => 'transferencia', 'origem_id' => $contaDestino, 'descricao' => 'Transferência enviada', 'user_id' => $userId,
            ]);
            $entrada = $this->movimentar($contaDestino, $valor, self::TRANSFERENCIA, $empresaId, [
                'origem' => 'transferencia', 'origem_id' => $contaOrigem, 'descricao' => 'Transferência recebida', 'user_id' => $userId,
            ]);

            return ['saida' => $saida, 'entrada' => $entrada];
        });
    }

    /**
     * Estorna um movimento: gera o movimento inverso (mantém o histórico) e, se for
     * baixa de parcela, reabre a parcela.
     */
    public function estornar(int $movimentoId, int $empresaId, ?int $userId = null): ContaMovimento
    {
        return DB::transaction(function () use ($movimentoId, $empresaId, $userId) {
            $original = ContaMovimento::withoutTenant()
                ->whereKey($movimentoId)
                ->where('empresa_id', $empresaId)
                ->lockForUpdate()
                ->firstOrFail();
            if ($original->tipo === self::ESTORNO || $original->estorno_de_id) {
                throw ValidationException::withMessages(['movimento' => 'Movimento de estorno não pode ser estornado.']);
            }

            // Só se impedia estornar um ESTORNO; estornar duas vezes o mesmo
            // movimento revertia o dinheiro em dobro, e Σ movimentos seguia
            // batendo com o saldo — a conferência não acusaria. O lock acima
            // serializa duas requisições, e esta checagem roda depois dele.
            // O índice único em `estorno_de_id` é a garantia no banco.
            if (ContaMovimento::withoutTenant()->where('estorno_de_id', $original->id)->exists()) {
                throw ValidationException::withMessages(['movimento' => 'Este movimento já foi estornado.']);
            }

            // Estorno é correção: permitido mesmo com o caixa fechado.
            $inverso = $this->movimentar($original->conta_id, -(float) $original->valor, self::ESTORNO, $empresaId, [
                'estorno_de_id' => $original->id,
                'origem' => 'estorno',
                'origem_id' => $original->id,
                'descricao' => "Estorno do movimento #{$original->id}",
                'user_id' => $userId,
                'permitir_fechado' => true,
            ]);

            // Reabre a parcela pela PORTA UNICA, se a origem era uma baixa.
            //
            // Antes esta escrita era direta no model, e sem a verificacao de
            // empresa que a baixa faz — a unica protecao era o global scope de
            // tenant, que nao vale em job nem em comando de console, que e
            // exatamente onde um estorno em lote roda (F5-02).
            if ($original->financeiroparcela_id) {
                $this->baixas->reabrir((int) $original->financeiroparcela_id, $empresaId, 'estorno');
            }

            return $inverso;
        });
    }

    /**
     * Cria uma conta com o saldo inicial registrado como movimento de ABERTURA,
     * de modo que a invariante Σ movimentos = saldo_atual valha desde o início.
     *
     * @param  array<string,mixed>  $dados
     */
    public function criarConta(array $dados): Conta
    {
        $inicial = round((float) ($dados['saldo_inicial'] ?? 0), 2);

        return DB::transaction(function () use ($dados, $inicial) {
            $conta = Conta::create(array_merge($dados, ['saldo_inicial' => $inicial, 'saldo_atual' => 0]));

            if ($inicial != 0.0) {
                $this->movimentar($conta->id, $inicial, self::ABERTURA, (int) $conta->empresa_id, [
                    'origem' => 'abertura', 'descricao' => 'Saldo inicial',
                ]);
            }

            return $conta->refresh();
        });
    }

    /** Saldo derivado dos movimentos (a fonte da verdade). Invariante: == saldo_atual. */
    public function saldoDerivado(int $contaId): float
    {
        return round((float) ContaMovimento::query()->where('conta_id', $contaId)->sum('valor'), 2);
    }
}
