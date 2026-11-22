<?php

namespace Tests\Feature;

use App\Domain\Cliente\ClienteService;
use App\Domain\Cliente\ExclusaoDeContaService;
use App\Domain\Pedido\EfeitoPedido;
use App\Models\AuditLog;
use App\Models\Cliente\Cliente;
use App\Models\Empresa;
use App\Models\Pedido\PedidoSituacao;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * PIE P2-B-05 (dono, 21/11) — "Excluir conta" no app: o que some e o que fica,
 * linha a linha. Antes desta correção o DELETE só desativava: nome, CPF, e-mail,
 * nascimento, telefones, endereços e o `users` continuavam no banco.
 *
 * A requisição é a do app (`UserService.DeleteAccount`): DELETE sem corpo, com o
 * token Sanctum do cliente.
 */
class ExclusaoDeContaLgpdTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::factory()->create();
        config(['lgpd.retencao_fiscal_anos' => 5]);
    }

    /** @return array{0: Cliente, 1: User, 2: string, 3: int} cliente, usuário do app, token, pedido */
    private function titular(string $sufixo): array
    {
        $user = User::factory()->semPapel()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'name' => "Titular {$sufixo}", 'email' => "cliente{$sufixo}+uid@app.local",
        ]);
        $cliente = Cliente::factory()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'user_id' => $user->id,
            'nome' => "Titular {$sufixo}", 'cpf' => '52998224725', 'email' => "titular{$sufixo}@exemplo.com",
            'datanascimento' => '1990-05-06', 'endereco' => 'Rua das Flores', 'numero' => '10',
            'cep' => '85010000', 'latitude' => -25.39, 'longitude' => -51.46, 'ativo' => true,
        ]);
        DB::table('clientetelefones')->insert(['cliente_id' => $cliente->id, 'empresa_id' => $this->empresa->id, 'telefone' => '42999990000', 'whatsapp' => true]);
        DB::table('cliente_enderecos')->insert(['cliente_id' => $cliente->id, 'empresa_id' => $this->empresa->id, 'endereco' => 'Rua de Entrega', 'favorito' => true]);
        DB::table('cliente_identidades')->insert(['cliente_id' => $cliente->id, 'empresa_id' => $this->empresa->id, 'tipo' => 'telefone', 'valor' => '42999990000', 'verificado' => true]);
        DB::table('app_devices')->insert(['user_id' => $user->id, 'empresa_id' => $this->empresa->id, 'device_id' => "aparelho-{$sufixo}", 'push_token' => 'fcm-'.$sufixo, 'ativo' => true]);

        $situacao = PedidoSituacao::query()->where('grupo_id', $this->empresa->grupo_id)->first()
            ?? PedidoSituacao::factory()->efeito(EfeitoPedido::CONCLUIDO)->create(['grupo_id' => $this->empresa->grupo_id]);
        $pedido = DB::table('pedidos')->insertGetId([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'cliente_id' => $cliente->id,
            'pedidosituacao_id' => $situacao->id, 'entrega_telefone' => '42999990000', 'valor_venda' => 120,
        ]);

        $token = $user->createToken('app-cliente-teste', ['role:cliente'])->plainTextToken;

        return [$cliente, $user, $token, $pedido];
    }

    private function nota(Cliente $cliente, string $situacao, string $emitidaEm): void
    {
        DB::table('notas_fiscais')->insert([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id, 'cliente_id' => $cliente->id,
            'modelo' => '65', 'tipo' => 'S', 'serie' => 1, 'numero' => random_int(1, 999999),
            'situacao' => $situacao, 'emitida_em' => $emitidaEm,
        ]);
    }

    public function test_sem_documento_fiscal_some_toda_pii_e_o_usuario(): void
    {
        [$cliente, $user, $token, $pedido] = $this->titular('a');
        [$outro] = $this->titular('b'); // não pode ser tocado
        // Rascunho não é documento fiscal: não segura nome nem CPF.
        $this->nota($cliente, 'RASCUNHO', '2026-11-01 10:00:00');

        $this->withToken($token)->deleteJson('/api/app/v1/perfil')->assertOk()->assertJsonPath('data.excluido', true);

        $linha = (array) DB::table('clientes')->where('id', $cliente->id)->first();
        // SUMIU
        $this->assertSame('Titular excluído', $linha['nome']);
        foreach (['cpf', 'cnpj', 'email', 'datanascimento', 'rg', 'endereco', 'numero', 'cep', 'latitude', 'longitude', 'user_id', 'lgpd_reter_fiscal_ate'] as $campo) {
            $this->assertNull($linha[$campo], "clientes.{$campo} deveria ter sido apagado");
        }
        $this->assertSame(0, DB::table('clientetelefones')->where('cliente_id', $cliente->id)->count());
        $this->assertSame(0, DB::table('cliente_enderecos')->where('cliente_id', $cliente->id)->count());
        $this->assertSame(0, DB::table('cliente_identidades')->where('cliente_id', $cliente->id)->count());
        $this->assertSame(0, DB::table('app_devices')->where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertNull(DB::table('users')->find($user->id));
        $this->assertNull(DB::table('pedidos')->where('id', $pedido)->value('entrega_telefone'));
        // ...inclusive as cópias na trilha de auditoria (o `criado` do cliente
        // tinha nome, CPF, e-mail e nascimento).
        foreach (AuditLog::query()->whereIn('entidade', ['clientes', 'users'])->whereIn('entidade_id', [$cliente->id, $user->id])->get() as $log) {
            if ($log->entidade === 'users' && $log->entidade_id !== $user->id) {
                continue;
            }
            if ($log->entidade === 'clientes' && $log->entidade_id !== $cliente->id) {
                continue;
            }
            $texto = json_encode([$log->antes, $log->depois]);
            foreach (['Titular a', '52998224725', 'titulara@exemplo.com', '1990-05-06', 'cliente' . 'a+uid@app.local'] as $pii) {
                $this->assertStringNotContainsString($pii, $texto, "a trilha #{$log->id} ({$log->entidade}/{$log->acao}) ainda guarda {$pii}");
            }
        }

        // FICOU: a linha (pedidos apontam para ela), o pedido e a trilha do ato.
        $this->assertFalse((bool) $linha['ativo']);
        $this->assertNotNull($linha['lgpd_excluido_em']);
        $this->assertSame(1, DB::table('pedidos')->where('cliente_id', $cliente->id)->count());
        $ato = AuditLog::query()->where('entidade', 'clientes')->where('entidade_id', $cliente->id)->where('acao', 'encerrou_conta')->sole();
        $this->assertSame(1, $ato->depois['exclusao']['telefones']);
        $this->assertNull($ato->depois['exclusao']['retencao_fiscal_ate']);
        $this->assertStringNotContainsString('52998224725', json_encode($ato->depois));

        // O OUTRO titular segue intacto.
        $this->assertSame('Titular b', DB::table('clientes')->where('id', $outro->id)->value('nome'));
        $this->assertSame(1, DB::table('clientetelefones')->where('cliente_id', $outro->id)->count());
        $this->assertNotNull(DB::table('users')->find($outro->user_id));
    }

    public function test_com_documento_fiscal_guarda_so_nome_e_cpf_pelo_prazo_configurado(): void
    {
        [$cliente, $user, $token] = $this->titular('f');
        $this->nota($cliente, 'AUTORIZADA', '2026-03-10 09:00:00');
        $this->nota($cliente, 'CANCELADA', '2025-07-01 09:00:00');
        config(['lgpd.retencao_fiscal_anos' => 5]);

        $this->withToken($token)->deleteJson('/api/app/v1/perfil')->assertOk();

        $linha = (array) DB::table('clientes')->where('id', $cliente->id)->first();
        $this->assertSame('Titular f', $linha['nome']);
        $this->assertSame('52998224725', $linha['cpf']);
        // Última nota em 2026 → exercício seguinte (2027) + 5 anos.
        $this->assertSame('2032-01-01', substr((string) $linha['lgpd_reter_fiscal_ate'], 0, 10));
        foreach (['email', 'datanascimento', 'endereco', 'latitude', 'user_id'] as $campo) {
            $this->assertNull($linha[$campo], "clientes.{$campo} não é fiscal e deveria ter sido apagado");
        }
        $this->assertSame(0, DB::table('clientetelefones')->where('cliente_id', $cliente->id)->count());
        $this->assertNull(DB::table('users')->find($user->id));

        // O prazo é configuração: com outro valor, outra data.
        [$c2, , $t2] = $this->titular('g');
        $this->nota($c2, 'AUTORIZADA', '2026-03-10 09:00:00');
        config(['lgpd.retencao_fiscal_anos' => 10]);
        $this->app['auth']->forgetGuards(); // o guard guardaria o usuário da requisição anterior
        $this->withToken($t2)->deleteJson('/api/app/v1/perfil')->assertOk();
        $this->assertSame('2037-01-01', substr((string) DB::table('clientes')->where('id', $c2->id)->value('lgpd_reter_fiscal_ate'), 0, 10));

        // Vencido o prazo, o comando diário apaga o que restava.
        $apagados = app(ExclusaoDeContaService::class)->expirarRetencao($this->empresa->id, \Carbon\CarbonImmutable::parse('2032-01-02'));
        $this->assertSame(1, $apagados);
        $linha = (array) DB::table('clientes')->where('id', $cliente->id)->first();
        $this->assertSame('Titular excluído', $linha['nome']);
        $this->assertNull($linha['cpf']);
        $this->assertNull($linha['lgpd_reter_fiscal_ate']);
        $this->assertSame('52998224725', DB::table('clientes')->where('id', $c2->id)->value('cpf'), 'o prazo do outro ainda não venceu');
    }

    public function test_e_idempotente_e_o_painel_nao_reativa(): void
    {
        [$cliente, $user] = $this->titular('i');
        $servico = app(ExclusaoDeContaService::class);

        $servico->excluirPeloTitular($cliente, $user);
        $depois = (array) DB::table('clientes')->where('id', $cliente->id)->first();
        $this->assertSame(['ja_excluido' => true], $servico->excluirPeloTitular(Cliente::query()->findOrFail($cliente->id), $user));
        $this->assertEquals($depois, (array) DB::table('clientes')->where('id', $cliente->id)->first());
        $this->assertSame(1, AuditLog::query()->where('entidade_id', $cliente->id)->where('acao', 'encerrou_conta')->count());

        $this->expectException(ValidationException::class);
        app(ClienteService::class)->reativar(Cliente::query()->findOrFail($cliente->id));
    }

    public function test_usuario_de_equipe_nunca_e_apagado_por_aqui(): void
    {
        [$cliente, $user, $token] = $this->titular('s');
        // O mesmo usuário também é da equipe (papel no RBAC).
        $papel = Role::create(['grupo_id' => $this->empresa->grupo_id, 'nome' => 'Atendente']);
        $user->roles()->attach($papel->id, ['empresa_id' => $this->empresa->id]);

        $this->withToken($token)->deleteJson('/api/app/v1/perfil')->assertForbidden();

        $this->assertNotNull(DB::table('users')->find($user->id));
        $this->assertSame('Titular s', DB::table('clientes')->where('id', $cliente->id)->value('nome'));
        $this->assertSame(1, DB::table('clientetelefones')->where('cliente_id', $cliente->id)->count());
    }
}
