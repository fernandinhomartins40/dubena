<?php

namespace App\Domain\Saas;

use App\Models\Saas\PlatformAdmin;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PIE decisão 9 (C3, pendência) — gestão dos operadores da plataforma pelo
 * dono: criar suporte, trocar papel, desativar. Antes era seeder ou SQL.
 *
 * Invariante: a plataforma nunca fica sem dono ATIVO. Sem ele ninguém cria
 * revenda, mexe em plano nem promove outro operador — a única saída seria SQL
 * direto em produção. Rebaixar ou desativar o último dono é recusado.
 *
 * O operador novo nasce sem 2FA: o login dele cai no cadastro obrigatório
 * (token de cadastro, `AuthController::login`), como o de qualquer outro.
 */
class OperadoresDaPlataforma
{
    public function __construct(private AuditoriaPlataforma $auditoria) {}

    /** @return Collection<int, array<string, mixed>> */
    public function listar(): Collection
    {
        return PlatformAdmin::query()->orderBy('nome')->get()->map(fn (PlatformAdmin $a) => $this->apresentar($a));
    }

    /** @param  array{nome: string, email: string, password: string, papel?: ?string}  $dados */
    public function criar(array $dados): array
    {
        $admin = new PlatformAdmin(['nome' => $dados['nome'], 'email' => trim($dados['email']), 'password' => $dados['password'], 'ativo' => true]);
        // `papel` fora do $fillable: privilégio só por atribuição explícita.
        $admin->forceFill(['papel' => $dados['papel'] ?? PlatformAdmin::PAPEL_SUPORTE])->save();

        $this->auditoria->registrar('operador.criado', null, 'platform_admins', $admin->id, null, ['email' => $admin->email, 'papel' => $admin->papel]);

        return $this->apresentar($admin);
    }

    /** @param  array{papel?: string, ativo?: bool}  $dados */
    public function alterar(int $id, array $dados): array
    {
        return DB::transaction(function () use ($id, $dados) {
            // Trava os donos ativos: duas trocas simultâneas não podem rebaixar
            // cada uma "o outro" e deixar zero.
            $donos = PlatformAdmin::query()->where('papel', PlatformAdmin::PAPEL_DONO)->where('ativo', true)
                ->lockForUpdate()->pluck('id');
            $admin = PlatformAdmin::query()->lockForUpdate()->findOrFail($id);
            $antes = ['papel' => $admin->papel, 'ativo' => (bool) $admin->ativo];

            $admin->forceFill(array_intersect_key($dados, array_flip(['papel', 'ativo'])));
            $continuaDono = $admin->papel === PlatformAdmin::PAPEL_DONO && $admin->ativo;
            if ($donos->contains($admin->id) && ! $continuaDono && $donos->count() <= 1) {
                throw ValidationException::withMessages([
                    'papel' => 'A plataforma precisa de pelo menos um dono ativo: promova outro operador antes.',
                ]);
            }
            $admin->save();

            // Desativado perde as sessões na hora (o `TokenDeContaAtiva` também
            // barra, mas token que sobra é token que alguém pode reaproveitar).
            if (! $admin->ativo) {
                $admin->tokens()->delete();
            }

            $this->auditoria->registrar('operador.alterado', null, 'platform_admins', $admin->id, $antes, ['papel' => $admin->papel, 'ativo' => (bool) $admin->ativo]);

            return $this->apresentar($admin);
        });
    }

    /** @return array<string, mixed> */
    private function apresentar(PlatformAdmin $a): array
    {
        return [
            'id' => $a->id, 'nome' => $a->nome, 'email' => $a->email, 'papel' => (string) $a->papel,
            'ativo' => (bool) $a->ativo, 'twofa_habilitado' => (bool) $a->twofa_habilitado,
        ];
    }
}
