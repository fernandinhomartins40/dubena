<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Database\Factories\Support\FronteiraTenant;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Decisão do dono 22/11 (C5 pendência 1): o relatório de comissões é a
 * remuneração de todo o quadro e passa a exigir `colaborador.remuneracao.view`
 * além de `relatorio.view` — em todas as saídas: rota dedicada, central por
 * slug, CSV, PDF e o catálogo. Papéis REAIS do RbacSeeder.
 */
class RelatorioComissoesPermissaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::factory()->create();
        $this->seed(RbacSeeder::class);
    }

    private function com(string $papel): User
    {
        $user = User::factory()->semPapel()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);
        $role = Role::query()->where('grupo_id', $this->empresa->grupo_id)->where('nome', $papel)->firstOrFail();
        $user->roles()->attach($role->id, ['empresa_id' => $this->empresa->id]);
        FronteiraTenant::paraUsuario($user);

        return $user->fresh();
    }

    /** @return list<string> todas as portas para o mesmo dado */
    private function saidas(): array
    {
        $p = 'inicio=2026-11-01&fim=2026-11-30';

        return [
            "/api/admin/relatorios/comissoes?{$p}",
            "/api/admin/relatorios/comissoes?{$p}&formato=csv",
            "/api/admin/relatorios/comissoes?{$p}&formato=pdf",
        ];
    }

    private function noCatalogo(User $u): bool
    {
        $slugs = collect($this->actingAs($u, 'sanctum')->getJson('/api/admin/relatorios/catalogo')->assertOk()->json('data'))->pluck('slug');
        // O catálogo não pode sair vazio por outro motivo e o teste passar.
        $this->assertContains('vendas', $slugs->all());

        return $slugs->contains('comissoes');
    }

    public function test_gerente_padrao_toma_403_em_todas_as_saidas_e_nao_ve_no_catalogo(): void
    {
        $gerente = $this->com('Gerente');
        foreach ($this->saidas() as $url) {
            $this->actingAs($gerente, 'sanctum')->getJson($url)->assertForbidden();
        }
        $this->assertFalse($this->noCatalogo($gerente));
        // Os outros relatórios seguem abertos ao Gerente.
        $this->actingAs($gerente, 'sanctum')->getJson('/api/admin/relatorios/vendas?inicio=2026-11-01&fim=2026-11-30')->assertOk();
    }

    public function test_gerente_com_a_concessao_le(): void
    {
        $gerente = $this->com('Gerente');
        Role::query()->where('grupo_id', $this->empresa->grupo_id)->where('nome', 'Gerente')->firstOrFail()
            ->permissions()->attach(Permission::query()->where('chave', 'colaborador.remuneracao.view')->value('id'));
        $gerente = $gerente->fresh();

        foreach ($this->saidas() as $url) {
            $this->actingAs($gerente, 'sanctum')->get($url, ['Accept' => 'application/json'])->assertOk();
        }
        $this->assertTrue($this->noCatalogo($gerente));
    }
}
