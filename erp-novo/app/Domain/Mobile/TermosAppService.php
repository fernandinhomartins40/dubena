<?php

namespace App\Domain\Mobile;

use App\Models\Cliente\Cliente;
use App\Models\Cliente\TermoAceite;
use App\Models\Empresa;
use App\Models\EmpresaConfig;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Termos do app do consumidor no marketplace (PIE P2-B-07, dono 21/11).
 *
 * O texto da PLATAFORMA vem da config (`termos_app.plataforma`); o da REVENDA é
 * dado do tenant (`empresa_configs.dados.termos_app`), editado no painel. Revenda
 * sem texto recebe o padrão da plataforma com o nome dela — nunca o de outra.
 *
 * A versão da revenda é o hash do texto: mesmo texto, mesma versão. Assim
 * salvar de novo sem mudar nada não obriga ninguém a aceitar outra vez, e
 * qualquer vírgula alterada obriga.
 */
class TermosAppService
{
    public const TIPO_PLATAFORMA = 'plataforma';

    public const TIPO_REVENDA = 'revenda';

    /** @return array{versao: string, titulo: string, texto: string, url_privacidade: string} */
    public function plataforma(): array
    {
        $c = config('termos_app.plataforma');

        return [
            'versao' => (string) $c['versao'],
            'titulo' => (string) $c['titulo'],
            'texto' => (string) $c['texto'],
            'url_privacidade' => url('/privacidade'),
        ];
    }

    /**
     * Precisa enxergar a empresa: chamado dentro do envelope dela (rota pública
     * pelo `AutomacaoPorEmpresa::naEmpresa`, painel pelo middleware).
     *
     * @return array{empresa_id: int, nome: string, versao: string, titulo: string, texto: string, padrao: bool, publicado_em: ?string}
     */
    public function daRevenda(Empresa $empresa): array
    {
        $nome = (string) ($empresa->nome_fantasia ?: $empresa->razao_social);
        $proprio = $this->textoGravado($empresa->id);

        if ($proprio !== null) {
            return [
                'empresa_id' => $empresa->id,
                'nome' => $nome,
                'versao' => (string) $proprio['versao'],
                'titulo' => (string) config('termos_app.revenda_padrao.titulo'),
                'texto' => (string) $proprio['texto'],
                'padrao' => false,
                'publicado_em' => $proprio['publicado_em'] ?? null,
            ];
        }

        $padrao = config('termos_app.revenda_padrao');

        return [
            'empresa_id' => $empresa->id,
            'nome' => $nome,
            // Prefixo próprio: o aceite do padrão nunca se confunde com o de um
            // texto da revenda que por acaso tivesse o mesmo hash.
            'versao' => 'padrao-'.$padrao['versao'],
            'titulo' => (string) $padrao['titulo'],
            'texto' => str_replace('{revenda}', $nome, (string) $padrao['texto']),
            'padrao' => true,
            'publicado_em' => null,
        ];
    }

    /** Texto vazio volta ao padrão da plataforma. */
    public function salvarDaRevenda(Empresa $empresa, ?string $texto): void
    {
        $config = EmpresaConfig::firstOrCreate(['empresa_id' => $empresa->id]);
        $dados = $config->dados ?? [];
        $texto = trim((string) $texto);

        if ($texto === '') {
            unset($dados['termos_app']);
        } else {
            $versao = substr(hash('sha256', $texto), 0, 16);
            $dados['termos_app'] = [
                'texto' => $texto,
                'versao' => $versao,
                // Republicar o mesmo texto não muda a data: a data é da versão.
                'publicado_em' => ($dados['termos_app']['versao'] ?? null) === $versao
                    ? ($dados['termos_app']['publicado_em'] ?? now()->toIso8601String())
                    : now()->toIso8601String(),
            ];
        }

        $config->dados = $dados;
        $config->save();
    }

    /**
     * Registra o aceite que o app colheu antes do login. A versão enviada tem de
     * ser a VIGENTE: aceite de um texto que já mudou não vale para o novo, e o
     * app volta à tela dos termos.
     *
     * @param  array{plataforma?: ?string, revenda?: ?string}  $versoes
     */
    public function registrarAceite(User $user, int $empresaId, array $versoes, ?string $appVersao = null): void
    {
        $versoes = $this->conferir($empresaId, $versoes);
        if ($versoes === []) {
            return;
        }

        $clienteId = Cliente::query()->where('empresa_id', $empresaId)->where('user_id', $user->id)->value('id');

        foreach ($versoes as $tipo => $versao) {
            TermoAceite::query()->firstOrCreate(
                ['empresa_id' => $empresaId, 'cliente_id' => $clienteId, 'tipo' => $tipo, 'versao' => $versao],
                ['user_id' => $user->id, 'aceito_em' => now(), 'app_versao' => $appVersao],
            );
        }
    }

    /**
     * Confere as versões ANTES de qualquer escrita: no cadastro, o cliente nasce
     * de forma irreversível, e um 422 depois dele deixaria o cadastro sem aceite.
     *
     * @param  array<string, ?string>  $versoes
     * @return array<string, string>
     */
    public function conferir(int $empresaId, array $versoes): array
    {
        $versoes = array_filter($versoes, fn ($v) => $v !== null && $v !== '');
        if ($versoes === []) {
            return [];
        }

        $empresa = Empresa::query()->findOrFail($empresaId);
        $vigentes = [
            self::TIPO_PLATAFORMA => $this->plataforma()['versao'],
            self::TIPO_REVENDA => $this->daRevenda($empresa)['versao'],
        ];

        foreach ($versoes as $tipo => $versao) {
            if (($vigentes[$tipo] ?? null) !== $versao) {
                throw ValidationException::withMessages([
                    "termos.{$tipo}" => 'Os termos foram atualizados. Leia e aceite a versão nova para continuar.',
                ]);
            }
        }

        return $versoes;
    }

    /** @return array{texto: string, versao: string, publicado_em?: string}|null */
    private function textoGravado(int $empresaId): ?array
    {
        $termo = EmpresaConfig::query()->where('empresa_id', $empresaId)->first()?->dados['termos_app'] ?? null;

        return is_array($termo) && filled($termo['texto'] ?? null) && filled($termo['versao'] ?? null) ? $termo : null;
    }
}
