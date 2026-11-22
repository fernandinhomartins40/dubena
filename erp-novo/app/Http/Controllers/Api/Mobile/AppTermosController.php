<?php

namespace App\Http\Controllers\Api\Mobile;

use App\Domain\Mobile\TermosAppService;
use App\Domain\Tenant\AutomacaoPorEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Empresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /app/v1/termos — termos vigentes do app do consumidor (PIE P2-B-07).
 *
 * PÚBLICA: o consumidor lê e aceita ANTES do login (o aceite vai junto do
 * login/cadastro). Antes, o app buscava um JSON no site do controlador antigo
 * — outra empresa —, e "Aceitar" ficava habilitado mesmo com a busca falhando.
 *
 * Sem `empresa_id`, só o termo da plataforma. Com ele, também o da revenda,
 * lido dentro da fronteira da empresa: rota pública não tem envelope, e sob RLS
 * a configuração dela leria vazio — o app mostraria o padrão no lugar do texto
 * que a revenda escreveu.
 */
class AppTermosController extends Controller
{
    public function vigentes(Request $request, TermosAppService $termos, AutomacaoPorEmpresa $automacao): JsonResponse
    {
        $d = $request->validate(['empresa_id' => 'nullable|integer|min:1']);

        $revenda = null;
        if (! empty($d['empresa_id'])) {
            $empresaId = (int) $d['empresa_id'];
            $ler = function () use ($termos, $empresaId): ?array {
                $empresa = Empresa::query()->where('ativo', true)->find($empresaId);

                return $empresa ? $termos->daRevenda($empresa) : null;
            };
            $revenda = config('saas_transformation.enforcement.tenant_envelope')
                ? $automacao->naEmpresa($empresaId, $ler)
                : $ler();
            abort_if($revenda === null, 404, 'Revenda não encontrada.');
        }

        return response()->json(['data' => [
            'plataforma' => $termos->plataforma(),
            'revenda' => $revenda,
        ]]);
    }
}
