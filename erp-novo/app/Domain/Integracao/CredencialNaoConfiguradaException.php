<?php

namespace App\Domain\Integracao;

/**
 * FASE 2 (PLANO_SEGURANCA_MULTITENANT_APPS) — dinheiro é FAIL-CLOSED em produção.
 *
 * Lançada quando uma operação financeira (cartão/PIX) precisa da credencial da
 * EMPRESA e ela não está configurada. Em produção NUNCA se herda o env da
 * plataforma para cobrar — seria faturar no credenciamento de outra entidade.
 *
 * O handler global (bootstrap/app.php) converte em 503 com mensagem neutra
 * (`mensagemUsuario`), sem vazar detalhe interno; o detalhe fica no log.
 */
class CredencialNaoConfiguradaException extends \RuntimeException
{
    private function __construct(
        string $mensagemInterna,
        public readonly string $servico,
        public readonly ?int $empresaId,
        public readonly string $mensagemUsuario,
    ) {
        parent::__construct($mensagemInterna);
    }

    public static function cartao(?int $empresaId): self
    {
        return new self(
            "Credencial de CARTÃO não configurada para a empresa {$empresaId} (fail-closed em produção).",
            'cartao',
            $empresaId,
            'Pagamento online indisponível nesta revenda.',
        );
    }

    /**
     * PIE P2-A-05 (parte 3) — a fatura da PLATAFORMA à revenda. Sem a conta da
     * plataforma não se emite: cair na credencial de uma revenda faria a
     * revenda cobrar a si mesma no PSP dela.
     */
    public static function plataforma(): self
    {
        return new self(
            'Credencial PIX da PLATAFORMA não configurada (PLATAFORMA_PIX_CLIENT_ID/SECRET/CHAVE) — nenhuma fatura emitida (fail-closed).',
            'pix_plataforma',
            null,
            'Faturamento da plataforma indisponível.',
        );
    }

    public static function pix(?int $empresaId): self
    {
        return new self(
            "Credencial PIX não configurada para a empresa {$empresaId} (fail-closed em produção).",
            'pix',
            $empresaId,
            'PIX indisponível nesta revenda.',
        );
    }
}
