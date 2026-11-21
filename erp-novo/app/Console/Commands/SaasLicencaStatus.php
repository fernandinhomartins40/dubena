<?php

namespace App\Console\Commands;

use App\Console\Concerns\EnxergaAtravesDaRls;
use App\Models\Empresa;
use App\Models\Saas\Assinatura;
use App\Models\Saas\Plano;
use App\Models\Saas\TenantCompany;
use Illuminate\Console\Command;

/**
 * F2-04 — o retrato que decide se dá para ligar `SAAS_ENFORCE_LICENCA`.
 *
 * Duas perguntas, e o comando existe porque nenhuma delas se responde de cabeça:
 *
 *  1. Alguma empresa dentro da fronteira ficaria SEM módulo nenhum se o
 *     enforcement fosse ligado agora? (empresa sem assinatura vigente)
 *  2. Quantas ainda estão no plano de TRANSIÇÃO em vez de num plano vendável?
 *
 * A segunda é o que impede `Legacy Full` de virar permanente por esquecimento.
 * Um plano de transição sem ninguém contando quanto tempo ele dura deixa de ser
 * transição e vira o plano gratuito com tudo incluso que ninguém aprovou.
 *
 * Sai com FAILURE quando há empresa descoberta: assim serve de portão em
 * script de deploy, e não só de relatório para leitura humana.
 */
class SaasLicencaStatus extends Command
{
    protected $signature = 'saas:licenca:status {--tenant= : restringe a um TenantAccount}';

    protected $description = 'Mostra quem está sem assinatura e quem ainda depende do plano de transição (F2-04).';

    use EnxergaAtravesDaRls;

    public function handle(): int
    {
        // Pela conexão de owner: este é o retrato que autoriza ligar o
        // enforcement, e pelo runtime ele lia zero empresas e saía com SUCCESS.
        return $this->comoOwner(fn () => $this->conferir());
    }

    private function conferir(): int
    {
        $empresas = TenantCompany::query()
            ->where('status', TenantCompany::STATUS_APPROVED)
            ->when($this->option('tenant'), fn ($q, $t) => $q->where('tenant_account_id', (int) $t))
            ->pluck('empresa_id');

        if ($empresas->isEmpty()) {
            $this->warn('Nenhuma empresa com vínculo de tenant aprovado.');

            return self::SUCCESS;
        }

        $nomes = Empresa::withoutGlobalScopes()
            ->whereIn('id', $empresas)
            ->pluck('razao_social', 'id');

        // PIE P2-A-06: a assinatura que vale é a do TENANT da empresa.
        $vigentes = $empresas->mapWithKeys(fn ($id) => [$id => Assinatura::withoutTenant()
            ->with('plano:id,slug,nome,transitorio')
            ->daEmpresa((int) $id)
            ->whereIn('status', [Assinatura::STATUS_ATIVA, Assinatura::STATUS_TRIAL, Assinatura::STATUS_EM_ATRASO])
            ->orderByDesc('id')
            ->first()])->filter();

        $this->relatarDivergencias($empresas->all());

        $semAssinatura = [];
        $emTransicao = [];

        foreach ($empresas as $id) {
            $assinatura = $vigentes->get($id);

            if ($assinatura === null) {
                $semAssinatura[] = $id;

                continue;
            }

            if ($assinatura->plano?->transitorio) {
                $emTransicao[] = $id;
            }
        }

        $this->line('Empresas na fronteira: '.$empresas->count());
        $this->line('Com assinatura vigente: '.$vigentes->count());

        if ($emTransicao !== []) {
            $this->newLine();
            $this->warn('Ainda no plano de TRANSIÇÃO ('.count($emTransicao).') — precisam migrar para um plano vendável:');
            foreach ($emTransicao as $id) {
                $this->line("  #{$id}  ".($nomes[$id] ?? '?'));
            }
        }

        if ($semAssinatura === []) {
            $this->newLine();
            $this->info('Nenhuma empresa descoberta: ligar SAAS_ENFORCE_LICENCA não tira módulo de ninguém.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->error('SEM assinatura ('.count($semAssinatura).') — perderiam TODOS os módulos se o enforcement fosse ligado agora:');
        foreach ($semAssinatura as $id) {
            $this->line("  #{$id}  ".($nomes[$id] ?? '?'));
        }
        $this->newLine();
        $this->comment('Rode `saas:legacy-full --dry-run` para ver a correção proposta.');

        return self::FAILURE;
    }

    /**
     * Assinatura sem tenant de empresa que TEM tenant: é o que a migração
     * `assinatura_do_tenant` deixou para decisão humana, porque as empresas do
     * mesmo tenant tinham contratos diferentes. Segue valendo por empresa até
     * alguém definir o plano da rede (superadmin), que substitui as antigas.
     *
     * @param  list<int>  $empresas
     */
    private function relatarDivergencias(array $empresas): void
    {
        $pendentes = Assinatura::withoutTenant()
            ->whereNull('tenant_account_id')
            ->whereIn('empresa_id', $empresas)
            ->where('status', '!=', Assinatura::STATUS_CANCELADA)
            ->orderBy('empresa_id')
            ->get(['id', 'empresa_id', 'plano_id', 'status']);

        if ($pendentes->isEmpty()) {
            return;
        }

        $this->newLine();
        $this->warn('Assinaturas POR EMPRESA aguardando decisão do plano do tenant ('.$pendentes->count().'):');
        foreach ($pendentes as $a) {
            $this->line("  assinatura #{$a->id}  empresa #{$a->empresa_id}  plano #{$a->plano_id}  {$a->status}");
        }
        $this->comment('Defina o plano da rede em SuperAdmin > Empresas: o contrato novo substitui estas.');
    }
}
