<?php

use App\Domain\Shared\PermissaoCatalogo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PIE P2-E-11 (decisão 11 do dono, 21/11): saúde ocupacional e remuneração
 * saem de `colaborador.view/edit` e ganham permissão própria.
 *
 * Por que migration: o deploy só roda `migrate` (ver 2026_09_09_000100). Sem
 * isto as chaves novas não existiriam no banco e as abas de ASO, recesso e
 * comissão fechariam para TODO mundo, inclusive o dono.
 *
 * Quem recebe as quatro chaves novas:
 *  - todo papel que hoje tem `colaborador.view` E `colaborador.edit` — é quem
 *    hoje lê e lança ASO/recesso/comissão, e não deve perder isso de surpresa;
 *  - EXCETO o papel padrão "Gerente": pela decisão do dono ele não recebe, e a
 *    revenda concede pelo painel. É a única perda planejada.
 *
 * Perdem acesso a essas três abas: o Gerente padrão e qualquer papel com só
 * `colaborador.view` (leitura do cadastro sem edição). O Administrador tem as
 * duas e recebe.
 *
 * Aditiva e idempotente, como a de 09/09: só insere o que falta.
 */
return new class extends Migration
{
    private const NOVAS = [
        'colaborador.saude.view', 'colaborador.saude.edit',
        'colaborador.remuneracao.view', 'colaborador.remuneracao.edit',
    ];

    public function up(): void
    {
        $agora = now();
        $catalogo = PermissaoCatalogo::comDescricoes();
        foreach (self::NOVAS as $chave) {
            DB::table('permissions')->updateOrInsert(
                ['chave' => $chave],
                ['descricao' => $catalogo[$chave], 'updated_at' => $agora, 'created_at' => $agora],
            );
        }

        $id = DB::table('permissions')->whereIn('chave', ['colaborador.view', 'colaborador.edit'])->pluck('id');
        if ($id->count() < 2) {
            return;
        }

        $papeis = DB::table('permission_role')
            ->join('roles', 'roles.id', '=', 'permission_role.role_id')
            ->whereIn('permission_role.permission_id', $id->all())
            ->where('roles.nome', '!=', 'Gerente')
            ->groupBy('permission_role.role_id')
            ->havingRaw('count(distinct permission_role.permission_id) = 2')
            ->pluck('permission_role.role_id');

        $novas = DB::table('permissions')->whereIn('chave', self::NOVAS)->pluck('id');
        $linhas = [];
        foreach ($papeis as $roleId) {
            $jaTem = DB::table('permission_role')->where('role_id', $roleId)->pluck('permission_id');
            foreach ($novas->diff($jaTem) as $permissionId) {
                $linhas[] = ['role_id' => $roleId, 'permission_id' => $permissionId];
            }
        }
        foreach (array_chunk($linhas, 500) as $lote) {
            DB::table('permission_role')->insert($lote);
        }
    }

    public function down(): void
    {
        // Sem volta, pelo mesmo motivo da 2026_09_09_000100: o rollback do
        // código volta a exigir `colaborador.view/edit`, e as chaves novas
        // ficam inertes. Apagá-las aqui só desfaria concessões feitas pelo painel.
    }
};
