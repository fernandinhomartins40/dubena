<?php

namespace App\Http\Middleware;

use App\Models\Saas\PlatformAdmin;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * PIE decisão 9 — papel exigido por rota do `/api/superadmin`.
 *
 * Uso: `plataforma.papel:dono` ou `plataforma.papel:dono,suporte`. A SPA só
 * esconde botões; quem decide é aqui. Papel desconhecido (ou ausente) não casa
 * com nenhuma lista e recebe 403 — nunca vira "dono" por omissão.
 *
 * Toda rota da plataforma declara o papel (guardião:
 * `PapelDaPlataformaTest`), para que rota nova não nasça aberta a qualquer
 * operador.
 */
class PapelDaPlataforma
{
    public function handle(Request $request, Closure $next, string ...$papeis): Response
    {
        $admin = $request->user();

        if (! $admin instanceof PlatformAdmin || ! in_array((string) $admin->papel, $papeis, true)) {
            return response()->json([
                'message' => 'Seu papel na plataforma não permite esta ação.',
                'papel_exigido' => $papeis,
            ], 403);
        }

        return $next($request);
    }
}
