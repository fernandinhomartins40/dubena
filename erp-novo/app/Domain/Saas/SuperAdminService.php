<?php

namespace App\Domain\Saas;

use App\Models\Empresa;
use App\Models\Saas\Assinatura;
use App\Models\Saas\AssinaturaEvento;
use App\Models\Saas\LimiteOverride;
use App\Models\Saas\Plano;
use App\Models\Saas\PlanoLimite;
use App\Models\Saas\RecursoOverride;
use App\Models\Saas\TenantCompany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * SuperAdminService (P4) — o ÚNICO ponto autorizado a cruzar tenants.
 *
 * O guard 'platform' NÃO seta `app.empresa_id` nem resolve tenant: a RLS do
 * Postgres não restringe (sem variável = não filtra) e o global scope de tenant
 * fica inativo — o SuperAdmin enxerga todas as empresas. Models tenant-scoped
 * (Assinatura/RecursoOverride/AssinaturaEvento) são lidos com withoutTenant() por
 * garantia; `Empresa` é a raiz do tenant (não tem o trait) e já é cross-tenant.
 * Em troca, TODA mutação é AUDITADA (AuditoriaPlataforma) e invalida o cache de
 * licença do tenant afetado. Nenhuma operação cross-tenant existe fora deste service.
 */
class SuperAdminService
{
    public function __construct(
        private AuditoriaPlataforma $auditoria,
        private LicencaService $licenca,
        private CicloDeVidaAssinatura $ciclo,
    ) {}

    // ───────────────────────── Empresas (cross-tenant) ─────────────────────────

    /**
     * Lista todas as empresas da plataforma com a assinatura/plano corrente.
     *
     * @return Collection<int, array<string,mixed>>
     */
    public function empresas(?string $busca = null): Collection
    {
        $divergentes = $this->assinaturasDivergentes()->pluck('empresa_id')->flip();

        return Empresa::query()
            ->with(['grupo:id,descricao'])
            ->when($busca, fn ($q, $b) => $q->where(fn ($w) => $w
                ->where('razao_social', 'ilike', '%'.$b.'%')
                ->orWhere('nome_fantasia', 'ilike', '%'.$b.'%')
                ->orWhere('cnpj', 'ilike', '%'.$b.'%')))
            ->orderBy('razao_social')
            ->get()
            ->map(function (Empresa $e) use ($divergentes) {
                $assinatura = $this->assinaturaCorrente($e->id);
                // A tela oferece só o que a máquina de estados aceita (P2-A-05):
                // a tabela de transições mora no enum, não duplicada no TS.
                // Sem assinatura, o contrato novo nasce em teste ou ativo.
                $destinos = $assinatura
                    ? [$assinatura->situacao(), ...$assinatura->situacao()->destinos()]
                    : [SituacaoAssinatura::TRIAL, SituacaoAssinatura::ATIVA];

                return [
                    'id' => $e->id,
                    'razao_social' => $e->razao_social,
                    'nome_fantasia' => $e->nome_fantasia,
                    'cnpj' => $e->cnpj,
                    'grupo' => $e->grupo?->descricao,
                    'ativo' => (bool) $e->ativo,
                    'plano' => $assinatura?->plano?->slug,
                    'status_assinatura' => $assinatura?->status,
                    'destinos_assinatura' => array_map(fn (SituacaoAssinatura $s) => $s->value, $destinos),
                    'assinatura_divergente' => $divergentes->has($e->id),
                ];
            });
    }

    /**
     * Assinatura sem tenant de empresa que TEM tenant aprovado: é o que a
     * migração `assinatura_do_tenant` (B1) deixou para decisão humana, porque
     * as empresas do mesmo tenant tinham contratos diferentes. Segue valendo
     * por empresa até alguém definir o plano da rede, que substitui as antigas.
     *
     * Uma só regra para o painel e para `saas:licenca:status`.
     *
     * @param  list<int>|null  $empresas  null = todas as empresas com tenant aprovado
     * @return Collection<int, Assinatura>
     */
    public function assinaturasDivergentes(?array $empresas = null): Collection
    {
        return Assinatura::withoutTenant()
            ->whereNull('tenant_account_id')
            ->whereIn('empresa_id', $empresas ?? TenantCompany::query()
                ->where('status', TenantCompany::STATUS_APPROVED)->select('empresa_id'))
            ->where('status', '!=', Assinatura::STATUS_CANCELADA)
            ->orderBy('empresa_id')
            ->get(['id', 'empresa_id', 'plano_id', 'status']);
    }

