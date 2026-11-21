<?php

namespace App\Models\Saas;

use App\Domain\Saas\SituacaoAssinatura;
use App\Domain\Tenant\BelongsToTenant;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Assinatura de um TENANT a um plano (P2; PIE P2-A-06 / D2).
 *
 * `tenant_account_id` é o contratante. `empresa_id` é a empresa de referência
 * (por onde o contrato foi feito) e só decide sozinho na assinatura legada, sem
 * tenant — a que ficou para decisão humana na migração ou a de empresa fora da
 * fronteira SaaS. Quem resolve "a assinatura desta empresa" é `daEmpresa()`.
 *
 * Situação: ver `SituacaoAssinatura` (trial → ativa → em_atraso → suspensa →
 * cancelada). "Vigente" = libera os recursos do plano HOJE — ver `vigente()`.
 */
class Assinatura extends Model
{
    use BelongsToTenant;

    public const STATUS_TRIAL = 'trial';

    public const STATUS_ATIVA = 'ativa';

    public const STATUS_EM_ATRASO = 'em_atraso';

    public const STATUS_SUSPENSA = 'suspensa';

    public const STATUS_CANCELADA = 'cancelada';

    protected $table = 'assinaturas';

    protected $fillable = ['empresa_id', 'tenant_account_id', 'plano_id', 'status', 'inicio', 'fim', 'trial_ate', 'em_atraso_desde'];

    protected function casts(): array
    {
        return [
            'inicio' => 'date',
            'fim' => 'date',
            'trial_ate' => 'date',
            'em_atraso_desde' => 'date',
        ];
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function situacao(): SituacaoAssinatura
    {
        return SituacaoAssinatura::from($this->status);
    }

    /**
     * Assinaturas que valem para a empresa: as do TENANT dela (vínculo
     * aprovado) e, para o que ficou sem tenant, as da própria empresa.
     *
     * É assim que a filial nova herda o plano da rede sem cópia nenhuma.
     */
    public function scopeDaEmpresa(Builder $q, int $empresaId): Builder
    {
        return $q->where(fn (Builder $w) => $w
            ->whereIn('tenant_account_id', DB::table('tenant_companies')
                ->select('tenant_account_id')
                ->where('empresa_id', $empresaId)
                ->where('status', TenantCompany::STATUS_APPROVED))
            ->orWhere(fn (Builder $l) => $l->whereNull('tenant_account_id')->where('empresa_id', $empresaId)));
    }

    /** Fim da carência de quem está em atraso (inclusive). */
    public function fimDaCarencia(): ?\Carbon\CarbonInterface
    {
        return $this->em_atraso_desde?->copy()->addDays(self::carenciaDias());
    }

    public static function carenciaDias(): int
    {
        return max(0, (int) config('superadmin.assinatura.carencia_dias'));
    }

    /**
     * A assinatura libera os recursos do plano HOJE?
     *  - suspensa/cancelada → não;
     *  - trial → até `trial_ate` (quando definido);
     *  - ativa → dentro de [inicio, fim] (datas nulas = sem limite naquele lado);
     *  - em atraso → até o fim da carência. Dentro dela nada muda para a
     *    revenda: a NFC-e continua saindo (P2-A-05).
     */
    public function vigente(): bool
    {
        $hoje = now()->startOfDay();
        $situacao = SituacaoAssinatura::tryFrom((string) $this->status);

        if ($situacao === null || ! $situacao->liberaPlano()) {
            return false;
        }

        if ($situacao === SituacaoAssinatura::TRIAL) {
            return $this->trial_ate === null || $this->trial_ate->gte($hoje);
        }

        if ($situacao === SituacaoAssinatura::EM_ATRASO) {
            return $this->em_atraso_desde === null || $this->fimDaCarencia()->gte($hoje);
        }

        $depoisDoInicio = $this->inicio === null || $this->inicio->lte($hoje);
        $antesDoFim = $this->fim === null || $this->fim->gte($hoje);

        return $depoisDoInicio && $antesDoFim;
    }
}
