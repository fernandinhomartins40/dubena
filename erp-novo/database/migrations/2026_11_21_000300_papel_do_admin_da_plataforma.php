<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PIE decisão 9 (rodada 3) — papéis da plataforma.
 *
 * Até aqui todo `platform_admin` fazia tudo: o atendente de suporte podia criar
 * revenda e trocar o plano de uma rede. Agora há dois papéis:
 *  - `dono`: revenda, plano, assinatura, faturamento e migração;
 *  - `suporte`: vê revendas, suspende/reativa com motivo, consulta a trilha.
 *
 * Os admins que já existem viram `dono` — a coluna nasce com esse default, e o
 * Postgres aplica o default às linhas existentes no `ADD COLUMN`. Depois o
 * default passa a `suporte`: admin criado sem papel declarado (insert cru,
 * seeder esquecido) nasce com o MENOR acesso, nunca com o maior.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_admins', function (Blueprint $t) {
            $t->string('papel', 20)->default('dono');
        });

        Schema::table('platform_admins', function (Blueprint $t) {
            $t->string('papel', 20)->default('suporte')->change();
        });
    }

    public function down(): void
    {
        Schema::table('platform_admins', function (Blueprint $t) {
            $t->dropColumn('papel');
        });
    }
};
