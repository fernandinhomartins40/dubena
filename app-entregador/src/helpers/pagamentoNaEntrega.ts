/**
 * Pagamento na entrega e "Fechar o dia" (PIE P2-C-03/P2-C-13, decisão do dono 21/11).
 *
 * Regra espelhada do `EntregaService::registrarPagamento` do erp-novo — só para
 * a tela avisar ANTES de enviar. Quem decide é o servidor (fail-closed): se as
 * duas divergirem, vale o 422 dele. Tudo em centavos: float de dinheiro erra
 * por 0,01 e o servidor compara centavo a centavo.
 */

/** "150", "150,5", "1.234,56" ou "150.50" → centavos; vazio ou inválido → null. */
export const centavos = (texto: string): number | null => {
    const limpo = texto.trim().replace(/\s|R\$/g, "")
    if (limpo === "") return null
    // Com vírgula, ela é o decimal e o ponto é milhar; sem vírgula, o ponto é decimal.
    const normal = limpo.includes(",") ? limpo.replace(/\./g, "").replace(",", ".") : limpo
    if (!/^\d+(\.\d{1,2})?$/.test(normal)) return null
    return Math.round(Number(normal) * 100)
}

export interface EntradaPagamento {
    valorVenda: number
    /** Valor do Vale Gás conferido, em reais (0 sem vale). */
    valorVale: number
    aVista: boolean
    pagoOnline: boolean
    recebidoTexto: string
}

export interface ResultadoPagamento {
    devido: number
    recebido: number | null
    troco: number
    erro: string | null
}

export const calcularPagamento = (e: EntradaPagamento): ResultadoPagamento => {
    const venda = Math.round(e.valorVenda * 100)
    // Pago pelo app ou a prazo: nada a receber na porta.
    const devido = e.pagoOnline || !e.aVista ? 0 : Math.max(0, venda - Math.round(e.valorVale * 100))
    const recebido = centavos(e.recebidoTexto)

    if (recebido === null) return { devido, recebido, troco: 0, erro: "Informe o valor recebido." }
    if (!e.aVista && !e.pagoOnline && recebido !== 0) {
        return { devido, recebido, troco: 0, erro: "Forma a prazo: não se recebe valor na entrega." }
    }
    if (recebido < devido) return { devido, recebido, troco: 0, erro: "Valor recebido menor que o devido." }

    return { devido, recebido, troco: recebido - devido, erro: null }
}

/** Centavos → texto que o servidor lê ("150.00"): o FormData só leva string. */
export const paraEnvio = (c: number): string => (c / 100).toFixed(2)

/** O que impede encerrar sem confirmação. Vazio = pode encerrar direto. */
export const pendenciasDoFechamento = (entregasAbertas: number, acoesNaFila: number): string[] => [
    ...(entregasAbertas > 0 ? [`${entregasAbertas} entrega(s) ainda em aberto`] : []),
    ...(acoesNaFila > 0 ? [`${acoesNaFila} ação(ões) sem sinal, ainda não enviadas`] : []),
]
