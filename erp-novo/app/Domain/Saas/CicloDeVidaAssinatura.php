<?php

namespace App\Domain\Saas;

use App\Models\Saas\Assinatura;
use App\Models\Saas\AssinaturaEvento;
use App\Models\Saas\FaturaPlataforma;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PIE P2-A-05 — a única porta que muda a situação de uma assinatura.
 *
 * Toda transição é conferida contra `SituacaoAssinatura::destinos()`, deixa
 * evento na assinatura e linha na trilha da plataforma, e invalida a licença.
 * O superadmin e o job diário passam por aqui: não existe "mudar o status"
 * por fora, que era como o inadimplente cortava a NFC-e sem carência.
 *
 * Quem chama garante a conexão (o superadmin já roda como owner; o job, pelo
 * `EnxergaAtravesDaRls`).
 */
class CicloDeVidaAssinatura
{
    public function __construct(
        private AuditoriaPlataforma $auditoria,
        private LicencaService $licenca,
    ) {}

    public function transicionar(Assinatura $assinatura, SituacaoAssinatura $destino, string $origem, ?string $motivo = null): Assinatura
    {
        $atual = $assinatura->situacao();
        if ($atual === $destino) {
            return $assinatura;
        }

        if (! $atual->podeIrPara($destino)) {
            throw ValidationException::withMessages([
                'status' => "Transição não permitida: {$atual->rotulo()} → {$destino->rotulo()}.",
            ]);
        }

        return DB::transaction(function () use ($assinatura, $atual, $destino, $origem, $motivo) {
            $mudancas = ['status' => $destino->value];
            // A carência conta de quando o atraso começou; sair do atraso zera.
            if ($destino === SituacaoAssinatura::EM_ATRASO) {
                $mudancas['em_atraso_desde'] = now()->toDateString();
            } elseif ($destino === SituacaoAssinatura::ATIVA) {
                $mudancas['em_atraso_desde'] = null;
            }
            $assinatura->forceFill($mudancas)->save();

            AssinaturaEvento::withoutTenant()->create([
                'empresa_id' => $assinatura->empresa_id,
                'assinatura_id' => $assinatura->id,
                'tipo' => 'status.alterado',
                'detalhes' => ['de' => $atual->value, 'para' => $destino->value, 'origem' => $origem],
            ]);

            $this->auditoria->registrar(
                acao: 'assinatura.status',
                empresaId: $assinatura->empresa_id,
                entidade: 'assinaturas',
                entidadeId: $assinatura->id,
                antes: ['status' => $atual->value],
                depois: ['status' => $destino->value, 'origem' => $origem],
                motivo: $motivo,
            );
            $this->licenca->invalidar();

            return $assinatura->refresh();
        });
    }

    /**
     * O que o job diário move (P2-A-05, parte 2):
     *  - trial com `trial_ate` passado → suspensa;
     *  - ativa com `fim` passado → em atraso (o contrato não foi renovado;
     *    entra na carência em vez de cortar no dia seguinte ao fim);
     *  - ativa com fatura da plataforma vencida em aberto → em atraso;
     *  - em atraso além da carência → suspensa.
     *
     * @return list<array{id: int, de: string, para: string}>
     */
    public function aplicarVencimentos(): array
    {
        $hoje = now()->toDateString();
        $limiteDoAtraso = now()->subDays(Assinatura::carenciaDias())->toDateString();

        $regras = [
            [SituacaoAssinatura::TRIAL, SituacaoAssinatura::SUSPENSA, fn ($q) => $q->whereNotNull('trial_ate')->where('trial_ate', '<', $hoje), 'trial vencido'],
            [SituacaoAssinatura::ATIVA, SituacaoAssinatura::EM_ATRASO, fn ($q) => $q->whereNotNull('fim')->where('fim', '<', $hoje), 'contrato vencido sem renovação'],
            // P2-A-05 parte 3: fatura da plataforma vencida e não paga abre a
            // carência — a revenda segue operando até ela acabar (regra abaixo).
            [SituacaoAssinatura::ATIVA, SituacaoAssinatura::EM_ATRASO, fn ($q) => $q->whereIn('id', FaturaPlataforma::query()
                ->select('assinatura_id')->where('situacao', FaturaPlataforma::ABERTA)->where('vencimento', '<', $hoje)), 'fatura da plataforma vencida'],
            // `<` e não `<=`: o último dia da carência ainda libera tudo
            // (`Assinatura::vigente`); a suspensão é no dia seguinte.
            [SituacaoAssinatura::EM_ATRASO, SituacaoAssinatura::SUSPENSA, fn ($q) => $q->whereNotNull('em_atraso_desde')->where('em_atraso_desde', '<', $limiteDoAtraso), 'carência esgotada'],
        ];

        $movidas = [];
        foreach ($regras as [$de, $para, $filtro, $motivo]) {
            $alvo = Assinatura::withoutTenant()->where('status', $de->value)->tap($filtro)->orderBy('id')->get();
            foreach ($alvo as $assinatura) {
                $this->transicionar($assinatura, $para, 'job:saas:assinatura:ciclo', $motivo);
                $movidas[] = ['id' => $assinatura->id, 'de' => $de->value, 'para' => $para->value];
            }
        }

        return $movidas;
    }
}
