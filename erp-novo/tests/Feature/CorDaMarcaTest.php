<?php

namespace Tests\Feature;

use App\Models\ConfigGlobal;
use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cor da marca por revenda (C5 pendência 3; D3, rodada 4). Mora na config do
 * grupo, é editada pelo PUT /config-global e chega à SPA no /me.
 */
class CorDaMarcaTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0:User,1:Empresa} */
    private function revenda(?int $grupoId = null): array
    {
        $empresa = $grupoId ? Empresa::factory()->create(['grupo_id' => $grupoId]) : Empresa::factory()->create();
        $user = User::factory()->create(['empresa_id' => $empresa->id, 'grupo_id' => $empresa->grupo_id]);

        return [$user, $empresa];
    }

    public function test_sem_cor_o_me_devolve_nulo(): void
    {
        [$user] = $this->revenda();

        $this->actingAs($user, 'sanctum')->getJson('/api/me')
            ->assertOk()->assertJsonPath('tenant.cor_marca', null);
    }

    public function test_salva_normaliza_e_chega_no_me_inclusive_da_filial(): void
    {
        [$user, $matriz] = $this->revenda();
        [$userFilial] = $this->revenda($matriz->grupo_id);

        $this->actingAs($user, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => '#7C3AED'])
            ->assertOk()->assertJsonPath('data.cor_marca', '#7c3aed');

        $this->actingAs($user, 'sanctum')->getJson('/api/me')->assertJsonPath('tenant.cor_marca', '#7c3aed');
        $this->actingAs($userFilial, 'sanctum')->getJson('/api/me')->assertJsonPath('tenant.cor_marca', '#7c3aed');

        // Nulo volta ao padrão da plataforma.
        $this->actingAs($user, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => null])
            ->assertOk()->assertJsonPath('data.cor_marca', null);
    }

    public function test_rejeita_o_que_nao_e_hex_de_seis_digitos(): void
    {
        [$user, $empresa] = $this->revenda();

        foreach (['red', '#fff', '7c3aed', '#7c3aedff', '#gggggg', 'url(x)'] as $invalida) {
            $this->actingAs($user, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => $invalida])
                ->assertStatus(422)->assertJsonValidationErrors('cor_marca');
        }

        $this->assertNull(ConfigGlobal::withoutGrupo()->where('grupo_id', $empresa->grupo_id)->value('cor_marca'));
    }

    public function test_outra_revenda_nao_altera_nem_ve_a_cor(): void
    {
        [$userA, $empresaA] = $this->revenda();
        [$userB, $empresaB] = $this->revenda();

        $this->actingAs($userA, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => '#0055aa'])->assertOk();
        $this->actingAs($userB, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => '#aa0000'])->assertOk();

        $this->assertSame('#0055aa', ConfigGlobal::withoutGrupo()->where('grupo_id', $empresaA->grupo_id)->value('cor_marca'));
        $this->assertSame('#aa0000', ConfigGlobal::withoutGrupo()->where('grupo_id', $empresaB->grupo_id)->value('cor_marca'));
        $this->actingAs($userA, 'sanctum')->getJson('/api/me')->assertJsonPath('tenant.cor_marca', '#0055aa');
    }

    public function test_sem_grupo_edit_nao_altera(): void
    {
        [$dono, $empresa] = $this->revenda();
        $this->actingAs($dono, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => '#0055aa'])->assertOk();

        $sem = User::factory()->semPapel()->create(['empresa_id' => $empresa->id, 'grupo_id' => $empresa->grupo_id]);
        $this->actingAs($sem, 'sanctum')->putJson('/api/admin/config-global', ['cor_marca' => '#000000'])->assertForbidden();

        $this->assertSame('#0055aa', ConfigGlobal::withoutGrupo()->where('grupo_id', $empresa->grupo_id)->value('cor_marca'));
    }
}
