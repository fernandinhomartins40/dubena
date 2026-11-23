<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\Permission;
use App\Models\Rh\Colaborador;
use App\Models\Role;
use App\Models\User;
use Database\Factories\Support\FronteiraTenant;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PIE P2-E-11 / decisão 11 do dono: ASO, exames, recessos e comissões exigem
 * `colaborador.saude.*` / `colaborador.remuneracao.*`, que o Administrador
 * recebe e o Gerente não. Matriz com os papéis REAIS do RbacSeeder.
 */
class RhPermissoesSensiveisTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Colaborador $colab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::factory()->create();
        $this->seed(RbacSeeder::class);
        $this->colab = Colaborador::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);
    }

    private function com(string $papel): User
    {
        $user = User::factory()->semPapel()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);
        $role = Role::query()->where('grupo_id', $this->empresa->grupo_id)->where('nome', $papel)->firstOrFail();
        $user->roles()->attach($role->id, ['empresa_id' => $this->empresa->id]);
        FronteiraTenant::paraUsuario($user);

        return $user->fresh();
    }

    /** @return list<array{0:string,1:string,2:array<string,mixed>}> método, sufixo, corpo */
    private function rotas(): array
    {
        return [
            ['get', 'exames', []],
            ['post', 'exames', ['tipo' => 'periodico', 'realizado_em' => '2026-06-01', 'resultado' => 'apto']],
            ['get', 'recessos', []],
            ['post', 'recessos', ['inicio' => '2026-07-01', 'fim' => '2026-07-10']],
            ['get', 'comissoes', []],
            ['post', 'comissoes', ['tipo_comissao' => 1, 'percentual' => 5]],
        ];
    }

    public function test_administrador_le_e_lanca_saude_e_remuneracao(): void
    {
        $admin = $this->com('Administrador');
        foreach ($this->rotas() as [$metodo, $sufixo, $corpo]) {
            $r = $this->actingAs($admin, 'sanctum')->json($metodo, "/api/admin/colaboradores/{$this->colab->id}/{$sufixo}", $corpo);
            $this->assertContains($r->status(), [200, 201], "Administrador {$metodo} {$sufixo}: {$r->status()}");
        }
    }

    public function test_gerente_nao_alcanca_saude_nem_remuneracao(): void
    {
        $gerente = $this->com('Gerente');
        foreach ($this->rotas() as [$metodo, $sufixo, $corpo]) {
            $this->actingAs($gerente, 'sanctum')
                ->json($metodo, "/api/admin/colaboradores/{$this->colab->id}/{$sufixo}", $corpo)
                ->assertForbidden();
        }
        // Atualizar e excluir também (a rota com id do filho).
        $comissao = $this->colab->comissoes()->create(['tipo_comissao' => 1, 'percentual' => 5]);
        $this->actingAs($gerente, 'sanctum')->putJson("/api/admin/colaboradores/{$this->colab->id}/comissoes/{$comissao->id}", ['percentual' => 9])->assertForbidden();
        $this->actingAs($gerente, 'sanctum')->deleteJson("/api/admin/colaboradores/{$this->colab->id}/comissoes/{$comissao->id}")->assertForbidden();
        $recesso = $this->colab->recessos()->create(['inicio' => '2026-07-01', 'fim' => '2026-07-02']);
        $this->actingAs($gerente, 'sanctum')->putJson("/api/admin/colaboradores/{$this->colab->id}/recessos/{$recesso->id}", ['inicio' => '2026-07-01', 'fim' => '2026-07-03'])->assertForbidden();
        $this->actingAs($gerente, 'sanctum')->deleteJson("/api/admin/colaboradores/{$this->colab->id}/recessos/{$recesso->id}")->assertForbidden();

        // O resto do RH continua com ele: o recorte é só saúde e salário.
        $this->actingAs($gerente, 'sanctum')->getJson("/api/admin/colaboradores/{$this->colab->id}")->assertOk();
        $this->actingAs($gerente, 'sanctum')->getJson("/api/admin/colaboradores/{$this->colab->id}/turnos")->assertOk();
    }

    public function test_operador_e_entregador_tambem_nao(): void
    {
        foreach (['Operador', 'Entregador'] as $papel) {
            $this->actingAs($this->com($papel), 'sanctum')
                ->getJson("/api/admin/colaboradores/{$this->colab->id}/exames")
                ->assertForbidden();
        }
    }

    /**
     * D2 (rodada 4): o salário-base do cargo é remuneração. O Gerente mantém o
     * cadastro de cargos, mas não vê nem grava o valor.
     */
    public function test_salario_base_do_cargo_exige_remuneracao(): void
    {
        $admin = $this->com('Administrador');
        $gerente = $this->com('Gerente');

        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/cadastros/cargos', ['descricao' => 'Motorista', 'salario_base' => 2500])
            ->assertCreated()->assertJsonPath('data.salario_base', '2500.00')->json('data.id');

        $lista = $this->actingAs($gerente, 'sanctum')->getJson('/api/admin/cadastros/cargos')->assertOk()->json('data');
        $this->assertSame(['Motorista'], array_column($lista, 'descricao'));
        $this->assertArrayNotHasKey('salario_base', $lista[0]);
        $this->assertSame('2500.00', $this->actingAs($admin, 'sanctum')->getJson('/api/admin/cadastros/cargos')->json('data.0.salario_base'));

        $this->actingAs($gerente, 'sanctum')->putJson("/api/admin/cadastros/cargos/{$id}", ['descricao' => 'Motorista', 'salario_base' => 9999])->assertForbidden();
        $this->actingAs($gerente, 'sanctum')->postJson('/api/admin/cadastros/cargos', ['descricao' => 'Ajudante', 'salario_base' => 9999])->assertForbidden();
        $this->assertSame(2500.0, (float) DB::table('cargos')->where('id', $id)->value('salario_base'));

        // Sem o campo, o cadastro segue com ele (o recorte é só o valor).
        $this->actingAs($gerente, 'sanctum')->putJson("/api/admin/cadastros/cargos/{$id}", ['descricao' => 'Motorista II'])
            ->assertOk()->assertJsonMissingPath('data.salario_base');
    }

    /** A revenda concede pelo painel: com a chave, o Gerente passa. */
    public function test_gerente_com_a_concessao_passa(): void
    {
        $gerente = $this->com('Gerente');
        Role::query()->where('grupo_id', $this->empresa->grupo_id)->where('nome', 'Gerente')->firstOrFail()
            ->permissions()->attach(Permission::query()->where('chave', 'colaborador.saude.view')->value('id'));

        $this->actingAs($gerente->fresh(), 'sanctum')->getJson("/api/admin/colaboradores/{$this->colab->id}/exames")->assertOk();
        $this->actingAs($gerente->fresh(), 'sanctum')->getJson("/api/admin/colaboradores/{$this->colab->id}/comissoes")->assertForbidden();
    }

    /** A revenda criada pelo superadmin nasce com a regra nova (mesma fonte). */
    public function test_revenda_nova_nasce_com_a_regra(): void
    {
        $grupo = Grupo::factory()->create();
        app(RbacSeeder::class)->papeisPadraoDoGrupo($grupo->id);

        $chaves = fn (string $nome) => Role::query()->where('grupo_id', $grupo->id)->where('nome', $nome)->firstOrFail()
            ->permissions()->pluck('chave')->all();

        foreach (['colaborador.saude.view', 'colaborador.saude.edit', 'colaborador.remuneracao.view', 'colaborador.remuneracao.edit'] as $chave) {
            $this->assertContains($chave, $chaves('Administrador'));
            $this->assertNotContains($chave, $chaves('Gerente'));
        }
        $this->assertContains('colaborador.view', $chaves('Gerente'));
    }

    /**
     * Migração dos papéis existentes: quem tem view+edit recebe; o Gerente
     * padrão e quem só tem view não recebem.
     */
    public function test_migracao_preserva_quem_lancava_e_poupa_o_gerente(): void
    {
        $novas = ['colaborador.saude.view', 'colaborador.saude.edit', 'colaborador.remuneracao.view', 'colaborador.remuneracao.edit'];
        // Estado de antes: as chaves novas não existem.
        DB::table('permissions')->whereIn('chave', $novas)->delete();

        $grupo = $this->empresa->grupo_id;
        $id = fn (string $c) => Permission::query()->where('chave', $c)->value('id');
        $papel = function (string $nome, array $chaves) use ($grupo, $id) {
            $r = Role::query()->create(['grupo_id' => $grupo, 'nome' => $nome]);
            $r->permissions()->sync(array_map($id, $chaves));

            return $r;
        };
        $rh = $papel('RH da loja', ['colaborador.view', 'colaborador.edit']);
        $consulta = $papel('Consulta', ['colaborador.view']);
        $gerente = Role::query()->where('grupo_id', $grupo)->where('nome', 'Gerente')->firstOrFail();
        $admin = Role::query()->where('grupo_id', $grupo)->where('nome', 'Administrador')->firstOrFail();
        $this->assertContains('colaborador.edit', $gerente->permissions()->pluck('chave')->all());

        $migration = require database_path('migrations/2026_11_21_000100_permissoes_rh_saude_e_remuneracao.php');
        $migration->up();
        $migration->up(); // idempotente: a PK composta acusaria duplicata

        $de = fn (Role $r) => $r->permissions()->pluck('chave')->all();
        foreach ($novas as $chave) {
            $this->assertContains($chave, $de($rh));
            $this->assertContains($chave, $de($admin));
            $this->assertNotContains($chave, $de($gerente));
            $this->assertNotContains($chave, $de($consulta));
        }
    }
}
