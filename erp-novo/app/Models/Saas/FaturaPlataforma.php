<?php

namespace App\Models\Saas;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PIE P2-A-05 (parte 3) — fatura mensal da PLATAFORMA à revenda.
 *
 * Sem `BelongsToTenant` de propósito: quem escreve é a plataforma (job, retorno
 * do PSP), sem envelope, pela conexão de owner; o trait preencheria o tenant da
 * sessão — que ali não existe — e o escopo global esconderia a linha de quem a
 * emite. A revenda lê a SUA por `FaturamentoPlataforma::daEmpresa()`, que filtra
 * pela assinatura do tenant dela.
 */
class FaturaPlataforma extends Model
{
    public const ABERTA = 'aberta';

    public const PAGA = 'paga';

    public const CANCELADA = 'cancelada';

    protected $table = 'plataforma_faturas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'valor_pago' => 'decimal:2',
            'vencimento' => 'date',
            'paga_em' => 'datetime',
        ];
    }

    public function assinatura(): BelongsTo
    {
        return $this->belongsTo(Assinatura::class);
    }

    public function plano(): BelongsTo
    {
        return $this->belongsTo(Plano::class);
    }
}
