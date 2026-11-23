<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Domain\Saas\OperadoresDaPlataforma;
use App\Http\Controllers\Controller;
use App\Models\Saas\PlatformAdmin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Operadores da plataforma (PIE decisão 9, pendência do C3). Só o dono
 * (`plataforma.papel:dono`); a regra mora em `OperadoresDaPlataforma`.
 */
class OperadorController extends Controller
{
    public function __construct(private OperadoresDaPlataforma $operadores) {}

    /** GET /superadmin/operadores */
    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->operadores->listar()]);
    }

    /** POST /superadmin/operadores */
    public function store(Request $request): JsonResponse
    {
        $papeis = [PlatformAdmin::PAPEL_DONO, PlatformAdmin::PAPEL_SUPORTE];
        $d = $request->validate([
            'nome' => 'required|string|max:150',
            'email' => 'required|email|max:190|unique:platform_admins,email',
            // Esta conta cruza todas as revendas: piso mais alto que o do tenant.
            'password' => ['required', 'string', Password::min(12)->letters()->mixedCase()->numbers()],
            'papel' => ['nullable', Rule::in($papeis)],
        ]);

        return response()->json(['data' => $this->operadores->criar($d)], 201);
    }

    /** PUT /superadmin/operadores/{id} — troca papel e/ou ativa/desativa. */
    public function update(Request $request, int $id): JsonResponse
    {
        $d = $request->validate([
            'papel' => ['sometimes', Rule::in([PlatformAdmin::PAPEL_DONO, PlatformAdmin::PAPEL_SUPORTE])],
            'ativo' => 'sometimes|boolean',
        ]);

        return response()->json(['data' => $this->operadores->alterar($id, $d)]);
    }
}
