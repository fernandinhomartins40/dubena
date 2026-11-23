<?php

namespace App\Models\Financeiro;

use App\Models\Apoio\CadastroApoio;
use Illuminate\Validation\ValidationException;

/**
 * Condição de pagamento (à vista / N parcelas com intervalo) — C4.
 * Escopada por grupo (via CadastroApoio, que também a põe no CRUD genérico de
 * cadastros). O FinanceiroService usa num_parcelas/intervalo/dias_primeira para
 * parcelar o título do pedido.
 *
 * `pix_online`: o app só gera cobrança PIX para condição marcada (PIE R2-02).
 */
class CondicaoPagamento extends CadastroApoio
{
    protected $table = 'condicaopagamentos';

    protected $fillable = [
        'tenant_account_id', 'grupo_id', 'descricao', 'num_parcelas', 'intervalo_dias',
        'dias_primeira', 'a_vista', 'pix_online', 'aceita_na_entrega', 'disponivel_app', 'ativo',
    ];

    /**
     * Classificação INICIAL de `pix_online`/`aceita_na_entrega`/`disponivel_app` (decisão do
     * dono, 21/11), usada pela migration e pelo ETL — os dois têm de concordar.
     * Depois dela quem manda é o cadastro no painel.
     *
     * Na porta: à vista, ou forma que se paga na hora (dinheiro, PIX, cartão).
     * No app do consumidor: só à vista — a prazo é crédito que exige aprovação.
     *
     * PIX online: nome com "pix" — o mesmo critério da migration de 29/10. Está
     * aqui porque o ETL roda depois dela, com a tabela vazia, e sem isto toda
     * condição PIX migrada entrava desligada (o app não gerava a cobrança).
     *
     * @return array{pix_online: bool, aceita_na_entrega: bool, disponivel_app: bool}
     */
    public static function classificacaoInicial(string $descricao, bool $aVista): array
    {
        $nome = mb_strtolower($descricao);
        $formaDePorta = preg_match('/dinheiro|pix|cart[aã]o|d[eé]bito|cr[eé]dito/u', $nome) === 1;

        return [
            'pix_online' => str_contains($nome, 'pix'),
            'aceita_na_entrega' => $aVista || $formaDePorta,
            'disponivel_app' => $aVista,
        ];
    }

    /**
     * Condição não se apaga, desativa-se: pedidos, títulos, alçadas e a config
     * da empresa a referenciam, e o CRUD genérico de cadastros faz delete
     * físico — que deixaria órfãos (ou estouraria a FK com 500).
     */
    protected static function booted(): void
    {
        static::deleting(function (): void {
            throw ValidationException::withMessages([
                'condicao' => 'Condição de pagamento não pode ser excluída: desative-a.',
            ]);
        });
    }

    protected function casts(): array
    {
        return [
            'num_parcelas' => 'integer',
            'intervalo_dias' => 'integer',
            'dias_primeira' => 'integer',
            'a_vista' => 'boolean',
            'pix_online' => 'boolean',
            'aceita_na_entrega' => 'boolean',
            'disponivel_app' => 'boolean',
            'ativo' => 'boolean',
        ];
    }
}
