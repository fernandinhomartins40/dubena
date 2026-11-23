<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Apoio\CadastroApoioRegistry;
use App\Domain\Apoio\CadastroApoioService;
use App\Http\Controllers\Concerns\AutorizaPorPermissao;
use App\Http\Controllers\Controller;
use App\Models\Apoio\Banco;
use App\Rules\ExisteNoTenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Cadastros de apoio (genérico, parametrizado por TIPO) — N1.
 * Contrato consumido pela SPA: GET /cadastros/{tipo}, POST /cadastros/{tipo},
 * PUT/DELETE /cadastros/{tipo}/{id}. Resposta sempre { data: ... }.
 */
class CadastroApoioController extends Controller
{
    use AutorizaPorPermissao;

    public function __construct(
        private CadastroApoioRegistry $registry,
        private CadastroApoioService $service,
    ) {}

    public function index(Request $request, string $tipo): JsonResponse
    {
        $cfg = $this->registry->config($tipo);
        $this->autorizar($request, "{$cfg['modulo']}.view");

        $rows = $this->service->listar($tipo, trim((string) $request->query('q', '')) ?: null);

        return response()->json(['data' => $this->ocultarRestritos($request, $cfg, $rows)]);
    }

    public function store(Request $request, string $tipo): JsonResponse
    {
        $cfg = $this->registry->config($tipo);
        $this->autorizar($request, "{$cfg['modulo']}.create");
        $this->autorizarRestritos($request, $cfg);

        $dados = $this->validar($request, $cfg['extras']);
        $registro = $this->service->criar($tipo, $dados);

        return response()->json(['data' => $this->ocultarRestritos($request, $cfg, $registro)], 201);
    }

    public function update(Request $request, string $tipo, int $id): JsonResponse
    {
        $cfg = $this->registry->config($tipo);
        $this->autorizar($request, "{$cfg['modulo']}.edit");
        $this->autorizarRestritos($request, $cfg);

        $dados = $this->validar($request, $cfg['extras']);
        $registro = $this->service->atualizar($tipo, $id, $dados);

        return response()->json(['data' => $this->ocultarRestritos($request, $cfg, $registro)]);
    }

    public function destroy(Request $request, string $tipo, int $id): JsonResponse
    {
        $cfg = $this->registry->config($tipo);
        $this->autorizar($request, "{$cfg['modulo']}.delete");

        $this->service->excluir($tipo, $id);

        return response()->json(['message' => 'Registro excluído.']);
    }

    /**
     * Gravar um campo restrito exige o `.edit` do módulo dele. Recusa (403) em
     * vez de descartar: campo engolido em silêncio parece salvo e não está.
     *
     * @param  array{restritos?: array<string, string>}  $cfg
     */
    private function autorizarRestritos(Request $request, array $cfg): void
    {
        foreach ($cfg['restritos'] ?? [] as $campo => $modulo) {
            if ($request->has($campo)) {
                $this->autorizar($request, "{$modulo}.edit");
            }
        }
    }

    /**
     * Sem o `.view` do módulo do campo, ele sai da resposta.
     *
     * @param  array{restritos?: array<string, string>}  $cfg
     * @param  Collection<int, Model>|Model  $dados
     * @return Collection<int, Model>|Model
     */
    private function ocultarRestritos(Request $request, array $cfg, Collection|Model $dados): Collection|Model
    {
        $ocultos = array_keys(array_filter(
            $cfg['restritos'] ?? [],
            fn (string $modulo) => Gate::forUser($request->user())->denies("{$modulo}.view"),
        ));

        return $ocultos === [] ? $dados : $dados->makeHidden($ocultos);
    }

    /**
     * Valida descricao + ativo + os extras declarados no registry.
     *
     * @param  array<string, string>  $extras
     * @return array<string, mixed>
     */
    private function validar(Request $request, array $extras): array
    {
        $regras = array_merge(
            ['descricao' => 'required|string|max:255', 'ativo' => 'nullable|boolean'],
            $extras,
        );

        // F2-02: as regras vêm de uma `const` do registry, onde PHP não aceita
        // `new` — a troca acontece aqui. `exists:bancos,id` validaria contra a
        // tabela inteira, deixando uma agência apontar para banco de outro grupo.
        foreach ($regras as $campo => $regra) {
            if (! is_string($regra) || ! str_contains($regra, 'exists:bancos,id')) {
                continue;
            }
            $regras[$campo] = array_map(
                fn (string $p) => $p === 'exists:bancos,id' ? new ExisteNoTenant(Banco::class) : $p,
                explode('|', $regra),
            );
        }

        return $request->validate($regras);
    }
}
