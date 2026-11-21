<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * PIE P2-A-06 — a assinatura passa a ser do TENANT (decisão D2).
 *
 * Por empresa, uma filial nova nascia sem módulo nenhum: `recursoHabilitado`
 * procurava a assinatura pela empresa e não achava. Agora ela é procurada pelo
 * tenant da empresa (vínculo APROVADO em `tenant_companies`), e a empresa
 * continua dona só do que é custo local (overrides de recurso e de limite).
 *
 * Aditiva e reversível, sem apagar nada:
 *  - `tenant_account_id` nasce nulo; `empresa_id` FICA (é a empresa de
 *    referência do contrato e ainda há consumidor dela: a trilha, o painel e a
 *    policy RLS da tabela). Retirá-lo é migration de outro deploy.
 *  - preenchimento: para cada tenant, se as assinaturas não canceladas das suas
 *    empresas forem IGUAIS (plano, situação e datas), todas recebem o tenant.
 *    Se DIVERGIREM, nenhuma recebe — escolher uma seria decidir por alguém que
 *    plano a rede contratou. Elas seguem valendo por empresa, como antes, e
 *    aparecem em `saas:licenca:status` como pendência de decisão humana.
 *  - `em_atraso_desde`: início da carência (P2-A-05).
 *  - o antigo `inadimplente` cortava tudo na hora; vira `em_atraso` desde a
 *    última alteração, e o job diário decide se a carência já passou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assinaturas', function (Blueprint $t) {
            $t->foreignId('tenant_account_id')->nullable()->after('empresa_id')
                ->constrained('tenant_accounts')->restrictOnDelete();
            $t->date('em_atraso_desde')->nullable()->after('trial_ate');
            $t->index(['tenant_account_id', 'status']);
        });

        foreach (DB::table('assinaturas')->where('status', 'inadimplente')->get(['id', 'updated_at']) as $a) {
            DB::table('assinaturas')->where('id', $a->id)->update([
                'status' => 'em_atraso',
                'em_atraso_desde' => substr((string) ($a->updated_at ?? now()), 0, 10),
            ]);
        }

        $this->preencherTenant();
    }

    public function down(): void
    {
        DB::table('assinaturas')->whereIn('status', ['em_atraso', 'suspensa'])->update(['status' => 'inadimplente']);

        Schema::table('assinaturas', function (Blueprint $t) {
            $t->dropIndex(['tenant_account_id', 'status']);
            $t->dropConstrainedForeignId('tenant_account_id');
            $t->dropColumn('em_atraso_desde');
        });
    }

    private function preencherTenant(): void
    {
        $tenantDaEmpresa = DB::table('tenant_companies')
            ->where('status', 'APPROVED')
            ->pluck('tenant_account_id', 'empresa_id');

        $porTenant = [];
        foreach (DB::table('assinaturas')->whereNull('tenant_account_id')->orderBy('id')->get() as $a) {
            $tenant = $tenantDaEmpresa[$a->empresa_id] ?? null;
            if ($tenant !== null) {
                $porTenant[(int) $tenant][] = $a;
            }
        }

        foreach ($porTenant as $tenant => $assinaturas) {
            $correntes = array_filter($assinaturas, fn ($a) => $a->status !== 'cancelada');
            $formas = array_unique(array_map(
                fn ($a) => implode('|', [$a->plano_id, $a->status, $a->inicio, $a->fim, $a->trial_ate]),
                $correntes,
            ));

            if (count($formas) > 1) {
                Log::warning('P2-A-06: assinaturas divergentes no mesmo tenant; mantidas por empresa até decisão humana.', [
                    'tenant_account_id' => $tenant,
                    'assinaturas' => array_values(array_map(fn ($a) => $a->id, $correntes)),
                ]);

                continue;
            }

            DB::table('assinaturas')
                ->whereIn('id', array_map(fn ($a) => $a->id, $assinaturas))
                ->update(['tenant_account_id' => $tenant]);
        }
    }
};
