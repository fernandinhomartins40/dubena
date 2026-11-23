<?php

namespace Tests\Feature;

use App\Models\Saas\PlatformAdmin;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * PIE P2-C-03 / P2-C-13 sob RLS de verdade (runtime `erp_app`, envelope SaaS).
 *
 * Revenda nova pelo superadmin → o entregador entra pelo app → conclui
 * informando a forma, o recebido e o troco → o "Fechar o dia" devolve o
 * dinheiro em mãos. O que só o Postgres prova: a condição de pagamento (tabela
 * de configuração por GRUPO, com chave SaaS) é legível pelo token do app, e a
 * comprovação com as colunas novas é aceita E relida pela policy — no sqlite
 * não há policy nenhuma.
 *
 * `DatabaseTransactions` só no runtime; o cenário de plataforma e o usuário do
 * entregador são gravados pelo owner (que commita), como em
 * `ProvisionamentoRevendaSobRlsTest`. O efeito é conferido pela API, dentro da
 * transação do teste.
 */
class PagamentoNaEntregaSobRlsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS é específico do PostgreSQL; pulado em '.DB::connection()->getDriverName().'.');
        }

        config(['saas_transformation.enforcement.tenant_envelope' => true]);
        Storage::fake('local');
    }

    /** Ver `ProvisionamentoRevendaSobRlsTest::como`: troca de ator no mesmo processo. */
    private function como(?string $token): static
    {
        $this->app['session.store']->flush();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->defaultHeaders = [];

        return $token !== null ? $this->withToken($token) : $this;
    }

    /**
     * Revenda nova + entregador + pedido de R$ 120 combinado à vista.
     *
     * @return array<string,mixed>
     */
    private function cenario(): array
    {
        $owner = DB::connection('pgsql_owner');
        $marca = substr(str_replace('-', '', fake()->uuid()), 0, 12);
        $agora = now();

        // ── Revenda nova (catálogo inicial: "À vista" na porta, "A prazo" não).
        $plano = $owner->table('planos')->insertGetId([
            'slug' => "c1-{$marca}", 'nome' => 'Plano C1', 'preco_mensal' => 1, 'ativo' => true,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $adminId = $owner->table('platform_admins')->insertGetId([
            'nome' => 'SA C1', 'email' => "sa.c1.{$marca}@teste.invalid", 'password' => Hash::make('x'),
            // Criar revenda é ato do dono da plataforma (default da coluna é suporte).
            'papel' => 'dono', 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $tokenSa = PlatformAdmin::query()->findOrFail($adminId)->createToken('c1')->plainTextToken;
        $emailDono = "dono.c1.{$marca}@teste.invalid";
        $r = $this->como($tokenSa)->postJson('/api/superadmin/revendas', [
            'razao_social' => "Revenda C1 {$marca}", 'dono_nome' => 'Dono', 'dono_email' => $emailDono,
            'plano_id' => $plano, 'trial_dias' => 14,
        ])->assertCreated()->json('data');
        $this->como(null)->postJson('/api/definir-senha', [
            'email' => $emailDono, 'token' => $r['convite']['token'],
            'password' => 'Senha-do-Dono-2026', 'password_confirmation' => 'Senha-do-Dono-2026',
        ])->assertOk();
        $tokenDono = $this->como(null)->postJson('/api/login', ['email' => $emailDono, 'password' => 'Senha-do-Dono-2026'])
            ->assertOk()->json('token');

        $grupo = (int) $r['grupo_id'];
        $empresa = (int) $r['empresa_id'];
        $tenant = (int) $r['tenant_account_id'];
        $id = fn (string $tabela, array $onde) => (int) $owner->table($tabela)->where($onde)->value('id');
        $aVista = $id('condicaopagamentos', ['grupo_id' => $grupo, 'descricao' => 'À vista']);
        $aPrazo = $id('condicaopagamentos', ['grupo_id' => $grupo, 'descricao' => 'A prazo 30 dias']);

        // ── Entregador com fronteira SaaS (como em AppLoginSobRlsTest).
        $emailEntregador = "entregador.c1.{$marca}@teste.invalid";
        $entregadorId = $owner->table('users')->insertGetId([
            'name' => 'Entregador C1', 'email' => $emailEntregador, 'password' => Hash::make('senha-de-teste'),
            'empresa_id' => $empresa, 'grupo_id' => $grupo, 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $owner->table('colaboradores')->insert([
            'empresa_id' => $empresa, 'grupo_id' => $grupo, 'tenant_account_id' => $tenant,
            'user_id' => $entregadorId, 'nome' => 'Entregador C1', 'vinculo' => 'funcionario',
            'entregador' => true, 'ativo' => true, 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $membership = $owner->table('tenant_memberships')->insertGetId([
            'tenant_account_id' => $tenant, 'user_id' => $entregadorId, 'status' => 'ACTIVE',
            'membership_role' => 'MEMBER', 'approved_at' => $agora, 'approval_evidence_ref' => 'c1-rls',
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $owner->table('tenant_company_grants')->insert([
            'tenant_membership_id' => $membership, 'empresa_id' => $empresa, 'tenant_account_id' => $tenant,
            'tenant_company_id' => $id('tenant_companies', ['empresa_id' => $empresa]),
            'can_read' => true, 'can_operate' => true, 'approved_at' => $agora,
            'grant_evidence_ref' => 'c1-rls', 'created_at' => $agora, 'updated_at' => $agora,
        ]);
        $tokenEntregador = $this->como(null)->postJson('/api/app/v1/login', [
            'email' => $emailEntregador, 'password' => 'senha-de-teste', 'device_id' => 'aparelho-'.$marca,
        ])->assertOk()->json('token');

        // ── Pedido da revenda, atribuído ao entregador, combinado à vista.
        $p13 = $id('produtos', ['grupo_id' => $grupo, 'descricao' => 'Gás GLP P13']);
        $deposito = $id('setores', ['empresa_id' => $empresa, 'descricao' => 'Depósito']);
        $this->como($tokenDono)->postJson('/api/admin/estoque/entrada', [
            'setor_id' => $deposito, 'produto_id' => $p13, 'quantidade' => 10, 'custo_unitario' => 80,
        ])->assertCreated();
        $cliente = $this->como($tokenDono)->postJson('/api/admin/clientes', [
            'nome' => 'Cliente da Porta',
            'telefones' => [['telefone' => '42999990001', 'telefonetipo_id' => $id('telefonetipos', ['grupo_id' => $grupo, 'descricao' => 'Celular'])]],
        ])->assertCreated()->json('data.id');
        $pedido = $this->como($tokenDono)->postJson('/api/admin/pedidos', [
            'cliente_id' => $cliente,
            'pedidosituacao_id' => $id('pedidosituacoes', ['grupo_id' => $grupo, 'descricao' => 'Em Aberto']),
            'pedidooperacao_id' => $id('pedidooperacoes', ['grupo_id' => $grupo, 'descricao' => 'Venda']),
            'condicaopagamento_id' => $aVista,
            'setor_id' => $deposito,
            'entregador_user_id' => $entregadorId,
            'itens' => [['produto_id' => $p13, 'quantidade' => 1, 'preco_unitario' => 120]],
        ])->assertCreated()->json('data.id');

        return compact('owner', 'marca', 'agora', 'grupo', 'empresa', 'tenant', 'aVista', 'aPrazo', 'tokenDono', 'tokenEntregador', 'pedido');
    }

    private function concluir(string $token, int $pedido, array $pagamento)
    {
        return $this->como($token)
            ->withHeaders(['Accept' => 'application/json', 'Idempotency-Key' => fake()->uuid()])
            ->post("/api/app/v1/entregador/pedidos/{$pedido}/concluir", $pagamento + [
                'recebido_por' => 'Cliente', 'latitude' => '-25.39', 'longitude' => '-51.46',
                'assinatura' => UploadedFile::fake()->image('assinatura.png'),
            ]);
    }

    public function test_entregador_conclui_com_a_forma_da_porta_e_fecha_o_dia(): void
    {
        ['aVista' => $aVista, 'aPrazo' => $aPrazo, 'tokenDono' => $tokenDono, 'tokenEntregador' => $tokenEntregador, 'pedido' => $pedido] = $this->cenario();

        // ── A lista da porta só traz o que a revenda aceita na entrega.
        $formas = collect($this->como($tokenEntregador)->getJson('/api/app/v1/entregador/condicoes-pagamento')
            ->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$aVista], $formas, 'a condição de grupo é legível pelo token do app, e só a da porta');

        $concluir = fn (array $pagamento) => $this->concluir($tokenEntregador, $pedido, $pagamento);

        $concluir(['condicaopagamento_id' => (string) $aPrazo, 'valor_recebido' => '0'])->assertStatus(422);
        $concluir(['condicaopagamento_id' => (string) $aVista, 'valor_recebido' => '150', 'troco' => '30'])->assertCreated();

        // ── A comprovação foi aceita e é relida pela policy no "Fechar o dia".
        $dia = $this->como($tokenEntregador)->getJson('/api/app/v1/entregador/fechamento')->assertOk()->json('data');
        $this->assertSame([], $dia['entregas_abertas']);
        $this->assertEquals(120, $dia['total_em_maos']);
        $this->assertSame($aVista, collect($dia['por_forma'])->sole()['condicao_id']);

        $this->assertTrue($this->como($tokenDono)->getJson("/api/admin/pedidos/{$pedido}")->assertOk()->json('data.estoque_movimentado'));
    }

    /**
     * E1 (decisão do dono 22/11) sob RLS: o resgate do vale baixa o título do
     * pedido na parte coberta — a parcela nova da divisão é aceita pela policy
     * (`financeiroparcelas` tem chave SaaS) e o malote, lido pelo painel,
     * cobra só o que ficou em mãos.
     */
    public function test_vale_baixa_o_titulo_na_parte_coberta_e_o_malote_cobra_o_resto(): void
    {
        $c = $this->cenario();
        $c['owner']->table('vale_gas')->insert([
            'empresa_id' => $c['empresa'], 'grupo_id' => $c['grupo'], 'tenant_account_id' => $c['tenant'],
            'codigo' => "VG-{$c['marca']}", 'valor' => 50, 'validade' => now()->addMonth()->toDateString(),
            'situacao' => 'PAGO', 'created_at' => $c['agora'], 'updated_at' => $c['agora'],
        ]);

        $this->concluir($c['tokenEntregador'], $c['pedido'], [
            'condicaopagamento_id' => (string) $c['aVista'], 'valor_recebido' => '70', 'troco' => '0', 'vale_gas_codigo' => "VG-{$c['marca']}",
        ])->assertCreated();

        $hoje = today()->toDateString();
        $linha = collect($this->como($c['tokenDono'])->getJson("/api/admin/malotes/conferencia?inicio={$hoje}&fim={$hoje}")
            ->assertOk()->json('data.pedidos'))->firstWhere('pedido_id', $c['pedido']);
        $this->assertEquals(70, $linha['valor_a_baixar'], 'malote cobra o devido em mãos, não o valor cheio');
        $this->assertEquals(120, $linha['valor']);
        $this->assertEquals(70, $this->como($c['tokenEntregador'])->getJson('/api/app/v1/entregador/fechamento')
            ->assertOk()->json('data.total_em_maos'));
    }
}