    /** Suspende (desativa) uma empresa — bloqueia login/uso de todos os seus usuários. */
    public function suspenderEmpresa(int $empresaId, ?string $motivo = null): Empresa
    {
        $empresa = Empresa::query()->findOrFail($empresaId);
        $antes = ['ativo' => (bool) $empresa->ativo];
        $empresa->forceFill(['ativo' => false])->save();

        $this->auditoria->registrar('empresa.suspensa', $empresaId, 'empresas', $empresaId, $antes, ['ativo' => false], $motivo);

        return $empresa->refresh();
    }

    /** Reativa uma empresa suspensa. */
    public function reativarEmpresa(int $empresaId, ?string $motivo = null): Empresa
    {
        $empresa = Empresa::query()->findOrFail($empresaId);
        $antes = ['ativo' => (bool) $empresa->ativo];
        $empresa->forceFill(['ativo' => true])->save();

        $this->auditoria->registrar('empresa.reativada', $empresaId, 'empresas', $empresaId, $antes, ['ativo' => true], $motivo);

        return $empresa->refresh();
    }

    // ───────────────────────── Assinaturas (cross-tenant) ─────────────────────────

    /**
     * Define o plano/assinatura pela tela da empresa (cria ou atualiza a corrente).
     *
     * PIE P2-A-06: a assinatura é do TENANT da empresa. A tela continua sendo a
     * lista de empresas, mas o contrato gravado vale para a rede inteira — a
     * filial que abrir amanhã já nasce com o plano. Empresa sem vínculo
     * aprovado (fora da fronteira SaaS) segue com assinatura própria.
     *
     * @param  array<string,mixed>  $dados  status/inicio/fim/trial_ate
     */
    public function definirAssinatura(int $empresaId, int $planoId, array $dados = []): Assinatura
    {
        $tenantId = TenantCompany::query()
            ->where('empresa_id', $empresaId)
            ->where('status', TenantCompany::STATUS_APPROVED)
            ->value('tenant_account_id');

        return $this->gravarAssinatura($empresaId, $tenantId !== null ? (int) $tenantId : null, $planoId, $dados);
    }

    /**
     * Define a assinatura de um tenant. `$empresaReferenciaId` é a empresa por
     * onde o contrato foi feito (fica na trilha e em `assinaturas.empresa_id`).
     *
     * @param  array<string,mixed>  $dados  status/inicio/fim/trial_ate
     */
    public function definirAssinaturaDoTenant(int $tenantAccountId, int $empresaReferenciaId, int $planoId, array $dados = []): Assinatura
    {
        return $this->gravarAssinatura($empresaReferenciaId, $tenantAccountId, $planoId, $dados);
    }

