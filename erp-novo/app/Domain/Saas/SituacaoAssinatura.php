<?php

namespace App\Domain\Saas;

/**
 * PIE P2-A-05 — ciclo de vida da assinatura do tenant.
 *
 *   trial ──► ativa ──► em_atraso ──► suspensa ──► cancelada
 *     │                    │  ▲           │
 *     └──► suspensa        └──┴── ativa ◄─┘
 *
 * Antes o status era texto solto e "inadimplente" cortava NFC-e e cobrança no
 * mesmo instante: uma pendência comercial virava parada fiscal da revenda. Agora
 * o atraso tem carência (configurável) em que nada muda para a revenda, e só a
 * suspensão restringe — e mesmo ela deixa o núcleo legível e nunca bloqueia a
 * nota fiscal que já foi iniciada.
 *
 * Os valores são os que ficam em `assinaturas.status` (varchar 20).
 */
enum SituacaoAssinatura: string
{
    case TRIAL = 'trial';
    case ATIVA = 'ativa';
    case EM_ATRASO = 'em_atraso';
    case SUSPENSA = 'suspensa';
    case CANCELADA = 'cancelada';

    /**
     * Transições permitidas. Cancelada é final: voltar a vender para quem
     * cancelou é uma assinatura nova, com trilha própria — reabrir a antiga
     * apagaria a data em que o contrato acabou.
     *
     * @return list<self>
     */
    public function destinos(): array
    {
        return match ($this) {
            self::TRIAL => [self::ATIVA, self::SUSPENSA, self::CANCELADA],
            self::ATIVA => [self::EM_ATRASO, self::SUSPENSA, self::CANCELADA],
            self::EM_ATRASO => [self::ATIVA, self::SUSPENSA, self::CANCELADA],
            self::SUSPENSA => [self::ATIVA, self::CANCELADA],
            self::CANCELADA => [],
        };
    }

    public function podeIrPara(self $destino): bool
    {
        return in_array($destino, $this->destinos(), true);
    }

    /** Situações que ainda liberam os recursos do plano (sujeitas às datas). */
    public function liberaPlano(): bool
    {
        return in_array($this, [self::TRIAL, self::ATIVA, self::EM_ATRASO], true);
    }

    /**
     * O núcleo do ERP fica só leitura? A revenda suspensa ainda consulta e
     * exporta o que é dela — tirar a leitura seria reter o dado do cliente por
     * pendência comercial.
     *
     * Cancelada também (decisão do dono, 22/11): o contrato acabou, mas o dado
     * é da revenda — ela consulta e exporta, só não opera. Antes (B1) cancelada
     * valia "sem contrato" e só perdia os módulos opcionais, o que deixava uma
     * revenda que encerrou o contrato operando o núcleo de graça para sempre.
     * "Sem assinatura nenhuma" (quem opera antes da conversão) segue fora daqui.
     */
    public function nucleoSomenteLeitura(): bool
    {
        return $this === self::SUSPENSA || $this === self::CANCELADA;
    }

    public function rotulo(): string
    {
        return match ($this) {
            self::TRIAL => 'Período de teste',
            self::ATIVA => 'Ativa',
            self::EM_ATRASO => 'Pagamento em atraso',
            self::SUSPENSA => 'Suspensa',
            self::CANCELADA => 'Cancelada',
        };
    }

    /** @return list<string> */
    public static function valores(): array
    {
        return array_map(fn (self $s) => $s->value, self::cases());
    }
}
