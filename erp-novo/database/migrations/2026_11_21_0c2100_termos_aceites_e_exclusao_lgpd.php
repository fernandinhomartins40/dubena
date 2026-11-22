<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PIE P2-B-07 e P2-B-05 (decisões do dono, 21/11). Aditiva.
 *
 * `termos_aceites` — quem aceitou qual versão de qual termo, e quando. No
 * marketplace há dois termos (plataforma e revenda), e a revenda muda quando o
 * consumidor troca de loja: o aceite é por empresa. `user_id` cai para nulo se o
 * usuário for apagado (exclusão LGPD); `cliente_id` fica, porque o cadastro do
 * cliente é anonimizado, não apagado, e o registro do consentimento é a prova de
 * que ele foi colhido.
 *
 * `clientes.lgpd_excluido_em` — a conta foi excluída pelo titular. É o que torna
 * a exclusão idempotente e o que impede o painel de "reativar" um titular que
 * pediu para sair.
 * `clientes.lgpd_reter_fiscal_ate` — até quando nome e CPF ficam guardados
 * porque há documento fiscal. Nulo = nada a guardar. O comando
 * `lgpd:expirar-retencao-fiscal` apaga depois dessa data.
 *
 * Tabela nova nasce com RLS canônica, policy e GRANT aqui mesmo: a descoberta
 * automática da RLS só varreu as tabelas uma vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('termos_aceites', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $t->foreignId('tenant_account_id')->nullable()->constrained('tenant_accounts')->restrictOnDelete();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('cliente_id')->nullable()->constrained('clientes')->nullOnDelete();
            $t->string('tipo', 12);      // plataforma | revenda
            $t->string('versao', 64);
            $t->dateTime('aceito_em');
            $t->string('app_versao', 20)->nullable();
            $t->timestamps();
            $t->unique(['empresa_id', 'cliente_id', 'tipo', 'versao']);
        });

        Schema::table('clientes', function (Blueprint $t) {
            $t->dateTime('lgpd_excluido_em')->nullable();
            $t->date('lgpd_reter_fiscal_ate')->nullable();
        });

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // O aceite é prova: o runtime só lê e acrescenta. O REVOKE é o que
        // restringe — o ALTER DEFAULT PRIVILEGES já deu UPDATE/DELETE a toda
        // tabela nova (CLAUDE.md, "GRANT SELECT não restringe"). A anulação de
        // user_id/cliente_id na exclusão LGPD é ação de FK, que roda como dono.
        DB::statement('GRANT SELECT, INSERT ON termos_aceites TO erp_app');
        DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON termos_aceites FROM erp_app');
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE termos_aceites_id_seq TO erp_app');
        DB::statement('ALTER TABLE termos_aceites ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE termos_aceites FORCE ROW LEVEL SECURITY');
        DB::statement(
            'CREATE POLICY tenant_isolation ON termos_aceites
             USING (app_tenant_can_read(tenant_account_id, empresa_id))
             WITH CHECK (app_tenant_can_operate(tenant_account_id, empresa_id))'
        );
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $t) {
            $t->dropColumn(['lgpd_excluido_em', 'lgpd_reter_fiscal_ate']);
        });
        Schema::dropIfExists('termos_aceites');
    }
};