    /** @param  array<string,mixed>  $dados */
    private function gravarAssinatura(int $empresaId, ?int $tenantId, int $planoId, array $dados): Assinatura
    {
        return DB::transaction(function () use ($empresaId, $tenantId, $planoId, $dados) {
            $empresa = Empresa::query()->findOrFail($empresaId);
            $plano = Plano::query()->findOrFail($planoId);

            $assinatura = $this->assinaturaCorrente($empresaId);
            // Status pedido para uma assinatura que já existe passa pela máquina
            // de estados (P2-A-05); aqui só se grava plano e datas.
            $status = isset($dados['status']) ? $this->situacaoPedida((string) $dados['status']) : null;

            // F2-04: plano de transição não se atribui pelo painel.
            //
            // Ele é concedido uma vez, por `saas:legacy-full`, a quem já operava
            // antes de a licença passar a decidir. Deixar o painel atribuí-lo
            // seria a porta pela qual "transição" vira "plano gratuito com tudo
            // incluso": um clique resolve a reclamação de hoje e ninguém migra.
            //
            // Quem já ESTÁ nele pode permanecer — a restrição é sobre entrar.
            if ($plano->transitorio && $assinatura?->plano_id !== $plano->id) {
                throw ValidationException::withMessages([
                    'plano_id' => 'Plano de transição não pode ser atribuído: escolha um plano vendável.',
                ]);
            }
            $antes = $assinatura ? ['plano_id' => $assinatura->plano_id, 'status' => $assinatura->status] : null;

            $payload = [
                'tenant_account_id' => $tenantId,
                'plano_id' => $plano->id,
                'inicio' => $dados['inicio'] ?? now()->toDateString(),
                'fim' => $dados['fim'] ?? null,
                'trial_ate' => $dados['trial_ate'] ?? null,
            ];

            if ($assinatura) {
                $assinatura->forceFill($payload)->save();
            } else {
                // Contrato novo só nasce em teste ou ativo: os demais estados
                // são consequência de algo que aconteceu com um contrato.
                $inicial = $status ?? SituacaoAssinatura::ATIVA;
                if (! in_array($inicial, [SituacaoAssinatura::TRIAL, SituacaoAssinatura::ATIVA], true)) {
                    throw ValidationException::withMessages([
                        'status' => 'Assinatura nova começa em trial ou ativa.',
                    ]);
                }
                // Cria sem depender do tenant ativo (SuperAdmin não tem tenant).
                $assinatura = Assinatura::withoutTenant()->create($payload + [
                    'empresa_id' => $empresa->id,
                    'status' => $inicial->value,
                ]);
                $status = null;
            }

            $this->encerrarConcorrentes($assinatura, $empresaId);

            AssinaturaEvento::withoutTenant()->create([
                'empresa_id' => $assinatura->empresa_id,
                'assinatura_id' => $assinatura->id,
                'tipo' => $antes ? 'plano.alterado' : 'criada',
                'detalhes' => ['antes' => $antes, 'depois' => $payload],
            ]);

            $this->auditoria->registrar('assinatura.definida', $empresaId, 'assinaturas', $assinatura->id, $antes, $payload);
            $this->licenca->invalidar();

            if ($status !== null) {
                $assinatura = $this->ciclo->transicionar($assinatura, $status, 'superadmin');
            }

            return $assinatura->refresh();
        });
    }

    /**
     * O contrato gravado substitui os outros que valiam para a mesma empresa.
     *
     * Sem isto, a assinatura antiga de uma filial (da época por empresa, ou a
     * que a migração deixou para decisão humana) continuaria valendo para ela
     * se tivesse id maior — e cancelar a do tenant faria a antiga voltar a
     * valer. Substituir é cancelar, nunca apagar: a trilha sobrevive.
     */
    private function encerrarConcorrentes(Assinatura $vencedora, int $empresaId): void
    {
        $empresas = $vencedora->tenant_account_id !== null
            ? TenantCompany::query()->where('tenant_account_id', $vencedora->tenant_account_id)
                ->where('status', TenantCompany::STATUS_APPROVED)->pluck('empresa_id')->all()
            : [$empresaId];

        $concorrentes = Assinatura::withoutTenant()
            ->whereKeyNot($vencedora->id)
            ->where('status', '!=', Assinatura::STATUS_CANCELADA)
            ->where(fn ($q) => $q
                ->when($vencedora->tenant_account_id !== null, fn ($t) => $t->where('tenant_account_id', $vencedora->tenant_account_id))
                ->orWhere(fn ($l) => $l->whereNull('tenant_account_id')->whereIn('empresa_id', $empresas)))
            ->get();

        foreach ($concorrentes as $antiga) {
            $antiga->forceFill(['status' => Assinatura::STATUS_CANCELADA])->save();
            AssinaturaEvento::withoutTenant()->create([
                'empresa_id' => $antiga->empresa_id,
                'assinatura_id' => $antiga->id,
                'tipo' => 'substituida',
                'detalhes' => ['por' => $vencedora->id],
            ]);
        }
    }

    /** Status vindo da tela: o antigo "inadimplente" agora é atraso com carência. */
    private function situacaoPedida(string $status): SituacaoAssinatura
    {
        return $status === 'inadimplente'
            ? SituacaoAssinatura::EM_ATRASO
            : SituacaoAssinatura::from($status);
    }

    /** Altera a situação da assinatura corrente da empresa pela máquina de estados. */
    public function alterarStatusAssinatura(int $empresaId, string $status): ?Assinatura
    {
        $assinatura = $this->assinaturaCorrente($empresaId);
        if (! $assinatura) {
            return null;
        }

        return $this->ciclo->transicionar($assinatura, $this->situacaoPedida($status), 'superadmin');
    }

    // ───────────────────────── Overrides de recurso (cross-tenant) ─────────────────────────

