<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PasswordPolicy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * PIE rodada 4 (A1, pendência) — o próprio usuário troca a senha no painel:
 * exige a atual, segue a política de senha, derruba as outras sessões e não
 * é alcançável por token de app.
 */
class TrocaDeSenhaTest extends TestCase
{
    use RefreshDatabase;

    private function usuario(): User
    {
        $empresa = Empresa::factory()->create();

        return User::factory()->create([
            'empresa_id' => $empresa->id, 'grupo_id' => $empresa->grupo_id,
            'password' => Hash::make('Senha-Antiga-1'), 'ativo' => true,
        ]);
    }

    private function trocar(string $token, array $corpo): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->putJson('/api/admin/seguranca/senha', $corpo);
    }

    public function test_troca_com_a_senha_atual_e_derruba_as_outras_sessoes(): void
    {
        $user = $this->usuario();
        $user->createToken('celular-perdido');
        $atual = $user->createToken('spa');

        $nova = ['password' => 'Senha-Nova-2026', 'password_confirmation' => 'Senha-Nova-2026'];
        $this->trocar($atual->plainTextToken, $nova + ['senha_atual' => 'errada'])
            ->assertStatus(422)->assertJsonValidationErrors('senha_atual');
        $this->assertTrue(Hash::check('Senha-Antiga-1', $user->refresh()->password));
        $this->assertSame(2, $user->tokens()->count());

        $this->trocar($atual->plainTextToken, $nova + ['senha_atual' => 'Senha-Antiga-1'])->assertOk();

        $this->assertTrue(Hash::check('Senha-Nova-2026', $user->refresh()->password));
        $this->assertSame([$atual->accessToken->id], $user->tokens()->pluck('id')->all(), 'só a sessão atual sobrevive');
        $this->assertDatabaseHas('security_events', ['tipo' => 'senha.trocada', 'user_id' => $user->id]);
    }

    public function test_segue_a_politica_de_senha_da_empresa(): void
    {
        $user = $this->usuario();
        PasswordPolicy::withoutTenant()->create(['empresa_id' => $user->empresa_id, 'min_len' => 14, 'exige_complexidade' => true, 'expira_dias' => 0]);
        $token = $user->createToken('spa')->plainTextToken;

        $this->trocar($token, ['senha_atual' => 'Senha-Antiga-1', 'password' => 'Curta-12345', 'password_confirmation' => 'Curta-12345'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $this->assertTrue(Hash::check('Senha-Antiga-1', $user->refresh()->password));
    }

    /** Revenda suspensa: o núcleo fica só leitura, mas tirar o invasor da conta não pode esperar o pagamento. */
    public function test_revenda_suspensa_ainda_troca_a_senha(): void
    {
        $user = $this->usuario();
        config()->set('saas_transformation.enforcement.licenca', true);
        \App\Models\Saas\Assinatura::withoutTenant()->where('empresa_id', $user->empresa_id)->update(['status' => 'suspensa']);
        $token = $user->createToken('spa')->plainTextToken;

        // Controle: a suspensão está valendo para a escrita de núcleo ao lado.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->putJson('/api/admin/seguranca/politica-senha', ['min_len' => 10, 'exige_complexidade' => false, 'expira_dias' => 0])
            ->assertStatus(402);

        $this->trocar($token, ['senha_atual' => 'Senha-Antiga-1', 'password' => 'Senha-Nova-2026', 'password_confirmation' => 'Senha-Nova-2026'])
            ->assertOk();
    }

    public function test_token_de_app_nao_troca_a_senha_do_painel(): void
    {
        $user = $this->usuario();
        $app = $user->createToken('app', ['role:entregador'])->plainTextToken;

        $this->trocar($app, ['senha_atual' => 'Senha-Antiga-1', 'password' => 'Senha-Nova-2026', 'password_confirmation' => 'Senha-Nova-2026'])
            ->assertForbidden();
        $this->assertTrue(Hash::check('Senha-Antiga-1', $user->refresh()->password));
    }
}
