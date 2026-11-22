<?php

namespace App\Models\Cliente;

use App\Domain\Tenant\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Aceite de um termo do app (PIE P2-B-07): quem, qual versão, quando.
 * `tenant_account_id` vem do envelope (BelongsToTenant), nunca do payload.
 */
class TermoAceite extends Model
{
    use BelongsToTenant;

    protected $table = 'termos_aceites';

    protected $fillable = [
        'empresa_id', 'user_id', 'cliente_id', 'tipo', 'versao', 'aceito_em', 'app_versao',
    ];

    protected function casts(): array
    {
        return ['aceito_em' => 'datetime'];
    }
}
