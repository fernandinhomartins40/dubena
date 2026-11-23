<?php

namespace App\Domain\Saas;

use App\Domain\Shared\TenantCache;
use App\Domain\Tenant\ConexaoDeOwner;
use App\Domain\Tenant\TenantContext;
use App\Models\Saas\Assinatura;
use App\Models\Saas\LimiteOverride;
use App\Models\Saas\PlanoLimite;
use App\Models\Saas\RecursoOverride;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Cache;

/**
 * LicencaService (P2) — resolve os RECURSOS (feature-flags) efetivos de uma
 * empresa, combinando a assinatura vigente do TENANT (plano) com os overrides
 * da empresa (add-on/cortesia local, D2).
 *
 * Regra de resolução (do mais forte para o mais fraco):
 *   1. override habilitado=false → recurso DESLIGADO (bloqueio explícito vence tudo);
 *   2. override habilitado=true  → recurso LIGADO (cortesia/piloto vence o plano);
 *   3. assinatura vigente         → recursos do plano LIGADOS;
 *   4. nada disso                 → recurso DESLIGADO.
 *
 * PIE P2-A-06: a assinatura é procurada pelo tenant da empresa
 * (`Assinatura::daEmpresa`), então a filial herda o plano da rede.
 *
 * O contrato é lido pela conexão de OWNER. É dado da plataforma sobre o tenant,
 * não dado do tenant, e precisa ser lido em contextos sem envelope: login do
 * app, autorização de canal, marketplace público e o job diário. Pelo runtime,
 * sob RLS, esses caminhos leriam zero linhas e negariam tudo sem erro.
 */
class LicencaService
{
    private const CACHE_TTL = 300; // 5 min

    public function __construct(
        private TenantContext $tenant,
        private TenantCache $cache,
    ) {}

    /** A empresa ativa tem o recurso habilitado? */
    public function recursoHabilitado(string $chave, ?int $empresaId = null): bool
    {
        return in_array($chave, $this->recursosEfetivos($empresaId), true);
    }

    /**
     * O recurso está liberado, considerando o interruptor `SAAS_ENFORCE_LICENCA`?
     * Desligado, tudo passa: a operação atual não cai porque a grade mudou.
     */
    public function permite(string $chave, ?int $empresaId = null): bool
    {
        return ! config('saas_transformation.enforcement.licenca') || $this->recursoHabilitado($chave, $empresaId);
    }

    /**
     * Barra com 402 explicativo quando o recurso não está liberado.
     *
     * @throws HttpResponseException
     */
    public function exigir(string $chave, ?int $empresaId = null): void
    {
        if (! $this->permite($chave, $empresaId)) {
            throw new HttpResponseException(response()->json($this->bloqueio($chave, $empresaId), 402));
        }
    }

    /** Existe assinatura vigente (trial/ativa/em atraso na carência) para a empresa? */
    public function assinaturaAtiva(?int $empresaId = null): bool
    {
        return $this->assinaturaVigente($empresaId) !== null;
    }

    /**
     * Recursos efetivos da empresa ativa (lista de chaves).
     *
     * @return list<string>
     */
    public function recursosEfetivos(?int $empresaId = null): array
    {
        $empresaId ??= $this->tenant->empresaId();
        if ($empresaId === null) {
            return [];
        }

        return $this->cache->remember($this->chaveCache('recursos', $empresaId), self::CACHE_TTL,
            fn () => ConexaoDeOwner::executar(fn () => $this->calcular($empresaId)));
    }

    /**
     * Invalida o cache de licença.
     *
     * A chave leva uma VERSÃO global, e invalidar é trocar a versão. Apagar a
     * chave não funcionava: o `TenantCache` prefixa com a empresa ATIVA, e quem
     * muda o plano (superadmin, console) não tem empresa ativa — o `forget`
     * apagava uma chave que ninguém lia, e a mudança só valia depois do TTL. E
     * com a assinatura no tenant, mudar o plano afeta todas as empresas dele.
     */
    public function invalidar(?int $empresaId = null): void
    {
        Cache::forever('licenca:versao', $this->versao() + 1);
    }

    /**
     * Teto contratado para um limite. `null` = ilimitado — F2-03.
     *
     * Sem assinatura vigente o teto é ZERO, não ilimitado: é o mesmo
     * fail-closed dos recursos. Quem não contratou não cria nada.
     *
     * Ordem: override da empresa (cortesia/piloto) > limite do plano > ausência
     * de declaração, que significa ilimitado — não inventamos teto para plano
     * que nunca o declarou.
     */
    public function limite(string $chave, ?int $empresaId = null): ?int
    {
        $empresaId ??= $this->tenant->empresaId();
        if ($empresaId === null) {
            return 0;
        }

        $limites = $this->cache->remember($this->chaveCache('limites', $empresaId), self::CACHE_TTL,
            fn () => ConexaoDeOwner::executar(fn () => $this->calcularLimites($empresaId)));

        // A chave só some do mapa quando o plano não a declara: ilimitado.
        return array_key_exists($chave, $limites) ? $limites[$chave] : null;
    }

