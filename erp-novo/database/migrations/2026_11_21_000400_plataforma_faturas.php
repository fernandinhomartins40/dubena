<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PIE P2-A-05 (parte 3) — fatura mensal da PLATAFORMA à revenda.
 *
 * É dinheiro que a revenda deve ao SaaS, cobrado na conta da plataforma — não
 * confundir com `pix_cobrancas`, que é a revenda cobrando o cliente dela.
 *
 * - `unique(assinatura_id, competencia)`: o job mensal pode rodar duas vezes
 *   (cron repetido, reexecução manual depois de falha do PSP) sem cobrar em
 *   dobro. Quem garante é o banco, não um `exists()` antes do insert.
 * - `empresa_id` é a empresa de referência da assinatura; `tenant_account_id`,
 *   o contratante. RLS canônica como toda tabela com empresa.
 * - O runtime (`erp_app`) só LÊ: quem emite e dá baixa é a plataforma, pela
 *   conexão de owner. Sem o REVOKE, o `ALTER DEFAULT PRIVILEGES` daria escrita
 *   (armadilha do CLAUDE.md) e uma revenda poderia, por qualquer caminho de
 *   runtime, marcar a própria fatura como paga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plataforma_faturas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assinatura_id')->constrained('assinaturas')->restrictOnDelete();
            $t->foreignId('tenant_account_id')->nullable()->constrained('tenant_accounts')->nullOnDelete();
            $t->foreignId('empresa_id')->nullable()->constrained('empresas')->nullOnDelete();
            $t->foreignId('plano_id')->constrained('planos')->restrictOnDelete();
            $t->char('competencia', 7); // AAAA-MM
            $t->decimal('valor', 12, 2);
            $t->date('vencimento');
            $t->string('situacao', 20)->default('aberta'); // aberta | paga | cancelada
            $t->string('txid', 64)->unique();
            $t->string('psp', 30);
            $t->text('copia_e_cola')->nullable();
            $t->text('qrcode')->nullable();
            $t->string('e2eid', 64)->nullable();
            $t->decimal('valor_pago', 12, 2)->nullable();
            $t->timestamp('paga_em')->nullable();
            $t->timestamps();

            $t->unique(['assinatura_id', 'competencia']);
            $t->index(['situacao', 'vencimento']);
        });

        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        // Descoberta automática da RLS varreu o banco uma vez; tabela nova traz a sua.
        DB::statement('ALTER TABLE plataforma_faturas ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE plataforma_faturas FORCE ROW LEVEL SECURITY');
        DB::statement('DROP POLICY IF EXISTS tenant_isolation ON plataforma_faturas');
        DB::statement(
            'CREATE POLICY tenant_isolation ON plataforma_faturas
             USING (app_tenant_can_read(tenant_account_id, empresa_id))
             WITH CHECK (app_tenant_can_operate(tenant_account_id, empresa_id))'
        );

        if (DB::selectOne("select 1 as ok from pg_roles where rolname = 'erp_app'") !== null) {
            DB::statement('GRANT SELECT ON plataforma_faturas TO erp_app');
            DB::statement('REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON plataforma_faturas FROM erp_app');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('plataforma_faturas');
    }
};
