<?php

use App\Models\Financeiro\CondicaoPagamento;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Duas perguntas que a condição de pagamento passa a responder como DADO do
 * tenant (decisão do dono, 21/11 — PIE P2-C-03 e P2-B-06):
 *
 *  - `aceita_na_entrega`: o entregador pode registrar esta forma na porta. A
 *    conclusão recusa (422) a forma que não estiver marcada — dinheiro é
 *    fail-closed.
 *  - `disponivel_app`: o consumidor pode escolhê-la no app. Desligada para a
 *    prazo: fiado escolhido pelo cliente é crédito que ninguém aprovou.
 *
 * Default da COLUNA é false (condição nova nasce fechada; o dono liga no
 * painel). A classificação abaixo é a INICIAL, roda uma vez, e usa a mesma
 * regra que o ETL usa (`CondicaoPagamento::classificacaoInicial`) — sem isso a
 * carga que roda DEPOIS desta migration entraria com tudo desligado, e nenhum
 * entregador conseguiria concluir entrega (armadilha do CLAUDE.md: regra de
 * preenchimento que só existe numa migration rodada com o banco vazio).
 * Aditiva; a policy de `condicaopagamentos` é por linha e continua valendo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('condicaopagamentos', function (Blueprint $t) {
            $t->boolean('aceita_na_entrega')->default(false)->after('pix_online');
            $t->boolean('disponivel_app')->default(false)->after('aceita_na_entrega');
        });

        $marcadas = 0;
        foreach (DB::table('condicaopagamentos')->get(['id', 'descricao', 'a_vista']) as $c) {
            // Só as duas colunas desta migration: `pix_online` já existia e
            // pode ter sido ajustado no painel — não se reclassifica aqui.
            $flags = Arr::only(
                CondicaoPagamento::classificacaoInicial((string) $c->descricao, (bool) $c->a_vista),
                ['aceita_na_entrega', 'disponivel_app'],
            );
            $marcadas += DB::table('condicaopagamentos')->where('id', $c->id)->update($flags);
        }

        Log::info("condicaopagamentos.aceita_na_entrega/disponivel_app: {$marcadas} condicao(oes) classificada(s).");
    }

    public function down(): void
    {
        Schema::table('condicaopagamentos', function (Blueprint $t) {
            $t->dropColumn(['aceita_na_entrega', 'disponivel_app']);
        });
    }
};