    /**
     * O uso atual cabe no teto contratado?
     *
     * `$aCriar` é quanto se pretende adicionar — a pergunta é sempre "posso
     * criar mais um?", não "já estourei?".
     */
    public function dentroDoLimite(string $chave, int $usoAtual, ?int $empresaId = null, int $aCriar = 1): bool
    {
        $teto = $this->limite($chave, $empresaId);

        return $teto === null || ($usoAtual + $aCriar) <= $teto;
    }

    /**
     * A assinatura que hoje representa o contrato da empresa: a mais recente
     * do tenant que não foi cancelada, ou, sem nenhuma, a última cancelada (o
     * "Meu plano" precisa dizer que o contrato acabou, não que nunca existiu).
     */
    public function assinaturaCorrente(?int $empresaId = null): ?Assinatura
    {
        $empresaId ??= $this->tenant->empresaId();
        if ($empresaId === null) {
            return null;
        }

        return ConexaoDeOwner::executar(fn () => Assinatura::withoutTenant()
            ->with('plano.recursos')
            ->daEmpresa($empresaId)
            ->orderByRaw('CASE WHEN status = ? THEN 1 ELSE 0 END', [Assinatura::STATUS_CANCELADA])
            ->orderByDesc('id')
            ->first());
    }

    /**
     * Situação do contrato e o que o plano inclui, cacheado com a licença.
     *
     * @return array{situacao: ?string, plano: ?string, plano_recursos: list<string>}
     */
    public function estado(?int $empresaId = null): array
    {
        $empresaId ??= $this->tenant->empresaId();
        if ($empresaId === null) {
            return ['situacao' => null, 'plano' => null, 'plano_recursos' => []];
        }

        return $this->cache->remember($this->chaveCache('estado', $empresaId), self::CACHE_TTL, function () use ($empresaId) {
            $a = $this->assinaturaCorrente($empresaId);

            return [
                'situacao' => $a?->status,
                'plano' => $a?->plano?->nome,
                'plano_recursos' => $a?->plano?->chavesDeRecurso() ?? [],
            ];
        });
    }

    /**
     * Revenda suspensa ou cancelada: o núcleo fica só leitura (P2-A-05 e
     * decisão do dono de 22/11). Sem assinatura nenhuma NÃO entra aqui — isso
     * já nega os módulos opcionais, e travar o núcleo de quem não tem contrato
     * mudaria a regra de quem opera antes da conversão (ver `SituacaoAssinatura`).
     */
    public function nucleoSomenteLeitura(?int $empresaId = null): bool
    {
        $situacao = SituacaoAssinatura::tryFrom((string) $this->estado($empresaId)['situacao']);

        return $situacao !== null && $situacao->nucleoSomenteLeitura();
    }

    /**
     * Corpo do 402: o motivo e o que fazer. Antes era só "Recurso não
     * disponível no plano contratado" — a revenda não sabia se o problema era
     * o plano, o pagamento ou o trial.
     *
     * @return array{message: string, motivo: string, recurso: ?string, situacao: ?string, acao: string}
     */
    public function bloqueio(?string $chave, ?int $empresaId = null): array
    {
        $estado = $this->estado($empresaId);
        $situacao = SituacaoAssinatura::tryFrom((string) $estado['situacao']);
        $nome = $chave !== null ? (RecursoCatalogo::comDescricoes()[$chave] ?? $chave) : 'Esta operação';

        [$motivo, $message, $acao] = match (true) {
            $situacao === null => [
                'sem_assinatura',
                "{$nome}: a empresa não tem plano contratado.",
                'Procure o suporte da plataforma para contratar um plano.',
            ],
            // Cancelada não tem o que "regularizar": o contrato acabou.
            $situacao === SituacaoAssinatura::CANCELADA => [
                'assinatura_cancelada',
                "{$nome}: a assinatura foi cancelada. O sistema está somente leitura: consulte e exporte os seus dados.",
                'Para voltar a operar, contrate um plano com a plataforma. Veja em "Meu plano".',
            ],
            $situacao->nucleoSomenteLeitura() => [
                'assinatura_'.$situacao->value,
                "{$nome}: a assinatura está {$situacao->rotulo()}. O sistema está em modo de consulta.",
                'Regularize a assinatura com a plataforma; os dados continuam disponíveis para consulta. Veja em "Meu plano".',
            ],
            ! in_array($chave, $estado['plano_recursos'], true) => [
                'recurso_fora_do_plano',
                "{$nome} não faz parte do plano {$estado['plano']}.",
                'Peça a mudança de plano à plataforma. Veja o que o seu plano inclui em "Meu plano".',
            ],
            $situacao === SituacaoAssinatura::TRIAL => [
                'trial_vencido',
                "{$nome}: o período de teste terminou.",
                'Contrate o plano com a plataforma para continuar usando. Veja em "Meu plano".',
            ],
            default => [
                'assinatura_fora_da_vigencia',
                "{$nome}: a assinatura do plano {$estado['plano']} está fora da vigência.",
                'Procure a plataforma para renovar o contrato. Veja em "Meu plano".',
            ],
        };

        return [
            'message' => $message,
            'motivo' => $motivo,
            'recurso' => $chave,
            'situacao' => $situacao?->value,
            'acao' => $acao,
        ];
    }

