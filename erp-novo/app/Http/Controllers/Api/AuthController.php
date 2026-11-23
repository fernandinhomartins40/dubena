<?php

namespace App\Http\Controllers\Api;

use App\Domain\Seguranca\AuditoriaSeguranca;
use App\Domain\Seguranca\LoginSeguranca;
use App\Domain\Seguranca\PasswordPolicyService;
use App\Domain\Seguranca\VerificadorDoisFatores;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\ConfigGlobal;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

/**
 * Autenticação (Sanctum) — suporta os DOIS modos no mesmo endpoint:
 *  - SPA (cookie): se a requisição é stateful (mesmo domínio + csrf-cookie), o
 *    login fixa a sessão (Auth::attempt + regenerate) — o cookie autentica as
 *    próximas requisições.
 *  - Apps/integrações (token): sempre devolve um token Bearer no corpo.
 *
 * A5 — segurança: trilha em login_logs, LOCKOUT por falhas recentes (além do
 * rate-limit) e 2FA (TOTP). Se o usuário tem 2FA habilitado e não envia um `otp`
 * válido, o login responde 423 com `two_factor_required` (sem emitir token).
 */
class AuthController extends Controller
{
    public function __construct(
        private LoginSeguranca $seguranca,
        private VerificadorDoisFatores $doisFatores,
        private AuditoriaSeguranca $auditoria,
    ) {}

    public function login(LoginRequest $request): JsonResponse
    {
        $cred = $request->validated();
        $email = (string) $cred['email'];

        // Lockout: barra antes mesmo de tentar autenticar.
        if ($this->seguranca->bloqueado($email, $request->ip())) {
            $this->seguranca->registrar($request, $email, false, 'lockout');

            return response()->json(['message' => 'Muitas tentativas. Tente novamente em alguns minutos.'], 429);
        }

        if (! Auth::attempt(['email' => $email, 'password' => $cred['password']], remember: true)) {
            $this->seguranca->registrar($request, $email, false, 'credenciais');

            return response()->json(['message' => 'Credenciais inválidas.'], 401);
        }

        /** @var User $user */
        $user = Auth::user();

        if (! $user->ativo) {
            Auth::logout();
            $this->seguranca->registrar($request, $email, false, 'inativo', $user->id, $user->empresa_id);

            return response()->json(['message' => 'Usuário inativo.'], 403);
        }

        // 2FA: se habilitado, exige um OTP válido (ou um recovery code).
        $twofa = $user->twoFactor;
        if ($twofa && $twofa->habilitado) {
            $otp = (string) ($request->input('otp', ''));
            if ($otp === '' || ! $this->doisFatores->verificar($twofa, $otp)) {
                Auth::logout();
                $this->seguranca->registrar($request, $email, false, '2fa', $user->id, $user->empresa_id);

                return response()->json([
                    'message' => 'Código de verificação necessário.',
                    'two_factor_required' => true,
                ], 423);
            }
        }

        // SPA cookie-based: fixa a sessão (o cookie autentica as próximas requisições).
        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        $this->seguranca->registrar($request, $email, true, 'ok', $user->id, $user->empresa_id);

        // S-7: o usuário `support` ignora TODA verificação de permissão (Gate::before).
        // Logar cada gate seria ruído; logamos o LOGIN de suporte — evento raro e
        // acionável — para haver trilha de quando o bypass total entrou em uso.
        if ($user->support) {
            $this->auditoria->registrar('login.suporte', $email, ['user_id' => $user->id]);
        }

        // Token Bearer para apps/integrações (a SPA pode ignorar e usar o cookie).
        $token = $user->createToken('spa')->plainTextToken;

        return response()->json([
            'token' => $token,
            // Shape único (inclui roles/permissions) — o RBAC da SPA depende disto.
            'user' => $user->payloadAuth(),
        ]);
    }

    /**
     * POST /definir-senha — PIE P2-A-01: o dono da revenda nova troca o convite
     * pela senha dele.
     *
     * Convite = token de reset do framework (broker `convites`): só o hash fica
     * no banco, expira e morre no primeiro uso. Não existe "senha temporária"
     * aqui porque o sistema não tem troca obrigatória no primeiro login — uma
     * senha provisória viraria a definitiva, conhecida pelo operador.
     */
    public function definirSenha(Request $request, PasswordPolicyService $politica): JsonResponse
    {
        $d = $request->validate([
            'email' => 'required|email',
            'token' => 'required|string',
            'password' => ['required', 'confirmed', $politica->regra()],
        ]);

        $status = Password::broker('convites')->reset(
            ['email' => mb_strtolower(trim($d['email'])), 'token' => $d['token'], 'password' => $d['password']],
            function (User $user, string $senha) {
                $user->forceFill(['password' => Hash::make($senha)])->save();
            },
        );

        // Mesma resposta para e-mail desconhecido e token inválido/vencido: não
        // dizer qual dos dois falhou não deixa sondar quais e-mails existem.
        abort_unless($status === Password::PASSWORD_RESET, 422, 'Convite inválido ou vencido. Peça um novo ao suporte da plataforma.');

        return response()->json(['message' => 'Senha definida. Entre com o seu e-mail e a nova senha.']);
    }

    public function logout(Request $request): JsonResponse
    {
        // Token: revoga o access token atual. Cookie: invalida a sessão.
        $token = $request->user()?->currentAccessToken();
        if ($token && method_exists($token, 'delete')) {
            $token->delete();
        }

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => 'Sessão encerrada.']);
    }

    /**
     * Quem sou eu / qual empresa (substitui o "quem sou" do legado).
     *
     * Vive num controller, e nao numa closure na rota, porque closure de acao
     * impede `route:cache` — e sem esse cache toda requisicao (e cada processo
     * do scheduler) reparseia as ~1055 linhas de routes/api.php.
     */
    public function me(Request $request, TenantContext $tenant): JsonResponse
    {
        // payloadAuth inclui roles+permissions efetivas na empresa ATIVA
        // (resolvida pelo middleware tenant) — a SPA depende disso para o RBAC.
        return response()->json([
            'user' => $request->user()->payloadAuth($tenant->empresaId()),
            'tenant' => [
                'empresa_id' => $tenant->empresaId(),
                'grupo_id' => $tenant->grupoId(),
                // Cor da marca da revenda (do grupo: a filial herda). Vem no
                // /me porque toda tela autenticada já o carrega; nulo = a cor
                // padrão da plataforma.
                'cor_marca' => $tenant->grupoId() === null ? null
                    : ConfigGlobal::query()->where('grupo_id', $tenant->grupoId())->value('cor_marca'),
            ],
        ]);
    }
}
