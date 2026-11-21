<?php

namespace App\Console\Commands;

use App\Console\Concerns\EnxergaAtravesDaRls;
use App\Domain\Saas\CicloDeVidaAssinatura;
use Illuminate\Console\Command;

/**
 * PIE P2-A-05 — job diário do ciclo de vida da assinatura.
 *
 * Antes nada vencia: trial sem data de fim na prática, contrato encerrado
 * seguindo "ativo" no painel, e o dashboard da plataforma contando trial vencido
 * como cliente. Aqui o vencimento vira transição registrada.
 *
 * Pela conexão de owner: sob RLS, sem envelope, o console lê ZERO assinaturas e
 * sairia com SUCCESS dizendo "nada a vencer" — o portão cego que libera.
 */
class SaasAssinaturaCiclo extends Command
{
    use EnxergaAtravesDaRls;

    protected $signature = 'saas:assinatura:ciclo';

    protected $description = 'Aplica os vencimentos do dia: trial vencido, contrato sem renovação e carência esgotada (P2-A-05).';

    public function handle(CicloDeVidaAssinatura $ciclo): int
    {
        $movidas = $this->comoOwner(fn () => $ciclo->aplicarVencimentos());

        foreach ($movidas as $m) {
            $this->line("  assinatura #{$m['id']}: {$m['de']} -> {$m['para']}");
        }
        $this->info('Assinaturas movidas: '.count($movidas).'.');

        return self::SUCCESS;
    }
}