    private function versao(): int
    {
        return (int) Cache::get('licenca:versao', 0);
    }

    private function chaveCache(string $tipo, int $empresaId): string
    {
        return "licenca:{$tipo}:{$empresaId}:v".$this->versao();
    }

    /**
     * Limites efetivos da empresa: plano + overrides vigentes.
     *
     * @return array<string, int|null>
     */
    private function calcularLimites(int $empresaId): array
    {
        $assinatura = $this->assinaturaVigente($empresaId);
        if ($assinatura === null) {
            // Fail-closed: sem contrato, teto zero em tudo que o catálogo conhece.
            return array_fill_keys(RecursoCatalogo::chavesDeLimite(), 0);
        }

        $limites = PlanoLimite::query()
            ->where('plano_id', $assinatura->plano_id)
            ->pluck('valor', 'limite_chave')
            ->map(fn ($v) => $v === null ? null : (int) $v)
            ->all();

        // Override expirado não vale: cortesia com prazo tem de acabar sozinha.
        $overrides = LimiteOverride::withoutTenant()
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->whereNull('expira_em')->orWhere('expira_em', '>', now()))
            ->pluck('valor', 'limite_chave');

        foreach ($overrides as $chave => $valor) {
            $limites[$chave] = $valor === null ? null : (int) $valor;
        }

        return $limites;
    }

    /**
     * Calcula os recursos efetivos: base do plano vigente + overrides por empresa.
     *
     * @return list<string>
     */
    private function calcular(int $empresaId): array
    {
        // Override expirado deixa de valer (F2-03): cortesia e piloto têm prazo,
        // e sem esta cláusula um "30 dias" viraria permanente por esquecimento.
        // `expira_em` nulo = sem prazo, que é o caso das linhas antigas.
        $overrides = RecursoOverride::withoutTenant()
            ->where('empresa_id', $empresaId)
            ->where(fn ($q) => $q->whereNull('expira_em')->orWhere('expira_em', '>', now()))
            ->pluck('habilitado', 'recurso_chave'); // chave => bool

        $assinatura = $this->assinaturaVigente($empresaId);

        // Base: recursos do plano da assinatura vigente (vazio se não vigente).
        $base = $assinatura
            ? $assinatura->plano?->chavesDeRecurso() ?? []
            : [];

        $efetivos = array_fill_keys($base, true);

        // Aplica overrides (sobrepõem o plano em ambos os sentidos).
        foreach ($overrides as $chave => $habilitado) {
            if ($habilitado) {
                $efetivos[$chave] = true;
            } else {
                unset($efetivos[$chave]);
            }
        }

        // Só recursos conhecidos do catálogo (descarta chaves órfãs).
        return array_values(array_filter(
            array_keys($efetivos),
            fn (string $c) => RecursoCatalogo::existe($c),
        ));
    }

    /** A assinatura que libera o plano hoje, se houver (senão null). */
    private function assinaturaVigente(?int $empresaId): ?Assinatura
    {
        $empresaId ??= $this->tenant->empresaId();
        if ($empresaId === null) {
            return null;
        }

        $assinatura = ConexaoDeOwner::executar(fn () => Assinatura::withoutTenant()
            ->with('plano.recursos')
            ->daEmpresa($empresaId)
            ->whereIn('status', [Assinatura::STATUS_TRIAL, Assinatura::STATUS_ATIVA, Assinatura::STATUS_EM_ATRASO])
            ->orderByDesc('id')
            ->first());

        return ($assinatura && $assinatura->vigente()) ? $assinatura : null;
    }
}
