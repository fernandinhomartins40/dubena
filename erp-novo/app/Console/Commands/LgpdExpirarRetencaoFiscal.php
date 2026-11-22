<?php

namespace App\Console\Commands;

use App\Console\Concerns\RelataAutomacao;
use App\Domain\Cliente\ExclusaoDeContaService;
use App\Domain\Tenant\AutomacaoPorEmpresa;
use Illuminate\Console\Command;

/**
 * lgpd:expirar-retencao-fiscal — fim da guarda fiscal dos titulares excluídos
 * (PIE P2-B-05).
 *
 * Quem excluiu a conta pelo app e tinha nota fiscal fica com nome e CPF até
 * `clientes.lgpd_reter_fiscal_ate`. Depois disso a guarda deixa de ter base
 * legal, e este comando apaga o que restava. Pelo runtime, empresa a empresa,
 * com a identidade de automação: o UPDATE passa pela RLS.
 *
 * `soAtivas: false`: revenda que saiu do SaaS continua com titulares cujo
 * prazo vence; deixá-la de fora guardaria o dado para sempre.
 */
class LgpdExpirarRetencaoFiscal extends Command
{
    use RelataAutomacao;

    protected $signature = 'lgpd:expirar-retencao-fiscal {--empresa= : Limita a uma empresa}';

    protected $description = 'Apaga nome e CPF dos titulares excluídos cujo prazo de guarda fiscal venceu.';

    public function handle(AutomacaoPorEmpresa $automacao, ExclusaoDeContaService $exclusao): int
    {
        $resultado = $automacao->paraCada(
            fn (int $empresaId) => $exclusao->expirarRetencao($empresaId),
            $this->option('empresa') !== null ? (int) $this->option('empresa') : null,
            soAtivas: false,
        );

        $this->info("Total: {$resultado->total()} titular(es) com a guarda fiscal encerrada.");

        return $this->relatar($resultado);
    }
}
