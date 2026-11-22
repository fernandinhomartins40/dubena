<?php

namespace App\Console\Commands;

use App\Console\Concerns\EnxergaAtravesDaRls;
use App\Domain\Integracao\CredencialNaoConfiguradaException;
use App\Domain\Saas\FaturamentoPlataforma;
use Illuminate\Console\Command;

/**
 * PIE P2-A-05 (parte 3) — emite a fatura mensal da plataforma a cada revenda.
 *
 * Pela conexão de owner: sob RLS o console lê ZERO assinaturas e sairia com
 * "0 emitidas" e SUCCESS — o faturamento cego que ninguém nota até o caixa.
 * Sem credencial da plataforma (produção, ou driver real), FALHA alto em vez
 * de não emitir em silêncio.
 */
class SaasFaturaEmitir extends Command
{
    use EnxergaAtravesDaRls;

    protected $signature = 'saas:fatura:emitir {--competencia= : AAAA-MM; padrão: mês corrente}';

    protected $description = 'Emite a fatura da plataforma da competência para cada assinatura ativa ou em atraso (idempotente).';

    public function handle(FaturamentoPlataforma $faturamento): int
    {
        try {
            $r = $this->comoOwner(fn () => $faturamento->faturar($this->option('competencia') ?: null));
        } catch (CredencialNaoConfiguradaException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($r['sem_preco'] as $id) {
            $this->warn("  assinatura #{$id}: plano sem preço — não faturada (registrado na trilha).");
        }
        $this->info(sprintf(
            'Competência %s: %d emitida(s), %d já existente(s), %d sem preço.',
            $r['competencia'], count($r['emitidas']), $r['existentes'], count($r['sem_preco']),
        ));

        return self::SUCCESS;
    }
}
