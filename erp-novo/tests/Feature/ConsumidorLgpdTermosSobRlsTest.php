<?php

namespace Tests\Feature;

use App\Domain\Tenant\ConexaoDeOwner;
use App\Domain\Tenant\IdentidadeDeAutomacao;
use App\Models\Saas\TenantAccount;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PIE P2-B-07 e P2-B-05 sob RLS de verdade, pela role do runtime (`erp_app`).
 *
 * O que só o Postgres prova:
 *  - a rota PÚBLICA dos termos lê a configuração da revenda (sem o envelope da
 *    empresa ela leria vazio e o app mostraria o texto padrão no lugar do dela);
 *  - o aceite gravado no login passa pelo WITH CHECK da policy (sem a chave de
 *    tenant, o insert seria recusado — e um `catch` qualquer o esconderia);
 *  - a exclusão LGPD apaga e anonimiza DE FATO sob a policy: um UPDATE/DELETE
 *    barrado pela RLS volta "0 linhas", sem erro, e o app diria "excluído".
 *
 * Cenário gravado pela conexão de owner (commita por conta própria, marcado por
 * uuid, como em `AppLoginSobRlsTest`); o que as requisições gravam fica na
 * transação do teste e é desfeito no fim. O efeito é conferido pelo runtime,
 * dentro da fronteira da revenda — é o que o painel dela enxergaria.
 */
