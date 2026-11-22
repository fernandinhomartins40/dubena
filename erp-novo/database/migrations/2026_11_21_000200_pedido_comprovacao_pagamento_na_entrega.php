<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PIE P2-C-03 (decisão do dono, 21/11): a conclusão da entrega passa a registrar
 * COMO o cliente pagou, quanto o entregador recebeu e quanto devolveu de troco.
 *
 * Mora na comprovação porque é o registro do que aconteceu NA PORTA — o pedido
 * guarda só a condição efetiva (trocada antes do título nascer), e a combinada
 * fica aqui para a trilha: sem ela, "o cliente mudou de dinheiro para PIX" não
 * deixa rastro. É dessa tabela que sai o "dinheiro esperado por forma" do
 * Fechar o dia (P2-C-13).
 *
 * Aditiva: colunas nulas (comprovações anteriores não têm pagamento). A RLS de
 * `pedido_comprovacoes` é por linha e continua valendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_comprovacoes', function (Blueprint $t) {
            $t->foreignId('condicaopagamento_id')->nullable()->after('recebido_por')
                ->constrained('condicaopagamentos')->nullOnDelete();
            $t->foreignId('condicao_combinada_id')->nullable()->after('condicaopagamento_id')
                ->constrained('condicaopagamentos')->nullOnDelete();
            $t->decimal('valor_devido', 12, 2)->nullable()->after('condicao_combinada_id');
            $t->decimal('valor_recebido', 12, 2)->nullable()->after('valor_devido');
            $t->decimal('troco', 12, 2)->nullable()->after('valor_recebido');
            $t->foreignId('vale_gas_id')->nullable()->after('troco')
                ->constrained('vale_gas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedido_comprovacoes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('vale_gas_id');
            $t->dropConstrainedForeignId('condicao_combinada_id');
            $t->dropConstrainedForeignId('condicaopagamento_id');
            $t->dropColumn(['valor_devido', 'valor_recebido', 'troco']);
        });
    }
};
