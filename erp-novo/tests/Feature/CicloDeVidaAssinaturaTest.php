<?php

namespace Tests\Feature;

use App\Domain\Saas\LicencaService;
use App\Domain\Saas\SuperAdminService;
use App\Models\Empresa;
use App\Models\Saas\Assinatura;
use App\Models\Saas\AssinaturaEvento;
use App\Models\Saas\Plano;
use App\Models\User;
use Database\Seeders\PlanosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * PIE P2-A-05 (partes 1, 2 e 4) — ciclo de vida da assinatura.
 *
 * Antes: nada vencia o trial, o dashboard contava trial vencido como cliente
 * ativo e "inadimplente" cortava NFC-e e cobrança no mesmo instante — uma
 * pendência comercial virava parada fiscal da revenda.
 */
class CicloDeVidaAssinaturaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanosSeeder::class);
        $this->empresa = Empresa::factory()->create();
        $this->user = User::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);
        // A fixture assina por empresa (Legacy Full); o assunto aqui é o contrato do tenant.
        Assinatura::withoutTenant()->where('empresa_id', $this->empresa->id)->delete();
        config()->set('superadmin.assinatura.carencia_dias', 10);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $dados */
    private function contrato(string $plano, array $dados = []): Assinatura
    {
        return app(SuperAdminService::class)->definirAssinatura(
            $this->empresa->id, Plano::query()->where('slug', $plano)->firstOrFail()->id, $dados);
    }

    private function noDia(int $dias): void
    {
        Carbon::setTestNow(now()->startOfDay()->addDays($dias)->setTime(9, 0));
        app(LicencaService::class)->invalidar();
    }

    /** Aceite: trial com `trial_ate` ontem é movido pelo job e não conta como ativo. */
    public function test_trial_vencido_e_movido_pelo_job_e_nao_conta_como_ativo(): void
    {
        $trial = $this->contrato('essencial', ['status' => 'trial', 'trial_ate' => now()->subDay()->toDateString()]);

        // O dashboard já não conta, antes mesmo do job.
        $painel = app(SuperAdminService::class)->dashboard();
        $this->assertSame(0, $painel['assinaturas_ativas'], 'trial vencido não é cliente ativo');
        $this->assertSame(1, $painel['trials_vencidos']);

        $this->artisan('saas:assinatura:ciclo')
            ->expectsOutputToContain("#{$trial->id}: trial -> suspensa")
            ->assertSuccessful();

        $this->assertSame(Assinatura::STATUS_SUSPENSA, $trial->refresh()->status);
        // Trilha nas duas pontas: o evento da assinatura e a auditoria da plataforma.
        $this->assertTrue(AssinaturaEvento::withoutTenant()->where('assinatura_id', $trial->id)
            ->where('tipo', 'status.alterado')->exists());
        $this->assertTrue(DB::table('platform_audit_logs')->where('acao', 'assinatura.status')
            ->where('entidade_id', $trial->id)->exists());
        $this->assertSame(0, app(SuperAdminService::class)->dashboard()['assinaturas_ativas']);
    }

    /** Trial em dia não é tocado pelo job. */
    public function test_job_nao_toca_trial_em_dia(): void
    {
        $trial = $this->contrato('essencial', ['status' => 'trial', 'trial_ate' => now()->addDays(3)->toDateString()]);

        $this->artisan('saas:assinatura:ciclo')->assertSuccessful();

        $this->assertSame(Assinatura::STATUS_TRIAL, $trial->refresh()->status);
        $this->assertSame(1, app(SuperAdminService::class)->dashboard()['assinaturas_ativas']);
    }

    /**
     * Aceite: em atraso, dentro da carência, ainda emite NFC-e. Passada a
     * carência, o job suspende: núcleo só leitura, módulos fora — e a nota já
     * iniciada continua podendo ser cancelada/transmitida.
     */
    public function test_em_atraso_na_carencia_emite_nfce_e_depois_suspende_sem_travar_nota_iniciada(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $assinatura = $this->contrato('essencial');
        app(SuperAdminService::class)->alterarStatusAssinatura($this->empresa->id, 'inadimplente');
        $this->assertSame(Assinatura::STATUS_EM_ATRASO, $assinatura->refresh()->status, '"inadimplente" vira atraso com carência');

        $this->noDia(9);
        $this->artisan('saas:assinatura:ciclo')->assertSuccessful();
        $this->assertSame(Assinatura::STATUS_EM_ATRASO, $assinatura->refresh()->status, 'dentro da carência o job não suspende');
        $this->assertTrue(app(LicencaService::class)->recursoHabilitado('nfce', $this->empresa->id));
        $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/notas')->assertOk();
        $this->assertNotSame(402, $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/admin/pedidos/999999/emitir-nfce')->status(), 'NFC-e por pedido passa pela licença');
        $this->assertNotSame(402, $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/admin/clientes', [])->status(), 'núcleo grava normalmente');

        $this->noDia(11);
        $this->artisan('saas:assinatura:ciclo')->assertSuccessful();
        $this->assertSame(Assinatura::STATUS_SUSPENSA, $assinatura->refresh()->status);

        $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/notas')
            ->assertStatus(402)->assertJsonPath('motivo', 'assinatura_suspensa');
        $this->actingAs($this->user, 'sanctum')->postJson('/api/admin/pedidos/999999/emitir-nfce')->assertStatus(402);
        // Núcleo: lê, não grava.
        $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/clientes')->assertOk();
        $this->actingAs($this->user, 'sanctum')->postJson('/api/admin/clientes', [])
            ->assertStatus(402)->assertJsonPath('situacao', 'suspensa');
        // Nota já iniciada nunca é bloqueada por pendência comercial.
        $this->assertNotSame(402, $this->actingAs($this->user, 'sanctum')
            ->postJson('/api/admin/notas/999999/cancelar', ['justificativa' => str_repeat('x', 20)])->status());
        // Sair do sistema e ver o próprio plano também não.
        $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/assinatura')
            ->assertOk()->assertJsonPath('data.assinatura.status', 'suspensa');
    }

    public function test_regularizar_volta_a_ativa_e_zera_a_carencia(): void
    {
        $assinatura = $this->contrato('essencial');
        $servico = app(SuperAdminService::class);
        $servico->alterarStatusAssinatura($this->empresa->id, 'em_atraso');
        $this->assertNotNull($assinatura->refresh()->em_atraso_desde);

        $servico->alterarStatusAssinatura($this->empresa->id, 'ativa');

        $this->assertSame(Assinatura::STATUS_ATIVA, $assinatura->refresh()->status);
        $this->assertNull($assinatura->em_atraso_desde);
    }

    public function test_transicao_fora_da_maquina_e_recusada(): void
    {
        $this->contrato('essencial', ['status' => 'trial', 'trial_ate' => now()->addDays(5)->toDateString()]);

        $this->expectException(ValidationException::class);
        // trial → em atraso não existe: quem não pagou o trial não está "em atraso".
        app(SuperAdminService::class)->alterarStatusAssinatura($this->empresa->id, 'em_atraso');
    }

    /** Parte 4: o 402 diz o motivo e o que fazer. */
    public function test_402_explica_motivo_e_acao(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $this->contrato('essencial');

        $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/monitora/veiculos')
            ->assertStatus(402)
            ->assertJsonPath('motivo', 'recurso_fora_do_plano')
            ->assertJsonPath('recurso', 'monitora')
            ->assertJsonPath('situacao', 'ativa')
            ->assertJson(fn ($j) => $j->where('acao', fn ($a) => str_contains($a, 'Meu plano'))->etc());
    }

    /** Parte 4: "Meu plano" mostra plano, situação, vencimento e recursos. */
    public function test_meu_plano_mostra_situacao_e_vencimento(): void
    {
        $this->contrato('essencial');
        app(SuperAdminService::class)->alterarStatusAssinatura($this->empresa->id, 'em_atraso');

        $d = $this->actingAs($this->user, 'sanctum')->getJson('/api/admin/assinatura')->assertOk()->json('data');

        $this->assertSame('em_atraso', $d['assinatura']['status']);
        $this->assertSame('Pagamento em atraso', $d['assinatura']['situacao']);
        $this->assertSame(now()->addDays(10)->toDateString(), $d['assinatura']['vencimento'], 'vencimento = fim da carência');
        $this->assertSame('essencial', $d['assinatura']['plano']['slug']);
        $this->assertContains('nfce', $d['recursos']);
    }
}
