import { describe, expect, it } from "vitest"
import { aceitar, erroDeTermosVencidos, paragrafos, termosDoLogin, termosPendentes, TermosVigentes } from "./termos"

/** PIE P2-B-07 — termos da plataforma e da revenda no marketplace. */

const vigentes = (versaoRevenda = "r1", empresa = 2): TermosVigentes => ({
    plataforma: { versao: "p1", titulo: "Plataforma", texto: "a", url_privacidade: "https://x/privacidade" },
    revenda: { empresa_id: empresa, nome: "Revenda", versao: versaoRevenda, titulo: "Revenda", texto: "b", padrao: false },
})

describe("termos do app (P2-B-07)", () => {
    it("primeiro acesso: tudo pendente; depois do aceite, nada", () => {
        expect(termosPendentes(vigentes(), null)).toBe(true)
        expect(termosPendentes(vigentes(), aceitar(vigentes(), null))).toBe(false)
    })

    it("trocar de revenda pede o aceite da nova, sem perder o da antiga", () => {
        const naDois = aceitar(vigentes("r1", 2), null)
        expect(termosPendentes(vigentes("x9", 3), naDois)).toBe(true)
        const nasDuas = aceitar(vigentes("x9", 3), naDois)
        expect(termosPendentes(vigentes("r1", 2), nasDuas)).toBe(false)
        expect(termosPendentes(vigentes("x9", 3), nasDuas)).toBe(false)
    })

    it("texto mudou no painel = nova versão = aceitar de novo", () => {
        const aceitos = aceitar(vigentes("r1"), null)
        expect(termosPendentes(vigentes("r2"), aceitos)).toBe(true)
    })

    it("o login leva só as versões aceitas desta revenda", () => {
        const aceitos = aceitar(vigentes("x9", 3), aceitar(vigentes("r1", 2), null))
        expect(termosDoLogin(aceitos, 2)).toEqual({ plataforma: "p1", revenda: "r1" })
        expect(termosDoLogin(aceitos, 7)).toEqual({ plataforma: "p1" })
        expect(termosDoLogin(null, 2)).toEqual({})
    })

    it("reconhece o 422 de termos vencidos e não confunde com outro 422", () => {
        expect(erroDeTermosVencidos({ status: 422, errors: { "termos.revenda": ["x"] } })).toBe(true)
        expect(erroDeTermosVencidos({ status: 422, errors: { cliente: ["x"] } })).toBe(false)
        expect(erroDeTermosVencidos({ status: 500 })).toBe(false)
    })

    it("quebra o texto em parágrafos", () => {
        expect(paragrafos("Um.\n\nDois.\n  \nTrês.")).toEqual(["Um.", "Dois.", "Três."])
        expect(paragrafos(null)).toEqual([])
    })
})
