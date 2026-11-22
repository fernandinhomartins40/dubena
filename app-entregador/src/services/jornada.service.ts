import Http from "@/helpers/http"
import { Dashboard, Fechamento, Jornada, Rota, VeiculoOpcao } from "@/types/types"

/**
 * JornadaService (L4) — turno do entregador contra `app/v1/entregador/*`. A jornada
 * é o vínculo entregador↔veículo e o "estar em serviço" (o backend só usa o GPS e
 * distribui para quem tem jornada ativa).
 */

/** Veículos ativos da empresa (seleção no início da jornada). */
const Veiculos = (): Promise<VeiculoOpcao[]> =>
    Http.PrepareRequest("app/v1/entregador/veiculos", "GET")

/** Jornada ativa (ou null). */
const Atual = (): Promise<Jornada | null> =>
    Http.PrepareRequest("app/v1/entregador/jornada", "GET")

/** Inicia a jornada com veículo + checklist. */
const Iniciar = (payload: {
    veiculo_id?: number | null
    km_inicial?: number | null
    checklist?: Record<string, string | boolean>
}): Promise<Jornada> =>
    Http.PrepareRequest("app/v1/entregador/jornada/iniciar", "POST", payload)

/**
 * Encerra a jornada (km final opcional). P2-C-13: com entrega em aberto o
 * servidor só aceita com `confirmar_pendencias` — confirmado no "Fechar o dia".
 */
const Encerrar = (kmFinal?: number | null, confirmarPendencias = false): Promise<Jornada> =>
    Http.PrepareRequest("app/v1/entregador/jornada/encerrar", "POST", {
        km_final: kmFinal ?? null,
        confirmar_pendencias: confirmarPendencias,
    })

/** "Fechar o dia": entregas abertas e dinheiro em mãos por forma (P2-C-13). */
const obterFechamento = (): Promise<Fechamento> =>
    Http.PrepareRequest("app/v1/entregador/fechamento", "GET")

/** Resumo do dia. (nome difere do TIPO Dashboard — Babel rejeita colisão de binding) */
const obterDashboard = (): Promise<Dashboard> =>
    Http.PrepareRequest("app/v1/entregador/dashboard", "GET")

/** Rota otimizada das entregas ativas (L5/L6). */
const obterRota = (): Promise<Rota> =>
    Http.PrepareRequest("app/v1/entregador/rota", "GET")

/** Inicia a rota: move as entregas para "Saiu para entrega" (cliente é avisado). */
const iniciarRota = (): Promise<{ iniciados: number }> =>
    Http.PrepareRequest("app/v1/entregador/rota/iniciar", "POST")

const JornadaService = {
    Veiculos, Atual, Iniciar, Encerrar, Fechamento: obterFechamento,
    Dashboard: obterDashboard, Rota: obterRota, IniciarRota: iniciarRota,
}

export default JornadaService
