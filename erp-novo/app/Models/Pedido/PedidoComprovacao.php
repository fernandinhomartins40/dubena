<?php

namespace App\Models\Pedido;

use App\Domain\Tenant\BelongsToTenant;
use App\Models\Financeiro\CondicaoPagamento;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Comprovação de entrega (P7) — foto e/ou assinatura + quem recebeu. TENANT.
 * Os paths apontam para o storage PRIVADO (nunca public).
 *
 * PIE P2-C-03: também o pagamento na porta — forma efetiva (e a combinada,
 * quando o cliente mudou), devido, recebido, troco e o Vale Gás resgatado.
 */
class PedidoComprovacao extends Model
{
    use BelongsToTenant;

    /** @var array<string,string> herda empresa_id do pedido na criação sem tenant ativo. */
    protected $tenantParent = ['pedido_id' => 'pedidos'];

    protected $table = 'pedido_comprovacoes';

    protected $fillable = [
        'empresa_id', 'pedido_id', 'entregador_user_id', 'recebido_por',
        'foto_path', 'assinatura_path', 'latitude', 'longitude',
        'condicaopagamento_id', 'condicao_combinada_id', 'valor_devido', 'valor_recebido', 'troco', 'vale_gas_id',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'decimal:7', 'longitude' => 'decimal:7',
            'valor_devido' => 'decimal:2', 'valor_recebido' => 'decimal:2', 'troco' => 'decimal:2',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function condicao(): BelongsTo
    {
        return $this->belongsTo(CondicaoPagamento::class, 'condicaopagamento_id');
    }
}
