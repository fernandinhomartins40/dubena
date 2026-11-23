<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Migracao\Migracao;
use App\Models\Saas\Assinatura;
use App\Models\Saas\FaturaPlataforma;
use App\Models\Saas\Plano;
use App\Models\Saas\PlatformAdmin;
use App\Services\Migracao\MigracaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PIE rodada 4, onda 4 (D1) — operação da plataforma pelo painel: convite novo
 * do dono, operadores, cancelar fatura e 2ª via, destinos da assinatura,
 * assinaturas divergentes da B1 e erros da migração sem mensagem crua.
 * Os mesmos caminhos sob RLS real: `OperacaoDaPlataformaSobRlsTest`.
 */
class OperacaoDaPlataformaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-01 10:00:00');
        config()->set('superadmin.assinatura.carencia_dias', 10);
        config()->set('saas_transformation.freeze.migration_writes', false);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function dono(): string
    {
        return PlatformAdmin::factory()->create()->createToken('t')->plainTextToken;
    }

    private function esquecerGuards(): void
    {
        $this->app['auth']->forgetGuards();
    }

    // ───────────────────────── Convite do dono ─────────────────────────

    public function test_convite_novo_do_dono_substitui_o_anterior_e_nao_vai_para_a_trilha(): void
    {
        Plano::create(['slug' => 'essencial', 'nome' => 'Essencial', 'preco_mensal' => 100, 'ativo' => true]);
        $token = $this->dono();
        $criada = $this->withToken($token)->postJson('/api/superadmin/revendas', [
            'razao_social' => 'Revenda D1 Ltda', 'dono_nome' => 'Dona D1', 'dono_email' => 'dona@d1.test',
        ])->assertCreated()->json('data');

        $novo = $this->withToken($token)->postJson("/api/superadmin/revendas/{$criada['empresa_id']}/convite")
            ->assertCreated()->assertJsonPath('data.dono.email', 'dona@d1.test')->json('data.convite.token');
        $this->assertNotSame($criada['convite']['token'], $novo);

        $trilha = DB::table('platform_audit_logs')->where('acao', 'revenda.convite_reemitido')->first();
        $this->assertNotNull($trilha);
        $this->assertSame((int) $criada['empresa_id'], (int) $trilha->empresa_id);
        $this->assertStringNotContainsString($novo, (string) $trilha->depois);

        $this->esquecerGuards();
        $senha = ['email' => 'dona@d1.test', 'password' => 'Senha-Nova-2026', 'password_confirmation' => 'Senha-Nova-2026'];
        // O link antigo morreu; o novo define a senha.
        $this->postJson('/api/definir-senha', $senha + ['token' => $criada['convite']['token']])->assertStatus(422);
        $this->postJson('/api/definir-senha', $senha + ['token' => $novo])->assertOk();
    }

    public function test_convite_so_para_revenda_com_dono_e_so_pelo_dono_da_plataforma(): void
    {
        // Empresa da factory tem tenant, mas nenhum OWNER.
        $empresa = Empresa::factory()->create();
        $this->withToken($this->dono())->postJson("/api/superadmin/revendas/{$empresa->id}/convite")->assertNotFound();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());

        $this->esquecerGuards();
        $suporte = PlatformAdmin::factory()->suporte()->create()->createToken('t')->plainTextToken;
        $this->withToken($suporte)->postJson("/api/superadmin/revendas/{$empresa->id}/convite")->assertForbidden();
    }

    // ───────────────────────── Operadores ─────────────────────────

    public function test_dono_cria_suporte_que_entra_pelo_cadastro_do_2fa(): void
    {
        $token = $this->dono();
        $this->withToken($token)->postJson('/api/superadmin/operadores', [
            'nome' => 'Ana Suporte', 'email' => 'ana@plat.test', 'password' => 'curta',
        ])->assertStatus(422)->assertJsonValidationErrors('password');

        $this->withToken($token)->postJson('/api/superadmin/operadores', [
            'nome' => 'Ana Suporte', 'email' => 'ana@plat.test', 'password' => 'Senha-Forte-2026',
        ])->assertCreated()->assertJsonPath('data.papel', 'suporte')->assertJsonPath('data.twofa_habilitado', false);
        $this->assertDatabaseHas('platform_audit_logs', ['acao' => 'operador.criado']);

        $this->withToken($token)->getJson('/api/superadmin/operadores')->assertOk()->assertJsonCount(2, 'data');

        // O 2FA continua obrigatório: sem ele, só o token de cadastro.
        $this->esquecerGuards();
        $this->postJson('/api/superadmin/login', ['email' => 'ana@plat.test', 'password' => 'Senha-Forte-2026'])
            ->assertStatus(423)->assertJsonPath('two_factor_setup_required', true)->assertJsonMissingPath('token');
    }

    public function test_a_plataforma_nunca_fica_sem_dono_ativo(): void
    {
        $unico = PlatformAdmin::factory()->create();
        $token = $unico->createToken('t')->plainTextToken;

        $this->withToken($token)->putJson("/api/superadmin/operadores/{$unico->id}", ['papel' => 'suporte'])->assertStatus(422);
        $this->withToken($token)->putJson("/api/superadmin/operadores/{$unico->id}", ['ativo' => false])->assertStatus(422);
        $this->assertSame('dono', $unico->refresh()->papel);
        $this->assertTrue((bool) $unico->ativo);

        // Um dono INATIVO não conta como dono.
        $inativo = PlatformAdmin::factory()->create(['ativo' => false]);
        $this->withToken($token)->putJson("/api/superadmin/operadores/{$unico->id}", ['papel' => 'suporte'])->assertStatus(422);

        // Com outro dono ativo, rebaixar e desativar passam — e o desativado perde as sessões.
        $outro = PlatformAdmin::factory()->create();
        $outro->createToken('sessao-do-outro');
        $this->withToken($token)->putJson("/api/superadmin/operadores/{$outro->id}", ['ativo' => false])
            ->assertOk()->assertJsonPath('data.ativo', false);
        $this->assertSame(0, $outro->tokens()->count());
        $this->withToken($token)->putJson("/api/superadmin/operadores/{$inativo->id}", ['papel' => 'suporte'])->assertOk();
        $this->assertSame('suporte', $inativo->refresh()->papel);
    }

    public function test_suporte_nao_gere_operadores(): void
    {
        $suporte = PlatformAdmin::factory()->suporte()->create();
        $token = $suporte->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/superadmin/operadores')->assertForbidden();
        $this->withToken($token)->putJson("/api/superadmin/operadores/{$suporte->id}", ['papel' => 'dono'])->assertForbidden();
        $this->assertSame('suporte', $suporte->refresh()->papel);
    }

    // ───────────────────────── Fatura: cancelar e 2ª via ─────────────────────────

    private function fatura(string $situacao = FaturaPlataforma::ABERTA, string $vencimento = '2026-12-11'): FaturaPlataforma
    {
        $empresa = Empresa::factory()->create();
        Assinatura::withoutTenant()->where('empresa_id', $empresa->id)->delete();
        $plano = Plano::query()->create(['slug' => 'd1-'.$empresa->id, 'nome' => 'Plano D1', 'preco_mensal' => 150, 'ativo' => true]);
        $assinatura = Assinatura::withoutTenant()->create([
            'empresa_id' => $empresa->id, 'plano_id' => $plano->id, 'status' => 'ativa', 'inicio' => '2026-01-01',
        ]);

        return FaturaPlataforma::query()->create([
            'assinatura_id' => $assinatura->id, 'empresa_id' => $empresa->id, 'plano_id' => $plano->id,
            'competencia' => '2026-12', 'valor' => 150, 'vencimento' => $vencimento, 'situacao' => $situacao,
            'txid' => 'txidoriginal'.$empresa->id, 'psp' => 'fake', 'copia_e_cola' => 'COPIA-ORIGINAL',
        ]);
    }

    public function test_cancela_so_fatura_aberta_com_motivo_na_trilha(): void
    {
        $token = $this->dono();
        $aberta = $this->fatura();
        $paga = $this->fatura(FaturaPlataforma::PAGA);

        $this->withToken($token)->postJson("/api/superadmin/faturas/{$aberta->id}/cancelar")->assertStatus(422);
        $this->withToken($token)->postJson("/api/superadmin/faturas/{$aberta->id}/cancelar", ['motivo' => 'emitida em duplicidade'])
            ->assertOk()->assertJsonPath('data.situacao', 'cancelada');
        $this->assertSame('cancelada', $aberta->refresh()->situacao);
        $this->assertDatabaseHas('platform_audit_logs', ['acao' => 'fatura.cancelada', 'entidade_id' => $aberta->id, 'motivo' => 'emitida em duplicidade']);

        $this->withToken($token)->postJson("/api/superadmin/faturas/{$paga->id}/cancelar", ['motivo' => 'engano'])->assertStatus(422);
        $this->assertSame('paga', $paga->refresh()->situacao);

        // Cancelada não tem 2ª via.
        $this->withToken($token)->postJson("/api/superadmin/faturas/{$aberta->id}/segunda-via")->assertStatus(422);
    }

    public function test_segunda_via_reusa_a_cobranca_valida_e_emite_outra_depois_da_validade(): void
    {
        $admin = PlatformAdmin::factory()->create();
        // Token novo a cada passo do relógio: o de ontem já expirou no Sanctum.
        $sa = function () use ($admin) {
            $this->esquecerGuards();

            return $this->withToken($admin->createToken('t')->plainTextToken);
        };
        $f = $this->fatura(vencimento: '2026-12-11');

        // Dentro da validade (vencimento + 10 dias de carência): mesma cobrança.
        Carbon::setTestNow('2026-12-21 20:00:00');
        $sa()->postJson("/api/superadmin/faturas/{$f->id}/segunda-via")
            ->assertOk()->assertJsonPath('data.reusada', true)->assertJsonPath('data.copia_e_cola', 'COPIA-ORIGINAL');
        $this->assertSame('txidoriginal'.$f->empresa_id, $f->refresh()->txid);

        // Venceu: cobrança nova pelo driver, txid novo.
        Carbon::setTestNow('2026-12-22 08:00:00');
        $r = $sa()->postJson("/api/superadmin/faturas/{$f->id}/segunda-via")
            ->assertOk()->assertJsonPath('data.reusada', false);
        $f->refresh();
        $this->assertNotSame('txidoriginal'.$f->empresa_id, $f->txid);
        $this->assertNotSame('COPIA-ORIGINAL', $f->copia_e_cola);
        $this->assertSame($f->copia_e_cola, $r->json('data.copia_e_cola'));

        // A nova conta a validade de quando foi emitida: no dia seguinte, reusa.
        Carbon::setTestNow('2026-12-23 08:00:00');
        $sa()->postJson("/api/superadmin/faturas/{$f->id}/segunda-via")->assertJsonPath('data.reusada', true);
        $this->assertSame(3, DB::table('platform_audit_logs')->where('acao', 'fatura.segunda_via')->count());
    }

    public function test_segunda_via_nova_em_producao_sem_credencial_recusa(): void
    {
        $token = $this->dono();
        $f = $this->fatura(vencimento: '2026-11-01');
        // Emitida em novembro: a cobrança venceu em 11/11, a 2ª via precisa de uma nova.
        DB::table('plataforma_faturas')->where('id', $f->id)->update(['updated_at' => '2026-11-01 08:00:00']);
        $this->app['env'] = 'production';
        config()->set('superadmin.faturamento.pix', ['client_id' => null, 'client_secret' => null, 'chave' => null]);

        $this->withToken($token)->postJson("/api/superadmin/faturas/{$f->id}/segunda-via")->assertStatus(503);
        $this->assertSame('txidoriginal'.$f->empresa_id, $f->refresh()->txid);
        $this->assertSame('COPIA-ORIGINAL', $f->copia_e_cola);
    }

    // ───────────────────────── Empresas: destinos e divergência ─────────────────────────

    public function test_empresas_trazem_destinos_da_maquina_de_estados_e_a_divergencia(): void
    {
        $plano = Plano::query()->create(['slug' => 'd1-x', 'nome' => 'X', 'preco_mensal' => 10, 'ativo' => true]);
        $suspensa = Empresa::factory()->create();
        Assinatura::withoutTenant()->where('empresa_id', $suspensa->id)->delete();
        $tenant = DB::table('tenant_companies')->where('empresa_id', $suspensa->id)->value('tenant_account_id');
        Assinatura::withoutTenant()->create(['empresa_id' => $suspensa->id, 'tenant_account_id' => $tenant, 'plano_id' => $plano->id, 'status' => 'suspensa', 'inicio' => '2026-01-01']);

        // Assinatura por empresa (sem tenant) de empresa que tem tenant: a que a B1 deixou para decisão.
        $divergente = Empresa::factory()->create();
        Assinatura::withoutTenant()->where('empresa_id', $divergente->id)->delete();
        Assinatura::withoutTenant()->create(['empresa_id' => $divergente->id, 'tenant_account_id' => null, 'plano_id' => $plano->id, 'status' => 'ativa', 'inicio' => '2026-01-01']);

        $sem = Empresa::factory()->create();
        Assinatura::withoutTenant()->where('empresa_id', $sem->id)->delete();

        $linhas = collect($this->withToken($this->dono())->getJson('/api/superadmin/empresas')->assertOk()->json('data'))->keyBy('id');

        $this->assertSame(['suspensa', 'ativa', 'cancelada'], $linhas[$suspensa->id]['destinos_assinatura']);
        $this->assertSame(['trial', 'ativa'], $linhas[$sem->id]['destinos_assinatura']);
        $this->assertTrue($linhas[$divergente->id]['assinatura_divergente']);
        $this->assertFalse($linhas[$suspensa->id]['assinatura_divergente']);

        // O comando lê a mesma regra.
        $this->artisan('saas:licenca:status')->expectsOutputToContain("empresa #{$divergente->id}");
    }

    // ───────────────────────── Migração sem mensagem crua ─────────────────────────

    public function test_diagnosticar_e_simular_nao_devolvem_a_mensagem_do_driver(): void
    {
        $token = $this->dono();
        $id = $this->withToken($token)->postJson('/api/superadmin/migracoes', [
            'descricao' => 'x', 'origem_tipo' => 'erp_pg',
            'config' => ['host' => '127.0.0.1', 'port' => 5432, 'database' => 'd', 'username' => 'u', 'password' => 'p'],
        ])->json('data.id');

        $segredo = 'SQLSTATE[08006] host 10.0.0.9 recusou usuario leitor_interno';
        $this->mock(MigracaoService::class, function ($m) use ($segredo) {
            $m->shouldReceive('diagnosticar')->andThrow(new \RuntimeException($segredo));
            $m->shouldReceive('executar')->andThrow(new \RuntimeException($segredo));
            $m->shouldReceive('conectar')->andThrow(new \RuntimeException($segredo));
        });

        foreach (['diagnosticar', 'simular', 'conectar'] as $acao) {
            $r = $this->withToken($token)->postJson("/api/superadmin/migracoes/{$id}/{$acao}")->assertStatus(422);
            $this->assertStringNotContainsString('10.0.0.9', $r->getContent(), $acao);
            $r->assertJsonMissingPath('erro');
        }

        // Nem pelo `show`, que devolve o `erro` gravado.
        $this->assertStringNotContainsString('10.0.0.9', (string) Migracao::find($id)->erro);
        $this->assertStringNotContainsString('10.0.0.9', $this->withToken($token)->getJson("/api/superadmin/migracoes/{$id}")->getContent());
    }
}
