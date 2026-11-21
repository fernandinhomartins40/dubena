<?php

namespace Tests\Feature;

use App\Domain\Saas\LicencaService;
use App\Domain\Saas\SuperAdminService;
use App\Models\Empresa;
use App\Models\Saas\Assinatura;
use App\Models\Saas\Plano;
use App\Models\Saas\TenantCompany;
use App\Models\User;
use Database\Seeders\PlanosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PIE P2-A-06 — a assinatura é do TENANT, não da empresa (decisão D2).
 *
 * Por empresa, a filial que a revenda abria nascia sem módulo nenhum: 402 em
 * `/notas` e `/boletos` na unidade nova, embora a rede pagasse o plano.
 */
class AssinaturaDoTenantTest extends TestCase
{
    use RefreshDatabase;

    private function plano(string $slug): Plano
    {
        $this->seed(PlanosSeeder::class);

        return Plano::query()->where('slug', $slug)->firstOrFail();
    }

    /** A fixture assina cada empresa por conta própria; aqui o assunto é o contrato da rede. */
    private function semAssinaturaPropria(Empresa ...$empresas): void
    {
        foreach ($empresas as $e) {
            Assinatura::withoutTenant()->where('empresa_id', $e->id)->delete();
        }
        app(LicencaService::class)->invalidar();
    }

    /** Teste de aceite da Frente A: filial criada num tenant Essencial herda `nfce`. */
    public function test_filial_criada_pela_revenda_herda_o_plano_do_tenant(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        config()->set('saas_transformation.freeze.company_creation', false);

        $matriz = Empresa::factory()->create();
        $user = User::factory()->create(['empresa_id' => $matriz->id, 'grupo_id' => $matriz->grupo_id]);
        $this->semAssinaturaPropria($matriz);

        $contrato = app(SuperAdminService::class)->definirAssinatura($matriz->id, $this->plano('essencial')->id);
        $tenant = TenantCompany::query()->where('empresa_id', $matriz->id)->value('tenant_account_id');
        $this->assertSame((int) $tenant, (int) $contrato->tenant_account_id, 'o contrato é gravado no tenant');

        $filialId = $this->actingAs($user, 'sanctum')
            ->postJson('/api/admin/empresas', ['razao_social' => 'Filial Nova'])
            ->assertCreated()->json('data.id');

        // Nada foi copiado para a filial: ela herda, não ganha assinatura própria.
        $this->assertSame(0, Assinatura::withoutTenant()->where('empresa_id', $filialId)->count());

        $licenca = app(LicencaService::class);
        $this->assertTrue($licenca->recursoHabilitado('nfce', $filialId), 'a filial herda nfce do Essencial');
        $this->assertTrue($licenca->recursoHabilitado('cobranca', $filialId));
        $this->assertFalse($licenca->recursoHabilitado('crm', $filialId), 'e só o que o Essencial inclui');
    }

    /** Empresa de OUTRO tenant não herda o contrato. */
    public function test_empresa_de_outro_tenant_nao_herda(): void
    {
        $a = Empresa::factory()->create();
        $b = Empresa::factory()->create(); // outro grupo => outro tenant na fixture
        $this->semAssinaturaPropria($a, $b);

        app(SuperAdminService::class)->definirAssinatura($a->id, $this->plano('completo')->id);

        $this->assertNotSame(
            TenantCompany::query()->where('empresa_id', $a->id)->value('tenant_account_id'),
            TenantCompany::query()->where('empresa_id', $b->id)->value('tenant_account_id'),
        );
        $this->assertSame([], app(LicencaService::class)->recursosEfetivos($b->id));
    }

