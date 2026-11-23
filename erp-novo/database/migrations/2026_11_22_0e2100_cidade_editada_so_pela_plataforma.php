<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Decisão do dono (22/11): o catálogo de cidades da plataforma só é editado
 * pela plataforma. As rotas de escrita do painel da revenda saíram, e com elas
 * `cidade.create/edit/delete` do catálogo de permissões.
 *
 * Por que apagar as chaves da tabela, e não só deixá-las inertes: o RbacSeeder
 * monta o papel Administrador com TODAS as linhas de `permissions`
 * (`papeisPadraoDoGrupo`, usado no provisionamento de revenda nova). Sobrando
 * aqui, a chave morta voltaria a ser concedida a toda revenda nova e
 * apareceria em /me. O `cascadeOnDelete` de `permission_role` tira a concessão
 * dos papéis junto.
 *
 * Não toca dado de negócio: só concessão de permissão que não dá acesso a mais
 * nada (a rota não existe). `cidade.view` fica.
 */
return new class extends Migration
{
    private const REMOVIDAS = ['cidade.create', 'cidade.edit', 'cidade.delete'];

    public function up(): void
    {
        $ids = DB::table('permissions')->whereIn('chave', self::REMOVIDAS)->pluck('id');
        // Explícito em vez de confiar só no cascade: o sqlite da suíte não liga FKs sempre.
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
    }

    public function down(): void
    {
        // Devolve as chaves, não as concessões: o rollback do código volta a ter
        // as rotas, e quem deve recebê-las é decisão do dono pelo painel —
        // reconceder a todos daria a revenda o catálogo global de novo.
        $agora = now();
        foreach (self::REMOVIDAS as $chave) {
            DB::table('permissions')->updateOrInsert(
                ['chave' => $chave],
                ['descricao' => $chave, 'updated_at' => $agora, 'created_at' => $agora],
            );
        }
    }
};