    /**
     * Liga/desliga um recurso por empresa (cortesia/piloto/bloqueio).
     *
     * F2-03: `motivo` é obrigatório e `expiraEm` opcional. Override sem prazo
     * vira permanente por esquecimento — é assim que um piloto de 30 dias custa
     * dois anos. Sem prazo continua possível, mas passa a ser uma escolha
     * declarada, e o motivo diz a quem revisar por que ela foi feita.
     */
    public function definirOverride(
        int $empresaId,
        string $recursoChave,
        bool $habilitado,
        string $motivo,
        ?\DateTimeInterface $expiraEm = null,
    ): RecursoOverride {
        abort_unless(RecursoCatalogo::existe($recursoChave), 422, 'Recurso desconhecido.');
        abort_if(trim($motivo) === '', 422, 'Motivo é obrigatório para sobrepor o plano.');

        $override = RecursoOverride::withoutTenant()->updateOrCreate(
            ['empresa_id' => $empresaId, 'recurso_chave' => $recursoChave],
            ['habilitado' => $habilitado, 'motivo' => $motivo, 'expira_em' => $expiraEm],
        );

        $this->auditoria->registrar('recurso.override', $empresaId, 'recurso_overrides', $override->id, null, [
            'recurso' => $recursoChave,
            'habilitado' => $habilitado,
            'motivo' => $motivo,
            'expira_em' => $expiraEm?->format(DATE_ATOM),
        ]);
        $this->licenca->invalidar($empresaId);

        return $override;
    }

    /**
     * Define o teto numérico de um limite por empresa (F2-03).
     *
     * `$valor` nulo = ilimitado para aquela empresa. Mesmo rito do override de
     * recurso: motivo obrigatório e prazo opcional.
     */
    public function definirLimiteOverride(
        int $empresaId,
        string $limiteChave,
        ?int $valor,
        string $motivo,
        ?\DateTimeInterface $expiraEm = null,
    ): LimiteOverride {
        abort_unless(RecursoCatalogo::limiteExiste($limiteChave), 422, 'Limite desconhecido.');
        abort_if(trim($motivo) === '', 422, 'Motivo é obrigatório para sobrepor o limite do plano.');

        $override = LimiteOverride::withoutTenant()->updateOrCreate(
            ['empresa_id' => $empresaId, 'limite_chave' => $limiteChave],
            ['valor' => $valor, 'motivo' => $motivo, 'expira_em' => $expiraEm],
        );

        $this->auditoria->registrar('limite.override', $empresaId, 'limite_overrides', $override->id, null, [
            'limite' => $limiteChave,
            'valor' => $valor,
            'motivo' => $motivo,
            'expira_em' => $expiraEm?->format(DATE_ATOM),
        ]);
        $this->licenca->invalidar($empresaId);

        return $override;
    }

    /** Remove um override de limite (volta a valer o teto do plano). */
    public function removerLimiteOverride(int $empresaId, string $limiteChave): void
    {
        LimiteOverride::withoutTenant()
            ->where('empresa_id', $empresaId)->where('limite_chave', $limiteChave)->delete();

        $this->auditoria->registrar('limite.override.removido', $empresaId, 'limite_overrides', null, ['limite' => $limiteChave], null);
        $this->licenca->invalidar($empresaId);
    }

    /** Remove um override (volta a valer o plano). */
    public function removerOverride(int $empresaId, string $recursoChave): void
    {
        RecursoOverride::withoutTenant()
            ->where('empresa_id', $empresaId)->where('recurso_chave', $recursoChave)->delete();

        $this->auditoria->registrar('recurso.override.removido', $empresaId, 'recurso_overrides', null, ['recurso' => $recursoChave], null);
        $this->licenca->invalidar($empresaId);
    }

    // ───────────────────────── Planos (global) ─────────────────────────

