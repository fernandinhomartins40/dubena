<?php

namespace Tests\Feature;

use App\Models\Cliente\Cliente;
use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PIE P2-B-07 (dono, 21/11 — marketplace): termos da plataforma e da revenda
 * servidos pelo ERP, editáveis no painel e aceitos com versão registrada.
 * Antes o app lia `gasemcasa.com.br/termos.php`, do controlador antigo.
 */
class TermosAppTest extends TestCase
{
    use RefreshDatabase;

    public function test_sem_empresa_so_a_plataforma_e_revenda_sem_texto_recebe_o_padrao_com_o_nome_dela(): void
    {
        $this->getJson('/api/app/v1/termos')->assertOk()
            ->assertJsonPath('data.plataforma.versao', config('termos_app.plataforma.versao'))
            ->assertJsonPath('data.revenda', null)
            ->assertJsonStructure(['data' => ['plataforma' => ['versao', 'titulo', 'texto', 'url_privacidade']]]);

        $a = Empresa::factory()->create(['nome_fantasia' => 'Gás do Ana']);
        $b = Empresa::factory()->create(['nome_fantasia' => 'Gás do Beto']);
        $this->putTermos($b, 'Texto exclusivo do Beto.');

        $revenda = $this->getJson("/api/app/v1/termos?empresa_id={$a->id}")->assertOk()->json('data.revenda');
        $this->assertTrue($revenda['padrao']);
        $this->assertStringContainsString('Gás do Ana', $revenda['texto']);
        // Nunca o texto de OUTRA revenda.
        $this->assertStringNotContainsString('Beto', $revenda['texto']);
        $this->assertStringStartsWith('padrao-', $revenda['versao']);

        $this->getJson('/api/app/v1/termos?empresa_id=999999')->assertNotFound();
    }

    public function test_painel_edita_o_texto_e_a_versao_acompanha_o_conteudo(): void
    {
        $empresa = Empresa::factory()->create();

        $v1 = $this->putTermos($empresa, 'Versão um dos termos.')->assertOk()->json('data.versao');
        $this->assertSame($v1, $this->putTermos($empresa, 'Versão um dos termos.')->json('data.versao'), 'mesmo texto, mesma versão');
        $v2 = $this->putTermos($empresa, 'Versão dois dos termos.')->json('data.versao');
        $this->assertNotSame($v1, $v2);

        $this->getJson("/api/app/v1/termos?empresa_id={$empresa->id}")->assertOk()
            ->assertJsonPath('data.revenda.texto', 'Versão dois dos termos.')
            ->assertJsonPath('data.revenda.padrao', false)
            ->assertJsonPath('data.revenda.versao', $v2);

        // Vazio volta ao padrão da plataforma.
        $this->putTermos($empresa, '')->assertOk()->assertJsonPath('data.padrao', true);

        // Sem permissão de editar a empresa: 403.
        $semPapel = User::factory()->semPapel()->create(['empresa_id' => $empresa->id, 'grupo_id' => $empresa->grupo_id]);
        $this->actingAs($semPapel, 'sanctum')->putJson("/api/admin/empresas/{$empresa->id}/termos-app", ['texto' => 'x'])->assertForbidden();
    }

    public function test_cadastro_com_o_payload_do_app_registra_quem_qual_versao_e_quando(): void
    {
        $empresa = Empresa::factory()->create();
        $termos = $this->getJson("/api/app/v1/termos?empresa_id={$empresa->id}")->json('data');

        // newuser.tsx + o bloco `termos` que o app manda depois do aceite.
        $this->postJson('/api/app/v1/cliente/cadastro', [
            'firebase_id_token' => 'fake:+5542999990301',
            'empresa_id' => $empresa->id,
            'nome' => 'Maria Exemplo',
            'cpf' => null,
            'datanascimento' => null,
            'plataforma' => 'android',
            'termos' => ['plataforma' => $termos['plataforma']['versao'], 'revenda' => $termos['revenda']['versao']],
        ])->assertCreated();

        $cliente = Cliente::query()->where('nome', 'Maria Exemplo')->sole();
        $aceites = DB::table('termos_aceites')->where('cliente_id', $cliente->id)->orderBy('tipo')->get();
        $this->assertSame(['plataforma', 'revenda'], $aceites->pluck('tipo')->all());
        $this->assertSame($termos['revenda']['versao'], $aceites[1]->versao);
        $this->assertSame($cliente->user_id, (int) $aceites[1]->user_id);
        $this->assertNotNull($aceites[1]->aceito_em);

        // Login de novo com a mesma versão não duplica o registro.
        $this->postJson('/api/app/v1/cliente/login', [
            'firebase_id_token' => 'fake:+5542999990301', 'empresa_id' => $empresa->id,
            'termos' => ['revenda' => $termos['revenda']['versao']],
        ])->assertOk();
        $this->assertSame(2, DB::table('termos_aceites')->where('cliente_id', $cliente->id)->count());
    }

    public function test_versao_que_nao_e_a_vigente_recusa_antes_de_criar_o_cliente(): void
    {
        $empresa = Empresa::factory()->create();

        $this->postJson('/api/app/v1/cliente/cadastro', [
            'firebase_id_token' => 'fake:+5542999990302',
            'empresa_id' => $empresa->id,
            'nome' => 'João Exemplo',
            'termos' => ['revenda' => 'versao-que-mudou'],
        ])->assertStatus(422)->assertJsonValidationErrors('termos.revenda');

        $this->assertSame(0, Cliente::query()->where('nome', 'João Exemplo')->count());
        $this->assertSame(0, DB::table('termos_aceites')->count());
    }

    private function putTermos(Empresa $empresa, string $texto): \Illuminate\Testing\TestResponse
    {
        $admin = User::factory()->create(['empresa_id' => $empresa->id, 'grupo_id' => $empresa->grupo_id]);
        $this->app['auth']->forgetGuards();

        return $this->actingAs($admin, 'sanctum')->putJson("/api/admin/empresas/{$empresa->id}/termos-app", ['texto' => $texto]);
    }
}