class ConsumidorLgpdTermosSobRlsTest extends TestCase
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

    /** @return array{empresa: int, tenant: int, membership: int, cliente: int, user: int, telefone: string} */
    private function cenario(): array
    {
        $owner = DB::connection('pgsql_owner');
        $agora = now();
        $marca = 'c2-'.Str::uuid();

        $grupo = $owner->table('grupos')->insertGetId(['descricao' => "Grupo {$marca}", 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora]);
        $empresa = $owner->table('empresas')->insertGetId([
            'grupo_id' => $grupo, 'razao_social' => "Revenda {$marca}", 'nome_fantasia' => "Gás {$marca}", 'ativo' => true,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $tenant = $owner->table('tenant_accounts')->insertGetId(['legal_name' => "Tenant {$marca}", 'status' => 'ACTIVE', 'created_at' => $agora, 'updated_at' => $agora]);
        $owner->table('tenant_companies')->insert([
            'tenant_account_id' => $tenant, 'empresa_id' => $empresa, 'status' => 'APPROVED',
            'approved_at' => $agora, 'ownership_evidence_ref' => 'c2-rls', 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        ConexaoDeOwner::executar(fn () => app(IdentidadeDeAutomacao::class)->provisionar(TenantAccount::findOrFail($tenant)));
        $membership = (int) $owner->table('tenant_memberships')->where('tenant_account_id', $tenant)->value('id');

        // O titular já tem usuário do app (e-mail sintético, sem papel) — o
        // login não cria nada fora da transação do teste.
        $telefone = '429'.random_int(10000000, 99999999);
        $user = $owner->table('users')->insertGetId([
            'name' => "Titular {$marca}", 'email' => "cliente-{$marca}@app.local", 'password' => Hash::make(Str::random(20)),
            'empresa_id' => $empresa, 'grupo_id' => $grupo, 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $cliente = $owner->table('clientes')->insertGetId([
            'empresa_id' => $empresa, 'grupo_id' => $grupo, 'tenant_account_id' => $tenant, 'user_id' => $user,
            'nome' => "Titular {$marca}", 'cpf' => '52998224725', 'email' => "{$marca}@exemplo.com",
            'datanascimento' => '1990-05-06', 'endereco' => 'Rua das Flores', 'cliente' => true, 'ativo' => true,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $owner->table('clientetelefones')->insert([
            'cliente_id' => $cliente, 'empresa_id' => $empresa, 'tenant_account_id' => $tenant, 'telefone' => $telefone,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $owner->table('cliente_enderecos')->insert([
            'cliente_id' => $cliente, 'empresa_id' => $empresa, 'tenant_account_id' => $tenant, 'endereco' => 'Rua de Entrega',
            'favorito' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);

        return compact('empresa', 'tenant', 'membership', 'cliente', 'user', 'telefone');
    }

    /** Lê pelo runtime, dentro da fronteira da revenda (identidade de automação). */
    private function naRevenda(array $c, callable $leitura): mixed
    {
        DB::select('SELECT set_config(?, ?, true), set_config(?, ?, true)', [
            'app.tenant_account_id', (string) $c['tenant'],
            'app.tenant_membership_id', (string) $c['membership'],
        ]);

        return $leitura();
    }

    public function test_termos_da_revenda_sao_lidos_e_o_aceite_gravado_sob_rls(): void
    {
        $c = $this->cenario();

        // Sem texto próprio: o padrão da PLATAFORMA, com o nome desta revenda.
        $padrao = $this->getJson("/api/app/v1/termos?empresa_id={$c['empresa']}")->assertOk()->json('data');
        $this->assertTrue($padrao['revenda']['padrao']);
        $this->assertStringContainsString('Gás c2-', $padrao['revenda']['texto']);

        // Com texto próprio gravado na configuração da revenda: é ele que vai.
        $texto = 'Termos próprios da revenda '.Str::uuid();
        DB::connection('pgsql_owner')->table('empresa_configs')->updateOrInsert(
            ['empresa_id' => $c['empresa']],
            ['tenant_account_id' => $c['tenant'], 'dados' => json_encode(['termos_app' => ['texto' => $texto, 'versao' => 'v-c2']]), 'created_at' => now(), 'updated_at' => now()],
        );
        $termos = $this->getJson("/api/app/v1/termos?empresa_id={$c['empresa']}")->assertOk()->json('data');
        $this->assertFalse($termos['revenda']['padrao']);
        $this->assertSame($texto, $termos['revenda']['texto']);

        // Login com o payload do app (sms.tsx) + as versões aceitas.
        $this->postJson('/api/app/v1/cliente/login', [
            'firebase_id_token' => 'fake:+55'.$c['telefone'],
            'empresa_id' => $c['empresa'],
            'plataforma' => 'android',
            'termos' => ['plataforma' => $termos['plataforma']['versao'], 'revenda' => 'v-c2'],
        ])->assertOk()->assertJsonPath('user.id', $c['user']);

        $aceites = $this->naRevenda($c, fn () => DB::table('termos_aceites')
            ->where('cliente_id', $c['cliente'])->orderBy('tipo')->get(['tipo', 'versao', 'user_id', 'tenant_account_id']));
        $this->assertSame(['plataforma', 'revenda'], $aceites->pluck('tipo')->all());
        $this->assertSame('v-c2', $aceites[1]->versao);
        $this->assertSame($c['tenant'], (int) $aceites[1]->tenant_account_id);
        $this->assertSame($c['user'], (int) $aceites[1]->user_id);

        // Versão que não é a vigente: recusa, e nada novo é gravado.
        $this->postJson('/api/app/v1/cliente/login', [
            'firebase_id_token' => 'fake:+55'.$c['telefone'],
            'empresa_id' => $c['empresa'],
            'termos' => ['revenda' => 'versao-velha'],
        ])->assertStatus(422)->assertJsonValidationErrors('termos.revenda');
    }

    public function test_exclusao_de_conta_apaga_de_fato_sob_rls(): void
    {
        $c = $this->cenario();

        $token = $this->postJson('/api/app/v1/cliente/login', [
            'firebase_id_token' => 'fake:+55'.$c['telefone'],
            'empresa_id' => $c['empresa'],
            'device_id' => 'aparelho-c2',
            'push_token' => 'fcm-c2',
        ])->assertOk()->json('token');
        $this->assertSame(1, $this->naRevenda($c, fn () => DB::table('app_devices')->where('user_id', $c['user'])->count()));
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->deleteJson('/api/app/v1/perfil')->assertOk()->assertJsonPath('data.excluido', true);

        [$linha, $telefones, $enderecos, $aparelhos, $ato] = $this->naRevenda($c, fn () => [
            (array) DB::table('clientes')->where('id', $c['cliente'])->first(),
            DB::table('clientetelefones')->where('cliente_id', $c['cliente'])->count(),
            DB::table('cliente_enderecos')->where('cliente_id', $c['cliente'])->count(),
            DB::table('app_devices')->where('user_id', $c['user'])->count(),
            DB::table('audit_logs')->where('entidade', 'clientes')->where('entidade_id', $c['cliente'])->where('acao', 'encerrou_conta')->count(),
        ]);

        // A linha continua visível à revenda — e anonimizada (não "0 linhas").
        $this->assertNotSame([], $linha);
        $this->assertSame('Titular excluído', $linha['nome']);
        $this->assertNull($linha['cpf']);
        $this->assertNull($linha['email']);
        $this->assertNull($linha['datanascimento']);
        $this->assertNull($linha['endereco']);
        $this->assertNull($linha['user_id']);
        $this->assertNotNull($linha['lgpd_excluido_em']);
        $this->assertSame($c['tenant'], (int) $linha['tenant_account_id']);
        $this->assertSame(0, $telefones);
        $this->assertSame(0, $enderecos);
        $this->assertSame(0, $aparelhos);
        $this->assertSame(1, $ato);
        $this->assertNull(DB::table('users')->find($c['user']));
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $c['user'])->count());
    }
}
