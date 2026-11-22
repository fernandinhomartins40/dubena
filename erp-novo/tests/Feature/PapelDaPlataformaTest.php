<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Saas\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route as Rotas;
use Tests\TestCase;

/**
 * PIE decisão 9 — papéis da plataforma (dono × suporte), decididos no backend.
 *
 * O guardião varre as rotas VIVAS do `/api/superadmin`: rota nova sem papel
 * declarado reprova, para que ela não nasça aberta a qualquer operador. A
 * matriz confere, rota por rota, que o suporte recebe 403 em tudo o que é só
 * do dono — antes de chegar ao controller.
 */
class PapelDaPlataformaTest extends TestCase
{
    use RefreshDatabase;

    /** Sem papel por desenho: não há operador autenticado nelas. */
    private const PUBLICAS = [
        'POST api/superadmin/login',
        'POST api/superadmin/faturas/retorno',
    ];

    /** @return list<Route> */
    private function rotasDaPlataforma(): array
    {
        return array_values(array_filter(
            Rotas::getRoutes()->getRoutes(),
            fn (Route $r) => str_starts_with($r->uri(), 'api/superadmin/'),
        ));
    }

    private static function chave(Route $r): string
    {
        return collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->first().' '.$r->uri();
    }

    /** @return list<string> papéis declarados na rota */
    private static function papeis(Route $r): array
    {
        foreach ($r->gatherMiddleware() as $m) {
            if (is_string($m) && str_starts_with($m, 'plataforma.papel:')) {
                return explode(',', substr($m, strlen('plataforma.papel:')));
            }
        }

        return [];
    }

    public function test_toda_rota_da_plataforma_declara_o_papel_exigido(): void
    {
        $rotas = $this->rotasDaPlataforma();
        $this->assertGreaterThan(30, count($rotas), 'o guardião precisa varrer as rotas de verdade');

        $semPapel = [];
        foreach ($rotas as $r) {
            if (! in_array(self::chave($r), self::PUBLICAS, true) && self::papeis($r) === []) {
                $semPapel[] = self::chave($r);
            }
            foreach (self::papeis($r) as $p) {
                $this->assertContains($p, [PlatformAdmin::PAPEL_DONO, PlatformAdmin::PAPEL_SUPORTE], self::chave($r).": papel desconhecido '{$p}'");
            }
        }

        $this->assertSame([], $semPapel, 'rota da plataforma sem `plataforma.papel:` declarado');
    }

    /** O dono alcança tudo; ninguém fica sem acesso depois da migração. */
    public function test_o_dono_esta_em_toda_rota_autenticada(): void
    {
        foreach ($this->rotasDaPlataforma() as $r) {
            if (! in_array(self::chave($r), self::PUBLICAS, true)) {
                $this->assertContains(PlatformAdmin::PAPEL_DONO, self::papeis($r), self::chave($r));
            }
        }
    }

    public function test_suporte_recebe_403_em_toda_rota_so_do_dono(): void
    {
        $token = PlatformAdmin::factory()->suporte()->create()->createToken('t')->plainTextToken;

        $soDono = array_filter($this->rotasDaPlataforma(), fn (Route $r) => self::papeis($r) === [PlatformAdmin::PAPEL_DONO]);
        $this->assertGreaterThan(20, count($soDono));

        foreach ($soDono as $r) {
            $uri = '/'.preg_replace(['/\{id\}/', '/\{chave\}/'], ['1', 'nfce'], $r->uri());
            $metodo = strtolower(self::chave($r) === '' ? 'get' : explode(' ', self::chave($r))[0]);
            $resposta = $this->withToken($token)->json($metodo, $uri, []);
            $this->assertSame(403, $resposta->status(), self::chave($r).' deveria barrar o suporte');
        }
    }

    public function test_suporte_ve_revendas_e_suspende_com_motivo(): void
    {
        $empresa = Empresa::factory()->create(['ativo' => true]);
        $token = PlatformAdmin::factory()->suporte()->create()->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/superadmin/empresas')->assertOk();
        $this->withToken($token)->getJson('/api/superadmin/auditoria')->assertOk();
        $this->withToken($token)->getJson('/api/superadmin/me')->assertOk()->assertJsonPath('admin.papel', 'suporte');

        $this->withToken($token)->postJson("/api/superadmin/empresas/{$empresa->id}/suspender")->assertStatus(422);
        $this->assertTrue((bool) $empresa->refresh()->ativo);

        $this->withToken($token)->postJson("/api/superadmin/empresas/{$empresa->id}/suspender", ['motivo' => 'chargeback'])->assertOk();
        $this->assertFalse((bool) $empresa->refresh()->ativo);
        $this->assertDatabaseHas('platform_audit_logs', ['acao' => 'empresa.suspensa', 'empresa_id' => $empresa->id, 'motivo' => 'chargeback']);

        $this->withToken($token)->postJson("/api/superadmin/empresas/{$empresa->id}/reativar", ['motivo' => 'regularizado'])->assertOk();
        $this->assertTrue((bool) $empresa->refresh()->ativo);

        // O que é do dono, não.
        $this->withToken($token)->postJson('/api/superadmin/revendas', [])->assertForbidden();
        $this->withToken($token)->putJson("/api/superadmin/empresas/{$empresa->id}/assinatura", [])->assertForbidden();
    }

    /** Papel desconhecido não vira dono por omissão. */
    public function test_papel_desconhecido_e_barrado(): void
    {
        $admin = PlatformAdmin::factory()->create();
        $admin->forceFill(['papel' => 'estagiario'])->save();
        $token = $admin->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/superadmin/me')->assertForbidden();
        $this->withToken($token)->getJson('/api/superadmin/empresas')->assertForbidden();
    }

    /** Admin criado sem papel (insert cru) nasce suporte; o 2FA continua exigido. */
    public function test_default_do_banco_e_o_menor_acesso(): void
    {
        $id = DB::table('platform_admins')->insertGetId([
            'nome' => 'Sem papel', 'email' => 'sem.papel@plat.test', 'password' => Hash::make('x'),
            'ativo' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(PlatformAdmin::PAPEL_SUPORTE, DB::table('platform_admins')->where('id', $id)->value('papel'));

        $this->postJson('/api/superadmin/login', ['email' => 'sem.papel@plat.test', 'password' => 'x'])
            ->assertStatus(423)->assertJsonMissingPath('token');
    }
}
