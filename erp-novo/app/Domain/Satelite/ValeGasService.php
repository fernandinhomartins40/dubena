<?php

namespace App\Domain\Satelite;

use App\Domain\Financeiro\FinanceiroService;
use App\Models\Satelite\ValeGas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * ValeGasService (N8) — cupom pré-pago. Emite (gera código + financeiro a receber),
 * paga, utiliza (resgate num pedido) e cancela — máquina de estados por enum.
 */
class ValeGasService
{
    public function __construct(private FinanceiroService $financeiro)
    {
    }

    /** @param array<string,mixed> $dados */
    public function emitir(array $dados): ValeGas
    {
        $valor = round((float) $dados['valor'], 2);
        if ($valor <= 0) {
            throw ValidationException::withMessages(['valor' => 'Valor do vale deve ser positivo.']);
        }

        return DB::transaction(function () use ($dados, $valor) {
            $vale = ValeGas::create(array_merge($dados, [
                'codigo' => $dados['codigo'] ?? $this->gerarCodigo(),
                'valor' => $valor,
                'situacao' => SituacaoValeGas::EMITIDO->value,
            ]));

            // Financeiro a receber do cliente pelo cupom (gerador único N5).
            if (! empty($dados['cliente_id'])) {
                $fin = $this->financeiro->criar([
                    'empresa_id' => $vale->empresa_id,
                    'grupo_id' => $vale->grupo_id,
                    'cliente_id' => $vale->cliente_id,
                    'pagarreceber' => 'R',
                    'descricao' => "Vale-gás {$vale->codigo}",
                    'valor' => $valor,
                    'origem' => 'vale_gas',
                    'origem_id' => $vale->id,
                ]);
                $vale->update(['financeiro_id' => $fin->id]);
            }

            return $vale->refresh();
        });
    }

    public function mudarSituacao(ValeGas $vale, SituacaoValeGas $destino, ?int $pedidoId = null): ValeGas
    {
        if (! $vale->situacao->podeIrPara($destino)) {
            throw ValidationException::withMessages([
                'situacao' => "Transição inválida: {$vale->situacao->value} → {$destino->value}.",
            ]);
        }

        $extra = [];
        if ($destino === SituacaoValeGas::UTILIZADO) {
            $extra = ['pedido_id' => $pedidoId, 'utilizado_em' => now()];
        }

        $vale->update(array_merge(['situacao' => $destino->value], $extra));

        return $vale->refresh();
    }

    /**
     * Por que este vale NÃO pode ser aceito na porta, ou null se pode.
     *
     * PIE P2-C-02: só vale PAGO e dentro da validade. Uma regra só, usada pela
     * consulta do app e pelo resgate na conclusão — se divergissem, o app diria
     * "aceite" a um vale que a conclusão recusa.
     */
    public static function motivoRecusa(ValeGas $vale): ?string
    {
        return match (true) {
            $vale->situacao === SituacaoValeGas::CANCELADO => 'Vale Gás cancelado.',
            $vale->situacao === SituacaoValeGas::UTILIZADO || $vale->utilizado_em !== null => 'Vale Gás já utilizado anteriormente.',
            $vale->situacao !== SituacaoValeGas::PAGO => 'Vale Gás ainda não pago ou expirado — não aceite.',
            $vale->validade !== null && $vale->validade->lt(today()) => 'Vale Gás vencido em '.$vale->validade->format('d/m/Y').'.',
            default => null,
        };
    }

    /**
     * Resgata o vale num pedido (PIE P2-C-02). Chamar DENTRO da transação da
     * conclusão: o lock serializa dois entregadores com o mesmo código, e o
     * segundo enxerga o UTILIZADO do primeiro; se a conclusão falhar depois, o
     * resgate é desfeito junto.
     */
    public function resgatar(int $empresaId, string $codigo, int $pedidoId): ValeGas
    {
        $vale = ValeGas::query()
            ->where('empresa_id', $empresaId)
            ->where('codigo', trim($codigo))
            ->lockForUpdate()
            ->first();

        $motivo = $vale === null ? 'Vale Gás não encontrado.' : self::motivoRecusa($vale);
        if ($motivo !== null) {
            throw ValidationException::withMessages(['vale_gas_codigo' => $motivo]);
        }

        return $this->mudarSituacao($vale, SituacaoValeGas::UTILIZADO, $pedidoId);
    }

    private function gerarCodigo(): string
    {
        return 'VG-'.Str::upper(Str::random(8));
    }
}
