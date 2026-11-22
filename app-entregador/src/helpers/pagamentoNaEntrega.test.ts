import { describe, expect, it } from "vitest"
import { calcularPagamento, centavos, paraEnvio, pendenciasDoFechamento } from "./pagamentoNaEntrega"

const base = { valorVenda: 120, valorVale: 0, aVista: true, pagoOnline: false }

describe("pagamento na entrega (P2-C-03)", () => {
    it("lê o valor como o entregador digita", () => {
        expect(centavos("150")).toBe(15000)
        expect(centavos("150,5")).toBe(15050)
        expect(centavos("1.234,56")).toBe(123456)
        expect(centavos("150.50")).toBe(15050)
        expect(centavos("R$ 10,00")).toBe(1000)
        expect(centavos("")).toBeNull()
        expect(centavos("abc")).toBeNull()
        expect(centavos("10,999")).toBeNull()
    })

    it("calcula o troco em centavos", () => {
        const r = calcularPagamento({ ...base, recebidoTexto: "150" })
        expect(r).toEqual({ devido: 12000, recebido: 15000, troco: 3000, erro: null })
        expect(paraEnvio(r.troco)).toBe("30.00")
    })

    it("recebido abaixo do devido é erro (o servidor dá 422)", () => {
        expect(calcularPagamento({ ...base, recebidoTexto: "119,99" }).erro).toMatch(/menor/)
        expect(calcularPagamento({ ...base, recebidoTexto: "" }).erro).toMatch(/Informe/)
    })

    it("o vale abate do devido; pago pelo app e a prazo não cobram na porta", () => {
        expect(calcularPagamento({ ...base, valorVale: 100, recebidoTexto: "20" }).devido).toBe(2000)
        expect(calcularPagamento({ ...base, valorVale: 200, recebidoTexto: "0" }).devido).toBe(0)
        expect(calcularPagamento({ ...base, pagoOnline: true, recebidoTexto: "0" })).toMatchObject({ devido: 0, erro: null })
        expect(calcularPagamento({ ...base, aVista: false, recebidoTexto: "0" }).erro).toBeNull()
        expect(calcularPagamento({ ...base, aVista: false, recebidoTexto: "50" }).erro).toMatch(/prazo/)
    })
})

describe("fechar o dia (P2-C-13)", () => {
    it("pendência exige confirmação; sem pendência encerra direto", () => {
        expect(pendenciasDoFechamento(0, 0)).toEqual([])
        expect(pendenciasDoFechamento(2, 1)).toHaveLength(2)
        expect(pendenciasDoFechamento(0, 3)[0]).toMatch(/sem sinal/)
    })
})
