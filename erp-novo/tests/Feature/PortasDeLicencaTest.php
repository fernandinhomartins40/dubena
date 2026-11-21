<?php

namespace Tests\Feature;

use App\Domain\Mobile\MarketplaceService;
use App\Domain\Saas\LicencaService;
use App\Models\Cliente\Cliente;
use App\Models\Cliente\ClienteTelefone;
use App\Models\Empresa;
use App\Models\Rh\Colaborador;
use App\Models\Saas\Assinatura;
use App\Models\Saas\Plano;
use App\Models\User;
use Database\Seeders\PlanosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PIE P2-A-03 — os recursos que não tinham porta nenhuma: os dois apps, o
 * marketplace e o tempo real. Com a licença ligada, cada um nega a quem não o
 * contratou, e com ela desligada nada muda.
 */
class PortasDeLicencaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PlanosSeeder::class);
        $this->empresa = Empresa::factory()->create([
            'latitude' => -25.39, 'longitude' => -51.46, 'raio_entrega_km' => 10, 'app_marketplace_ativo' => true,
        ]);
    }

    /** Plano só com o que se pede, para medir a porta de UM recurso. */
    private function plano(array $recursos): void
    {
        Assinatura::withoutTenant()->where('empresa_id', $this->empresa->id)->delete();
        $plano = Plano::query()->create(['slug' => 'teste-'.uniqid(), 'nome' => 'Teste', 'preco_mensal' => 1, 'ativo' => true]);
        foreach ($recursos as $r) {
            $plano->recursos()->create(['recurso_chave' => $r]);
        }
        Assinatura::withoutTenant()->create([
            'empresa_id' => $this->empresa->id, 'plano_id' => $plano->id, 'status' => 'ativa', 'inicio' => now()->subDay(),
        ]);
        app(LicencaService::class)->invalidar();
    }

    private function entregador(): void
    {
        $user = User::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'email' => 'entregador@licenca.test', 'password' => Hash::make('segredo123'), 'ativo' => true,
        ]);
        Colaborador::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'user_id' => $user->id, 'ativo' => true,
        ]);
    }

    private function loginEntregador(): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/app/v1/login', ['email' => 'entregador@licenca.test', 'password' => 'segredo123']);
    }

    private function loginCliente(): \Illuminate\Testing\TestResponse
    {
        $cliente = Cliente::create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'nome' => 'Cliente App', 'ativo' => true, 'cliente' => true,
        ]);
        ClienteTelefone::create(['cliente_id' => $cliente->id, 'telefone' => '42999887766']);

        return $this->postJson('/api/app/v1/cliente/login', [
            'firebase_id_token' => 'fake:+5542999887766', 'empresa_id' => $this->empresa->id,
        ]);
    }

    public function test_login_do_app_do_entregador_exige_app_entregador(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $this->entregador();

        $this->plano(['nfce']);
        $this->loginEntregador()->assertStatus(402)->assertJsonPath('recurso', 'app_entregador');

        $this->plano(['app_entregador']);
        $this->loginEntregador()->assertOk();
    }

    public function test_uso_do_app_do_entregador_exige_app_entregador(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $this->entregador();
        $this->plano(['app_entregador']);
        $token = $this->loginEntregador()->assertOk()->json('token');

        $this->withToken($token)->getJson('/api/app/v1/entregador/jornada')->assertOk();

        // O plano perde o app: o token que já existia para de valer nas rotas.
        $this->plano(['nfce']);
        $this->withToken($token)->getJson('/api/app/v1/entregador/jornada')->assertStatus(402);
        // Sair continua possível.
        $this->withToken($token)->postJson('/api/app/v1/logout')->assertOk();
    }

    public function test_emissao_fiscal_pelo_app_exige_nfce_alem_do_app(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $this->entregador();
        $this->plano(['app_entregador']);
        $token = $this->loginEntregador()->assertOk()->json('token');

        $this->withToken($token)->postJson('/api/app/v1/entregador/fiscal/emitir', [])
            ->assertStatus(402)->assertJsonPath('recurso', 'nfce');
    }

    public function test_app_do_consumidor_exige_app_consumidor_no_login_e_no_uso(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);

        $this->plano(['nfce']);
        $this->loginCliente()->assertStatus(402)->assertJsonPath('recurso', 'app_consumidor');

        $this->plano(['app_consumidor']);
        $token = $this->loginCliente()->assertOk()->json('token');
        $this->withToken($token)->getJson('/api/app/v1/perfil')->assertOk();

        $this->plano(['nfce']);
        $this->withToken($token)->getJson('/api/app/v1/perfil')->assertStatus(402);
    }

    public function test_marketplace_so_lista_quem_contratou(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $marketplace = app(MarketplaceService::class);

        $this->plano(['app_consumidor']);
        $this->assertNotContains($this->empresa->id, $marketplace->empresasNoPonto(-25.39, -51.46)->pluck('id')->all());

        $this->plano(['marketplace']);
        $this->assertContains($this->empresa->id, $marketplace->empresasNoPonto(-25.39, -51.46)->pluck('id')->all());
    }

    public function test_enforcement_desligado_nao_fecha_porta_nenhuma(): void
    {
        config()->set('saas_transformation.enforcement.licenca', false);
        $this->entregador();
        $this->plano([]);

        $this->loginEntregador()->assertOk();
        $this->loginCliente()->assertOk();
        $this->assertContains($this->empresa->id,
            app(MarketplaceService::class)->empresasNoPonto(-25.39, -51.46)->pluck('id')->all());
    }

    public function test_canal_ao_vivo_da_empresa_exige_tempo_real(): void
    {
        config()->set('saas_transformation.enforcement.licenca', true);
        $user = User::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);

        $this->plano(['app_consumidor']);
        $this->assertFalse($this->canal('empresa.{empresaId}.pedidos', $user));
        $this->assertFalse($this->canal('empresa.{empresaId}.central', $user));

        $this->plano(['tempo_real']);
        $this->assertTrue($this->canal('empresa.{empresaId}.pedidos', $user));
        $this->assertTrue($this->canal('empresa.{empresaId}.central', $user));
    }

    /** Mesmo caminho do `TempoRealTest`: o callback registrado em routes/channels.php. */
    private function canal(string $padrao, User $user): bool
    {
        $broadcaster = app(\Illuminate\Contracts\Broadcasting\Broadcaster::class);
        $prop = (new \ReflectionClass($broadcaster))->getProperty('channels');
        $prop->setAccessible(true);

        return (bool) $prop->getValue($broadcaster)[$padrao]($user, $this->empresa->id);
    }
}
