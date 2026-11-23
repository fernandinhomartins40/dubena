<?php

namespace Tests\Feature;

use App\Models\Saas\PlatformAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PIE rodada 4, onda 4 (D1) — as rotas novas da plataforma e a troca de senha
 * sob RLS de verdade (runtime `erp_app`, envelope SaaS ligado).
 *
 * O que só o Postgres prova: a rota da plataforma lê ZERO pelo runtime (armadilha
 * do CLAUDE.md) — sem `plataforma.owner` o convite daria 404 numa revenda que
 * existe, e a fatura, que o runtime só tem SELECT, não seria cancelada. E a
 * troca de senha do dono passa pela fronteira tenant-empresa, com a trilha de
 * segurança gravada dentro do envelope.
 *
 * `DatabaseTransactions` só na conexão do runtime: a plataforma grava pela
 * conexão de owner e commita (como em `ProvisionamentoRevendaSobRlsTest`); por
 * isso cada execução usa uma marca única.
 */
class OperacaoDaPlataformaSobRlsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS é específico do PostgreSQL; pulado em '.DB::connection()->getDriverName().'.');
        }

        config(['saas_transformation.enforcement.tenant_envelope' => true]);
    }

    /** Troca de ator entre requests do mesmo processo (ver `ProvisionamentoRevendaSobRlsTest::como`). */
    private function como(?string $token): static
    {
        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];

        return $token !== null ? $this->withToken($token) : $this;
    }

    public function test_convite_operadores_fatura_e_troca_de_senha_sob_rls(): void
    {
        $owner = DB::connection('pgsql_owner');
        $marca = substr(str_replace('-', '', fake()->uuid()), 0, 12);
        $agora = now();
        $plano = $owner->table('planos')->insertGetId([
            'slug' => "d1-{$marca}", 'nome' => 'Plano D1', 'preco_mensal' => 120, 'ativo' => true,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $adminId = $owner->table('platform_admins')->insertGetId([
            'nome' => 'SA D1', 'email' => "sa.d1.{$marca}@teste.invalid", 'password' => Hash::make('x'),
            'papel' => 'dono', 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $sa = PlatformAdmin::query()->findOrFail($adminId)->createToken('d1')->plainTextToken;

        // ── Revenda e convite novo do dono.
        $email = "dono.d1.{$marca}@teste.invalid";
        $d = $this->como($sa)->postJson('/api/superadmin/revendas', [
            'razao_social' => "Revenda D1 {$marca}", 'dono_nome' => 'Dono', 'dono_email' => $email, 'plano_id' => $plano, 'trial_dias' => 0,
        ])->assertCreated()->json('data');
        $convite = $this->como($sa)->postJson("/api/superadmin/revendas/{$d['empresa_id']}/convite")
            ->assertCreated()->json('data.convite.token');

        $senha = ['email' => $email, 'password' => 'Senha-do-Dono-2026', 'password_confirmation' => 'Senha-do-Dono-2026'];
        $this->como(null)->postJson('/api/definir-senha', $senha + ['token' => $d['convite']['token']])->assertStatus(422);
        $this->como(null)->postJson('/api/definir-senha', $senha + ['token' => $convite])->assertOk();

        // ── O dono troca a própria senha pelo painel; a outra sessão cai.
        $outra = $this->como(null)->postJson('/api/login', ['email' => $email, 'password' => 'Senha-do-Dono-2026'])->assertOk()->json('token');
        $atual = $this->como(null)->postJson('/api/login', ['email' => $email, 'password' => 'Senha-do-Dono-2026'])->assertOk()->json('token');
        $this->como($atual)->putJson('/api/admin/seguranca/senha', [
            'senha_atual' => 'Senha-do-Dono-2026', 'password' => 'Senha-Trocada-2027', 'password_confirmation' => 'Senha-Trocada-2027',
        ])->assertOk();
        $this->como($outra)->getJson('/api/me')->assertUnauthorized();
        $this->como($atual)->getJson('/api/me')->assertOk();
        $this->como(null)->postJson('/api/login', ['email' => $email, 'password' => 'Senha-Trocada-2027'])->assertOk();

        // ── Lista de empresas (owner): a revenda nova com os destinos da máquina de estados.
        $linha = collect($this->como($sa)->getJson('/api/superadmin/empresas')->assertOk()->json('data'))
            ->firstWhere('id', $d['empresa_id']);
        $this->assertNotNull($linha, 'a plataforma enxerga a revenda pelo owner');
        $this->assertSame(['ativa', 'em_atraso', 'suspensa', 'cancelada'], $linha['destinos_assinatura']);
        $this->assertFalse($linha['assinatura_divergente']);

        // ── Operador novo de suporte e troca de papel.
        $op = $this->como($sa)->postJson('/api/superadmin/operadores', [
            'nome' => 'Suporte D1', 'email' => "sup.d1.{$marca}@teste.invalid", 'password' => 'Senha-Forte-2026',
        ])->assertCreated()->json('data');
        $this->como($sa)->putJson("/api/superadmin/operadores/{$op['id']}", ['ativo' => false])->assertOk();
        $this->assertFalse((bool) $owner->table('platform_admins')->where('id', $op['id'])->value('ativo'));

        // ── Fatura: o runtime só tem SELECT; cancelar e 2ª via passam pelo owner.
        $assinatura = (int) $owner->table('assinaturas')->where('tenant_account_id', $d['tenant_account_id'])->value('id');
        $base = ['assinatura_id' => $assinatura, 'tenant_account_id' => $d['tenant_account_id'], 'empresa_id' => $d['empresa_id'],
            'plano_id' => $plano, 'valor' => 120, 'vencimento' => now()->addDays(5)->toDateString(), 'situacao' => 'aberta',
            'psp' => 'fake', 'copia_e_cola' => 'COPIA-D1', 'created_at' => $agora, 'updated_at' => $agora];
        $f1 = $owner->table('plataforma_faturas')->insertGetId($base + ['competencia' => '2031-01', 'txid' => "d1a{$marca}"]);
        $f2 = $owner->table('plataforma_faturas')->insertGetId($base + ['competencia' => '2031-02', 'txid' => "d1b{$marca}"]);

        $this->como($sa)->postJson("/api/superadmin/faturas/{$f1}/cancelar", ['motivo' => 'teste D1'])->assertOk();
        $this->assertSame('cancelada', $owner->table('plataforma_faturas')->where('id', $f1)->value('situacao'));
        $this->como($sa)->postJson("/api/superadmin/faturas/{$f2}/segunda-via")
            ->assertOk()->assertJsonPath('data.reusada', true)->assertJsonPath('data.copia_e_cola', 'COPIA-D1');
    }
}
