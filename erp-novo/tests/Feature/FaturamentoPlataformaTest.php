<?php

namespace Tests\Feature;

use App\Domain\Saas\FaturamentoPlataforma;
use App\Domain\Saas\SituacaoAssinatura;
use App\Models\Empresa;
use App\Models\Saas\Assinatura;
use App\Models\Saas\AssinaturaEvento;
use App\Models\Saas\FaturaPlataforma;
use App\Models\Saas\Plano;
use App\Models\Saas\PlatformAdmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PIE P2-A-05 (parte 3) — fatura da plataforma à revenda.
 *
 * Dinheiro: idempotência do job, baixa única pelo retorno, plano sem preço não
 * fatura, produção sem credencial da plataforma não emite, e o ciclo da B1
 * (atraso → carência → suspensa → reativa) movido só pela máquina de estados.
 * Os mesmos caminhos sob RLS real: `FaturamentoPlataformaSobRlsTest`.
 */
class FaturamentoPlataformaTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'segredo-do-psp-da-plataforma';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 01:00:00');
        // A fixture da empresa cria assinatura própria (Legacy Full); aqui cada
        // teste monta o contrato que interessa.
        config()->set('superadmin.assinatura.carencia_dias', 10);
        config()->set('superadmin.faturamento.vencimento_dias', 10);
        config()->set('superadmin.faturamento.pix.webhook_secret', self::TOKEN);
        config()->set('superadmin.faturamento.pix.webhook_hmac_secret', null);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{Empresa, Assinatura} */
    private function revenda(float $preco, string $status = 'ativa'): array
    {
        $empresa = Empresa::factory()->create();
        Assinatura::withoutTenant()->where('empresa_id', $empresa->id)->delete();
        // A factory da empresa já cria o tenant e o vínculo aprovado.
        $tenant = (int) DB::table('tenant_companies')->where('empresa_id', $empresa->id)->where('status', 'APPROVED')->value('tenant_account_id');
        $this->assertGreaterThan(0, $tenant);
        $plano = Plano::query()->create(['slug' => 'c3-'.$empresa->id, 'nome' => 'Plano C3', 'preco_mensal' => $preco, 'ativo' => true]);
        $assinatura = Assinatura::withoutTenant()->create([
            'empresa_id' => $empresa->id, 'tenant_account_id' => $tenant, 'plano_id' => $plano->id,
            'status' => $status, 'inicio' => '2026-01-01',
        ]);

        return [$empresa, $assinatura];
    }

    private function retorno(FaturaPlataforma $f, ?float $valor = null, string $token = self::TOKEN): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('X-Webhook-Token', $token)->postJson('/api/superadmin/faturas/retorno', [
            'txid' => $f->txid, 'valor' => $valor ?? (float) $f->valor, 'e2eid' => 'E2E'.$f->id,
        ]);
    }

    public function test_emite_pelo_preco_do_plano_e_rerun_nao_duplica(): void
    {
        [, $a] = $this->revenda(199.90);

        $this->artisan('saas:fatura:emitir')->expectsOutputToContain('1 emitida(s)')->assertSuccessful();
        $this->artisan('saas:fatura:emitir')->expectsOutputToContain('0 emitida(s), 1 já existente(s)')->assertSuccessful();

        $faturas = FaturaPlataforma::query()->where('assinatura_id', $a->id)->get();
        $this->assertCount(1, $faturas);
        $this->assertSame('2026-12', $faturas[0]->competencia);
        $this->assertSame(199.90, (float) $faturas[0]->valor, 'o valor é o preço do plano');
        $this->assertSame('2026-12-11', $faturas[0]->vencimento->toDateString());
        $this->assertNotEmpty($faturas[0]->copia_e_cola, 'driver devolveu a cobrança');
        $this->assertSame('fake', $faturas[0]->psp);
    }

    /** A garantia é do banco, não do `exists()` que o job faz antes. */
    public function test_indice_unico_impede_segunda_fatura_da_mesma_competencia(): void
    {
        [, $a] = $this->revenda(100);
        app(FaturamentoPlataforma::class)->faturar('2026-12');
        $f = FaturaPlataforma::query()->firstOrFail();

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        FaturaPlataforma::query()->create(array_merge($f->only(['assinatura_id', 'plano_id', 'competencia', 'valor', 'vencimento', 'psp']), ['txid' => 'outro']));
    }

    public function test_plano_sem_preco_nao_fatura_e_fica_registrado(): void
    {
        [, $a] = $this->revenda(0);

        $this->artisan('saas:fatura:emitir')->expectsOutputToContain("#{$a->id}: plano sem preço")->assertSuccessful();

        $this->assertSame(0, FaturaPlataforma::query()->count());
        $this->assertDatabaseHas('platform_audit_logs', ['acao' => 'fatura.sem_preco', 'entidade_id' => $a->id]);
    }

    public function test_trial_suspensa_e_cancelada_nao_sao_faturadas(): void
    {
        $this->revenda(100, 'trial');
        $this->revenda(100, 'suspensa');
        $this->revenda(100, 'cancelada');

        app(FaturamentoPlataforma::class)->faturar('2026-12');

        $this->assertSame(0, FaturaPlataforma::query()->count());
    }

    /** Fail-closed: em produção, sem a credencial da plataforma, não emite nada. */
    public function test_producao_sem_credencial_da_plataforma_recusa(): void
    {
        $this->revenda(100);
        $this->app['env'] = 'production';
        config()->set('superadmin.faturamento.pix', ['client_id' => null, 'client_secret' => null, 'chave' => null]);

        $this->artisan('saas:fatura:emitir')->expectsOutputToContain('PLATAFORMA não configurada')->assertFailed();

        $this->assertSame(0, FaturaPlataforma::query()->count());
    }

    /** Com credencial, produção ainda recusa o driver fake (F5-05). */
    public function test_producao_com_credencial_mas_driver_fake_recusa(): void
    {
        $this->revenda(100);
        $this->app['env'] = 'production';
        config()->set('services.pix.driver', 'fake');
        config()->set('superadmin.faturamento.pix', ['client_id' => 'id', 'client_secret' => 'segredo', 'chave' => 'chave@plataforma']);

        try {
            app(FaturamentoPlataforma::class)->faturar('2026-12');
            $this->fail('fake em produção deveria ser recusado');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('fake', $e->getMessage());
        }
        $this->assertSame(0, FaturaPlataforma::query()->count());
    }

    /** Driver real (o PSP que o dono escolher) sem credencial da plataforma: recusa em qualquer ambiente. */
    public function test_driver_real_sem_credencial_da_plataforma_recusa(): void
    {
        $this->revenda(100);
        $chamadas = new \stdClass;
        $chamadas->n = 0;
        $this->app->bind(\App\Domain\Cobranca\Contracts\PixDriver::class, fn () => new class($chamadas) implements \App\Domain\Cobranca\Contracts\PixDriver
        {
            public function __construct(private \stdClass $chamadas) {}

            public function nome(): string
            {
                return 'psp-de-teste';
            }

            public function criarCobranca(array $dados, array $credencial): array
            {
                $this->chamadas->n++;

                return ['copia_e_cola' => 'x', 'qrcode' => null];
            }
        });
        config()->set('superadmin.faturamento.pix', ['client_id' => 'id', 'client_secret' => null, 'chave' => 'chave']);

        $this->artisan('saas:fatura:emitir')->expectsOutputToContain('PLATAFORMA não configurada')->assertFailed();
        $this->assertSame(0, FaturaPlataforma::query()->count());
        $this->assertSame(0, $chamadas->n, 'o PSP nem foi chamado');

        // Com a credencial completa, o mesmo driver emite — e recebe a DA PLATAFORMA.
        config()->set('superadmin.faturamento.pix', ['client_id' => 'id', 'client_secret' => 'segredo', 'chave' => 'chave', 'psp' => 'psp-de-teste']);
        $this->artisan('saas:fatura:emitir')->assertSuccessful();
        $this->assertSame(1, FaturaPlataforma::query()->count());
        $this->assertSame(1, $chamadas->n);
    }

    public function test_retorno_sem_segredo_da_plataforma_recusa(): void
    {
        [, $a] = $this->revenda(100);
        app(FaturamentoPlataforma::class)->faturar('2026-12');
        $f = FaturaPlataforma::query()->firstOrFail();
        config()->set('superadmin.faturamento.pix.webhook_secret', null);

        $this->retorno($f)->assertStatus(401);
        $this->assertSame(FaturaPlataforma::ABERTA, $f->refresh()->situacao);

        config()->set('superadmin.faturamento.pix.webhook_secret', self::TOKEN);
        $this->retorno($f, token: 'errado')->assertStatus(401);
        $this->assertSame(FaturaPlataforma::ABERTA, $f->refresh()->situacao);
    }

    public function test_retorno_com_hmac_da_plataforma(): void
    {
        [, $a] = $this->revenda(100);
        app(FaturamentoPlataforma::class)->faturar('2026-12');
        $f = FaturaPlataforma::query()->firstOrFail();
        config()->set('superadmin.faturamento.pix.webhook_secret', null);
        config()->set('superadmin.faturamento.pix.webhook_hmac_secret', 'hmac-plataforma');

        $corpo = json_encode(['txid' => $f->txid, 'valor' => 100.0]);
        $this->call('POST', '/api/superadmin/faturas/retorno', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $corpo, 'outra-chave'),
        ], $corpo)->assertStatus(401);

        $this->call('POST', '/api/superadmin/faturas/retorno', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WEBHOOK_SIGNATURE' => 'sha256='.hash_hmac('sha256', $corpo, 'hmac-plataforma'),
        ], $corpo)->assertOk();
        $this->assertSame(FaturaPlataforma::PAGA, $f->refresh()->situacao);
    }

    public function test_retorno_com_valor_diferente_nao_baixa(): void
    {
        [, $a] = $this->revenda(100);
        app(FaturamentoPlataforma::class)->faturar('2026-12');
        $f = FaturaPlataforma::query()->firstOrFail();

        $this->retorno($f, 1.00)->assertStatus(422);
        $this->assertSame(FaturaPlataforma::ABERTA, $f->refresh()->situacao);
    }

    /**
     * O ciclo inteiro: vence sem pagar → em atraso (job) → carência esgota →
     * suspensa → paga → ativa. Toda mudança passa pela máquina de estados.
     */
    public function test_atraso_suspende_e_pagamento_reativa_pela_maquina_de_estados(): void
    {
        [, $a] = $this->revenda(150);
        app(FaturamentoPlataforma::class)->faturar('2026-12');
        $f = FaturaPlataforma::query()->firstOrFail();

        Carbon::setTestNow('2026-12-11 09:00:00'); // dia do vencimento: ainda não é atraso
        $this->artisan('saas:assinatura:ciclo')->assertSuccessful();
        $this->assertSame('ativa', $a->refresh()->status);

        Carbon::setTestNow('2026-12-12 00:10:00');
        $this->artisan('saas:assinatura:ciclo')->expectsOutputToContain("#{$a->id}: ativa -> em_atraso")->assertSuccessful();
        $this->assertSame('em_atraso', $a->refresh()->status);

        Carbon::setTestNow('2026-12-23 00:10:00'); // carência de 10 dias esgotada
        $this->artisan('saas:assinatura:ciclo')->expectsOutputToContain("#{$a->id}: em_atraso -> suspensa")->assertSuccessful();
        $this->assertSame('suspensa', $a->refresh()->status);

        // Retorno entregue duas vezes: uma baixa, uma transição.
        $this->retorno($f)->assertOk()->assertJsonPath('data.situacao', 'paga');
        $this->retorno($f)->assertOk()->assertJsonPath('data.situacao', 'paga');

        $this->assertSame('ativa', $a->refresh()->status);
        $this->assertNull($a->em_atraso_desde);
        $reativacoes = AssinaturaEvento::withoutTenant()->where('assinatura_id', $a->id)->get()
            ->filter(fn ($e) => ($e->detalhes['origem'] ?? null) === 'retorno:fatura');
        $this->assertCount(1, $reativacoes, 'a reativação passou pela máquina de estados uma vez só');
        $this->assertSame(1, DB::table('platform_audit_logs')->where('acao', 'fatura.paga')->count());
        $this->assertSame(150.0, (float) $f->refresh()->valor_pago);
    }

    /** Pagar uma fatura não reativa quem ainda deve outra já vencida. */
    public function test_pagamento_nao_reativa_com_outra_fatura_vencida_em_aberto(): void
    {
        [, $a] = $this->revenda(80);
        $svc = app(FaturamentoPlataforma::class);
        $svc->faturar('2026-11');
        $svc->faturar('2026-12');
        Carbon::setTestNow('2026-12-12 00:10:00');
        $this->artisan('saas:assinatura:ciclo')->assertSuccessful();
        $this->assertSame('em_atraso', $a->refresh()->status);

        $dezembro = FaturaPlataforma::query()->where('competencia', '2026-12')->firstOrFail();
        $this->retorno($dezembro)->assertOk();
        $this->assertSame('em_atraso', $a->refresh()->status, 'novembro segue vencida');

        $novembro = FaturaPlataforma::query()->where('competencia', '2026-11')->firstOrFail();
        $this->retorno($novembro)->assertOk();
        $this->assertSame('ativa', $a->refresh()->status);
    }

    /** "Minhas faturas": a revenda vê as do tenant dela, nunca as de outra. */
    public function test_minhas_faturas_so_do_proprio_tenant(): void
    {
        [$empresaA, $a] = $this->revenda(120);
        [$empresaB] = $this->revenda(300);
        app(FaturamentoPlataforma::class)->faturar('2026-12');

        $user = User::factory()->create(['empresa_id' => $empresaA->id, 'grupo_id' => $empresaA->grupo_id]);
        $data = $this->actingAs($user, 'sanctum')->getJson('/api/admin/assinatura/faturas')->assertOk()->json('data');

        $this->assertCount(1, $data);
        $this->assertSame(120.0, (float) $data[0]['valor']);
        $this->assertSame('aberta', $data[0]['situacao']);
        $this->assertNotEmpty($data[0]['copia_e_cola'], 'a revenda recebe o que pagar');
    }

    public function test_lista_do_superadmin_e_do_dono(): void
    {
        $this->revenda(120);
        app(FaturamentoPlataforma::class)->faturar('2026-12');

        $dono = PlatformAdmin::factory()->create()->createToken('t')->plainTextToken;
        $this->withToken($dono)->getJson('/api/superadmin/faturas?competencia=2026-12')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.plano', 'Plano C3');

        $this->app['auth']->forgetGuards();
        $suporte = PlatformAdmin::factory()->suporte()->create()->createToken('t')->plainTextToken;
        $this->withToken($suporte)->getJson('/api/superadmin/faturas')->assertForbidden();
    }
}