    /**
     * Definir o plano da rede substitui (cancela, não apaga) as assinaturas por
     * empresa que ainda valiam para alguma unidade — senão a filial com uma
     * linha antiga de id maior seguiria no plano antigo.
     */
    public function test_plano_do_tenant_substitui_as_assinaturas_por_empresa(): void
    {
        $matriz = Empresa::factory()->create();
        $filial = Empresa::factory()->create(['grupo_id' => $matriz->grupo_id]);
        $this->assertSame(
            TenantCompany::query()->where('empresa_id', $matriz->id)->value('tenant_account_id'),
            TenantCompany::query()->where('empresa_id', $filial->id)->value('tenant_account_id'),
            'pré-condição: mesmo grupo, mesmo tenant',
        );
        // A fixture deixou uma assinatura de transição por empresa (sem tenant).
        $this->assertSame(1, Assinatura::withoutTenant()->where('empresa_id', $filial->id)->whereNull('tenant_account_id')->count());

        app(SuperAdminService::class)->definirAssinatura($matriz->id, $this->plano('essencial')->id);

        $this->assertSame(Assinatura::STATUS_CANCELADA,
            Assinatura::withoutTenant()->where('empresa_id', $filial->id)->value('status'));
        $licenca = app(LicencaService::class);
        $this->assertFalse($licenca->recursoHabilitado('monitora', $filial->id), 'o Legacy Full antigo da filial deixou de valer');
        $this->assertTrue($licenca->recursoHabilitado('nfce', $filial->id));
    }

    /**
     * A migração não escolhe plano por ninguém: tenant com contratos IGUAIS nas
     * empresas ganha o tenant; com contratos DIFERENTES, nada muda e a
     * pendência aparece no relatório.
     */
    public function test_migracao_preenche_tenant_e_deixa_divergencia_para_decisao_humana(): void
    {
        $essencial = $this->plano('essencial');
        $completo = Plano::query()->where('slug', 'completo')->firstOrFail();

        // Tenant 1: duas empresas com o MESMO contrato (a fixture: Legacy Full igual).
        $iguaisA = Empresa::factory()->create();
        $iguaisB = Empresa::factory()->create(['grupo_id' => $iguaisA->grupo_id]);
        Assinatura::withoutTenant()->whereIn('empresa_id', [$iguaisA->id, $iguaisB->id])
            ->update(['inicio' => '2026-01-01']);

        // Tenant 2: contratos diferentes.
        $divA = Empresa::factory()->create();
        $divB = Empresa::factory()->create(['grupo_id' => $divA->grupo_id]);
        $this->semAssinaturaPropria($divA, $divB);
        foreach ([[$divA, $essencial], [$divB, $completo]] as [$e, $p]) {
            Assinatura::withoutTenant()->create([
                'empresa_id' => $e->id, 'plano_id' => $p->id, 'status' => 'ativa', 'inicio' => '2026-01-01',
            ]);
        }

        $migracao = require database_path('migrations/2026_11_20_000200_assinatura_do_tenant.php');
        (fn () => $this->preencherTenant())->call($migracao);

        $tenantIguais = (int) TenantCompany::query()->where('empresa_id', $iguaisA->id)->value('tenant_account_id');
        $this->assertSame([$tenantIguais, $tenantIguais], Assinatura::withoutTenant()
            ->whereIn('empresa_id', [$iguaisA->id, $iguaisB->id])->pluck('tenant_account_id')->map(fn ($v) => (int) $v)->all());

        $this->assertSame(2, Assinatura::withoutTenant()
            ->whereIn('empresa_id', [$divA->id, $divB->id])->whereNull('tenant_account_id')->count(),
            'divergência: nenhuma das duas foi escolhida');

        // E cada empresa segue no contrato que tinha.
        $licenca = app(LicencaService::class);
        $licenca->invalidar();
        $this->assertFalse($licenca->recursoHabilitado('crm', $divA->id));
        $this->assertTrue($licenca->recursoHabilitado('crm', $divB->id));

        $this->artisan('saas:licenca:status')
            ->expectsOutputToContain('aguardando decisão do plano do tenant');
    }
}
