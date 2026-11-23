<?php

namespace Tests\Feature;

use App\Domain\Saas\LicencaService;
use App\Domain\Saas\SuperAdminService;
use App\Models\Cliente\Cliente;
use App\Models\Empresa;
use App\Models\Rh\Colaborador;
use App\Models\Saas\Assinatura;
use App\Models\Saas\Plano;
use App\Models\Saas\RecursoOverride;
use App\Models\User;
use Database\Seeders\PlanosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Decisão do dono (22/11): assinatura CANCELADA deixa a revenda só leitura.
 *
 * Antes (B1) cancelada valia "sem contrato": perdia os módulos opcionais e
 * seguia operando o núcleo — criando pedido e cliente sem contrato nenhum.
 * Agora consulta e exporta, mas não cria nem altera, no painel nem pelos apps.
 * Exceções: nota fiscal já iniciada, sessão, troca de senha e "Meu plano".
 */
class AssinaturaCanceladaSomenteLeituraTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('saas_transformation.enforcement.licenca', true);
        $this->seed(PlanosSeeder::class);
        $this->empresa = Empresa::factory()->create();
        $this->user = User::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'email' => 'dono@cancelada.test', 'password' => Hash::make('Senha-Antiga-1'), 'ativo' => true,
        ]);
        // A fixture assina por empresa (Legacy Full); o assunto é o contrato do tenant.
        Assinatura::withoutTenant()->where('empresa_id', $this->empresa->id)->delete();
        app(SuperAdminService::class)->definirAssinatura(
            $this->empresa->id, Plano::query()->where('slug', 'essencial')->firstOrFail()->id, []);
    }

    private function cancelar(): void
    {
        app(SuperAdminService::class)->alterarStatusAssinatura($this->empresa->id, 'cancelada');
    }

    private function painel(): static
    {
        return $this->actingAs($this->user, 'sanctum');
    }

    public function test_cancelada_le_e_nao_grava_no_painel(): void
    {
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'nome' => 'Fulano', 'ativo' => true, 'cliente' => true,
        ]);
        $this->cancelar();

        $this->painel()->getJson('/api/admin/clientes')->assertOk();
        $this->painel()->getJson("/api/admin/clientes/{$cliente->id}")->assertOk();

        $this->painel()->postJson('/api/admin/clientes', ['nome' => 'Novo'])
            ->assertStatus(402)
            ->assertJsonPath('motivo', 'assinatura_cancelada')
            ->assertJsonPath('situacao', 'cancelada')
            // Cancelada não tem o que "regularizar": a mensagem diz o que dá para fazer.
            ->assertJsonPath('message', fn (string $m) => str_contains($m, 'somente leitura') && str_contains($m, 'exporte'));
        $this->painel()->putJson("/api/admin/clientes/{$cliente->id}", ['nome' => 'Outro'])->assertStatus(402);
        $this->painel()->deleteJson("/api/admin/clientes/{$cliente->id}")->assertStatus(402);
        $this->painel()->postJson('/api/admin/pedidos', [])->assertStatus(402);
        $this->assertSame('Fulano', $cliente->refresh()->nome);
    }

    /** Exportar é POST por desenho (campos no corpo), e é leitura: tem de passar. */
    public function test_cancelada_exporta_e_troca_de_empresa(): void
    {
        $this->cancelar();

        $this->assertNotSame(402, $this->painel()->postJson('/api/admin/clientes/exportacao', [
            'formato' => 'csv', 'campos' => ['nome'],
        ])->status(), 'exportar é leitura');
        $this->assertNotSame(402, $this->painel()->postJson("/api/admin/empresas/{$this->empresa->id}/ativar")->status(),
            'trocar a empresa consultada não grava dado de negócio');
    }

    /** A regra da B1 continua: nota iniciada nunca é bloqueada por pendência comercial. */
    public function test_cancelada_conclui_nota_iniciada_mas_nao_emite_nota_nova(): void
    {
        $this->cancelar();

        $this->assertNotSame(402, $this->painel()
            ->postJson('/api/admin/notas/999999/cancelar', ['justificativa' => str_repeat('x', 20)])->status());
        $this->assertNotSame(402, $this->painel()
            ->postJson('/api/admin/notas/999999/carta-correcao', ['correcao' => str_repeat('x', 20)])->status());
        $this->assertNotSame(402, $this->painel()->postJson('/api/admin/fiscal/nfe/999999/transmitir')->status());
        $this->painel()->postJson('/api/admin/notas/emitir', [])->assertStatus(402);
    }

    public function test_cancelada_mantem_sessao_senha_e_meu_plano(): void
    {
        $this->cancelar();
        $token = $this->user->createToken('spa')->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/assinatura')
            ->assertOk()
            ->assertJsonPath('data.assinatura.status', 'cancelada')
            ->assertJsonPath('data.assinatura.somente_leitura', true);
        $this->withToken($token)->getJson('/api/admin/assinatura/faturas')->assertOk();
        $this->withToken($token)->putJson('/api/admin/seguranca/senha', [
            'senha_atual' => 'Senha-Antiga-1', 'password' => 'Senha-Nova-2026', 'password_confirmation' => 'Senha-Nova-2026',
        ])->assertOk();
        $this->assertTrue(Hash::check('Senha-Nova-2026', $this->user->refresh()->password));
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/logout')->assertOk();
    }

    /**
     * Pelo app: sem cortesia o app já cai pelo recurso. Com cortesia do app
     * (override), o que segura a escrita é o só-leitura da cancelada.
     */
    public function test_cancelada_le_e_nao_grava_pelo_app(): void
    {
        $entregador = User::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'email' => 'entregador@cancelada.test', 'password' => Hash::make('segredo123'), 'ativo' => true,
        ]);
        Colaborador::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'user_id' => $entregador->id, 'ativo' => true,
        ]);
        RecursoOverride::withoutTenant()->create(['empresa_id' => $this->empresa->id, 'recurso_chave' => 'app_entregador', 'habilitado' => true]);
        app(LicencaService::class)->invalidar();
        $token = $this->postJson('/api/app/v1/login', ['email' => 'entregador@cancelada.test', 'password' => 'segredo123'])
            ->assertOk()->json('token');

        $this->cancelar();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/app/v1/entregador/jornada')->assertOk();
        $this->withToken($token)->postJson('/api/app/v1/entregador/jornada/iniciar', [])
            ->assertStatus(402)->assertJsonPath('motivo', 'assinatura_cancelada');
    }

    /** Controle: ativa, em atraso e "sem assinatura nenhuma" seguem gravando. */
    public function test_ativa_em_atraso_e_sem_assinatura_continuam_gravando(): void
    {
        $this->assertNotSame(402, $this->painel()->postJson('/api/admin/clientes', [])->status(), 'ativa');

        app(SuperAdminService::class)->alterarStatusAssinatura($this->empresa->id, 'em_atraso');
        $this->assertNotSame(402, $this->painel()->postJson('/api/admin/clientes', [])->status(), 'em atraso');

        Assinatura::withoutTenant()->delete();
        app(LicencaService::class)->invalidar();
        $this->assertNotSame(402, $this->painel()->postJson('/api/admin/clientes', [])->status(), 'sem assinatura');
    }
}
