<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cor da marca por revenda (C5 pendência 3; rodada 4, D3).
 *
 * Fica na configuração do GRUPO, e não na empresa: a rede de filiais é uma
 * marca só, e assim a filial herda sem regra de herança nenhuma. Nulo = cor
 * padrão da plataforma (o `--primary` do `index.css`). Aditiva: a tabela já
 * tem RLS e grants, e coluna nova não muda nenhum dos dois.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('config_globais', function (Blueprint $t) {
            $t->string('cor_marca', 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('config_globais', function (Blueprint $t) {
            $t->dropColumn('cor_marca');
        });
    }
};
