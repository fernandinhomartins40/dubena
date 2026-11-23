<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Saas\CidadeService;
use App\Http\Controllers\Concerns\AutorizaPorPermissao;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Saas\CidadePlataforma;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cidades da plataforma (P3) — catálogo (cidades_plataforma) e o vínculo
 * empresa↔cidade (em quais cidades a empresa ativa atua).
 *
 * O catálogo é GLOBAL e a revenda só o LÊ: criar, editar e apagar cidade é da
 * plataforma (`SuperAdmin\PainelController`, com trilha). Decisão do dono de
 * 22/11 — antes um usuário de revenda com `cidade.create` mudava a descoberta
 * de TODAS as revendas e não deixava trilha de plataforma (A2, pendência).
 *
 * Cidade é dimensão de descoberta/relatório — NÃO afeta o isolamento por empresa,
 * que segue por Grupo→Empresa + RLS.
 */
class CidadeController extends Controller
{
    use AutorizaPorPermissao;

    public function __construct(private CidadeService $service) {}

    /** GET /admin/cidades — catálogo de cidades da plataforma. */
    public function index(Request $request): JsonResponse
    {
        $this->autorizar($request, 'cidade.view');

        $rows = CidadePlataforma::query()
            ->when(trim((string) $request->query('q', '')), fn ($q, $b) => $q->where('nome', 'ilike', '%'.$b.'%'))
            ->orderBy('uf')->orderBy('nome')->get();

        return response()->json(['data' => $rows]);
    }

    /** GET /admin/empresas/{id}/cidades — cidades em que a empresa atua. */
    public function cidadesDaEmpresa(Request $request, int $empresaId): JsonResponse
    {
        $this->autorizar($request, 'empresa.view');
        $empresa = $this->empresaDoGrupo($request, $empresaId);

        return response()->json(['data' => $empresa->cidadesPlataforma()->orderBy('nome')->get(['cidades_plataforma.id', 'nome', 'uf'])]);
    }

    /** PUT /admin/empresas/{id}/cidades — define as cidades em que a empresa atua. */
    public function definirCidadesDaEmpresa(Request $request, int $empresaId): JsonResponse
    {
        $this->autorizar($request, 'empresa.edit');
        $empresa = $this->empresaDoGrupo($request, $empresaId);

        $d = $request->validate([
            'cidade_ids' => 'present|array',
            'cidade_ids.*' => 'integer|exists:cidades_plataforma,id',
        ]);

        $this->service->definirCidadesDaEmpresa($empresa, $d['cidade_ids']);

        return response()->json(['data' => $empresa->cidadesPlataforma()->orderBy('nome')->get(['cidades_plataforma.id', 'nome', 'uf'])]);
    }

    /** Resolve a empresa garantindo que pertence ao grupo do usuário (anti-cross-tenant). */
    private function empresaDoGrupo(Request $request, int $empresaId): Empresa
    {
        $user = $request->user();
        $grupo = (int) ($user->empresa?->grupo_id ?? $user->grupo_id);

        $empresa = Empresa::query()->where('grupo_id', $grupo)->findOrFail($empresaId);
        // R3-F-06: a empresa da mesma rede sem concessão ao usuário respondia 200
        // com lista vazia (a RLS filtrava o vínculo). O contrato do resto da API é 404.
        abort_unless($user->podeAcessarEmpresa($empresaId), 404);

        return $empresa;
    }
}