    /**
     * Cria/atualiza um plano e seus recursos.
     *
     * @param  array<string,mixed>  $dados
     * @param  list<string>  $recursos
     */
    /**
     * @param  array<string, int|null>|null  $limites  chave => teto; `null` = ilimitado.
     *                                                 Passar `null` no lugar do array mantém os limites atuais.
     */
    public function salvarPlano(array $dados, array $recursos, ?int $id = null, ?array $limites = null): Plano
    {
        return DB::transaction(function () use ($dados, $recursos, $id, $limites) {
            if ($id !== null) {
                $atual = Plano::query()->findOrFail($id);

                // F2-04: o plano de transição é identificado pelo slug, e é por
                // ele que `saas:legacy-full` e o relatório de status o acham.
                // Renomear o slug pelo painel deixaria os dois cegos, sem erro
                // visível — as empresas continuariam assinantes de um plano que
                // o sistema não reconhece mais como transitório.
                if ($atual->transitorio && ($dados['slug'] ?? $atual->slug) !== $atual->slug) {
                    throw ValidationException::withMessages([
                        'slug' => 'O slug de um plano de transição não pode ser alterado.',
                    ]);
                }
            }

            $plano = $id
                ? tap(Plano::query()->findOrFail($id))->update($dados)
                : Plano::query()->create($dados);

            $validos = array_values(array_filter($recursos, fn ($c) => RecursoCatalogo::existe($c)));
            $plano->recursos()->whereNotIn('recurso_chave', $validos ?: ['__none__'])->delete();
            foreach ($validos as $chave) {
                $plano->recursos()->updateOrCreate(['recurso_chave' => $chave], []);
            }

            // Limites são do DONO do produto, não do código: a grade comercial
            // se edita aqui, e nenhum teto fica hardcoded em seeder.
            $limitesValidos = [];
            if ($limites !== null) {
                $limitesValidos = array_filter(
                    $limites,
                    fn ($chave) => RecursoCatalogo::limiteExiste($chave),
                    ARRAY_FILTER_USE_KEY,
                );

                PlanoLimite::query()
                    ->where('plano_id', $plano->id)
                    ->whereNotIn('limite_chave', array_keys($limitesValidos) ?: ['__none__'])
                    ->delete();

                foreach ($limitesValidos as $chave => $valor) {
                    PlanoLimite::query()->updateOrCreate(
                        ['plano_id' => $plano->id, 'limite_chave' => $chave],
                        ['valor' => $valor === null ? null : max(0, (int) $valor)],
                    );
                }
            }

            $this->auditoria->registrar($id ? 'plano.editado' : 'plano.criado', null, 'planos', $plano->id, null, [
                'slug' => $plano->slug, 'recursos' => $validos, 'limites' => $limitesValidos,
            ]);

            // Editar a grade no painel tem de valer na hora, não depois do TTL.
            $this->licenca->invalidar();

            return $plano->refresh()->load('recursos');
        });
    }

    // ───────────────────────── Dashboard (read-only) ─────────────────────────

    /**
     * Visão agregada da plataforma.
     *
     * PIE P2-A-05: "ativa" é o que `vigente()` diz, não o status gravado —
     * contar por status punha o trial vencido entre os clientes ativos até
     * alguém mudá-lo à mão. Conta-se CONTRATANTE (tenant; sem tenant, a
     * empresa): as assinaturas por empresa da transição repetem o mesmo
     * contrato em cada filial.
     *
     * @return array<string,mixed>
     */
    public function dashboard(): array
    {
        $correntes = Assinatura::withoutTenant()
            ->where('status', '!=', Assinatura::STATUS_CANCELADA)
            ->orderByDesc('id')
            ->get()
            ->unique(fn (Assinatura $a) => $a->tenant_account_id !== null ? 't'.$a->tenant_account_id : 'e'.$a->empresa_id);

        $vigentes = $correntes->filter(fn (Assinatura $a) => $a->vigente());

        return [
            'empresas_total' => Empresa::query()->count(),
            'empresas_ativas' => Empresa::query()->where('ativo', true)->count(),
            'assinaturas_ativas' => $vigentes->count(),
            'assinaturas_inadimplentes' => $correntes->whereIn('status', [Assinatura::STATUS_EM_ATRASO, Assinatura::STATUS_SUSPENSA])->count(),
            'assinaturas_em_atraso' => $correntes->where('status', Assinatura::STATUS_EM_ATRASO)->count(),
            'assinaturas_suspensas' => $correntes->where('status', Assinatura::STATUS_SUSPENSA)->count(),
            'trials_vencidos' => $correntes->filter(fn (Assinatura $a) => $a->status === Assinatura::STATUS_TRIAL && ! $a->vigente())->count(),
            'planos' => Plano::query()->where('ativo', true)->count(),
            'por_plano' => $vigentes->countBy('plano_id'),
        ];
    }

    /** Assinatura corrente (não cancelada) que vale para a empresa — a do tenant dela. */
    private function assinaturaCorrente(int $empresaId): ?Assinatura
    {
        return Assinatura::withoutTenant()
            ->with('plano')
            ->daEmpresa($empresaId)
            ->where('status', '!=', Assinatura::STATUS_CANCELADA)
            ->orderByDesc('id')
            ->first();
    }
}
