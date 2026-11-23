<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PIE rodada 4 (D2) — `condicaopagamento_parcelas` estava como as filhas que a
 * P2-E-13 corrigiu (`2026_11_20_000100_rls_nas_filhas_de_configuracao_por_grupo`):
 * só o pós-carga `saas:tenant:proteger-configuracao-grupo` lhe dava RLS, e
 * revenda nova, que nunca roda esse comando, ficava sem barreira no banco.
 *
 * Quem grava nela (conferido em 22/11): SÓ o ETL (`ComplementosMigrator::
 * parcelasCondicaoPagamento`), pela conexão `pgsql_owner`. Não há model, rota,
 * tela nem seeder — o runtime não lê nem escreve. Por isso a policy não quebra
 * escritor nenhum: o owner dos composes é superusuário (não sofre o FORCE), e
 * a filha sem chave de tenant casa com o pai também sem chave (`IS NOT DISTINCT
 * FROM`), que é o estado da carga antes do pós-carga.
 *
 * Mesma regra das outras filhas: visível se o PAI for visível. A subconsulta em
 * `condicaopagamentos` passa pela RLS do pai, legada por `grupo_id` ou canônica
 * depois do pós-carga. Migration separada (e não a constante da de 20/11) porque
 * aquela já rodou na homologação: editá-la não alcançaria banco nenhum.
 *
 * Idempotente e não destrutiva: se o pós-carga já criou a `tenant_isolation`
 * (mais estrita), não é tocada. Nenhuma linha é alterada.
 */
return new class extends Migration
{
    private const FILHA = 'condicaopagamento_parcelas';

    private const PAI = 'condicaopagamentos';

    private const FK = 'condicaopagamento_id';

    /** Marca a policy desta migration, para o down não remover a do pós-carga. */
    private const MARCA = 'D2: filha visivel pelo pai';

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        [$filha, $pai, $fk] = [self::FILHA, self::PAI, self::FK];

        DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$filha} TO erp_app");

        $jaTem = (int) DB::scalar(
            "SELECT count(*) FROM pg_policies WHERE schemaname = 'public' AND tablename = ? AND policyname = 'tenant_isolation'",
            [$filha],
        ) > 0;
        if ($jaTem) {
            return;
        }

        DB::statement("ALTER TABLE {$filha} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$filha} FORCE ROW LEVEL SECURITY");
        DB::statement(<<<SQL
            CREATE POLICY tenant_isolation ON {$filha}
            USING (EXISTS (SELECT 1 FROM {$pai} pai WHERE pai.id = {$filha}.{$fk}))
            WITH CHECK (EXISTS (
                SELECT 1 FROM {$pai} pai
                 WHERE pai.id = {$filha}.{$fk}
                   AND pai.tenant_account_id IS NOT DISTINCT FROM {$filha}.tenant_account_id
            ))
        SQL);
        DB::statement("COMMENT ON POLICY tenant_isolation ON {$filha} IS '".self::MARCA."'");
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        $filha = self::FILHA;
        // Só desfaz o que esta migration criou: a policy do pós-carga fica.
        $nossa = (int) DB::scalar(
            "SELECT count(*) FROM pg_policy p JOIN pg_class c ON c.oid = p.polrelid
              WHERE c.relname = ? AND p.polname = 'tenant_isolation'
                AND obj_description(p.oid, 'pg_policy') = ?",
            [$filha, self::MARCA],
        );
        if ($nossa === 0) {
            return;
        }

        DB::statement("DROP POLICY tenant_isolation ON {$filha}");
        DB::statement("ALTER TABLE {$filha} NO FORCE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$filha} DISABLE ROW LEVEL SECURITY");
    }
};
