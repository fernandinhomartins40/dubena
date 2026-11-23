import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'

/** Relatórios (C8): catálogo + consulta JSON + export CSV/PDF (blob). */

export interface RelatorioDef {
  slug: string
  titulo: string
  /** precisa de período (inicio/fim)? */
  periodo: boolean
  /** parâmetro extra opcional, ex.: mês para aniversariantes */
  mes?: boolean
  /** corte em dias (clientes sem compra) — o backend declara em `extras`. */
  dias?: boolean
  /** permissão além de `relatorio.view` (o backend responde 403 sem ela). */
  permissao?: string
}

export const RELATORIOS: RelatorioDef[] = [
  { slug: 'vendas', titulo: 'Vendas por período', periodo: true },
  { slug: 'financeiro', titulo: 'Posição financeira', periodo: true },
  { slug: 'dre', titulo: 'DRE (resultado)', periodo: true },
  { slug: 'movimentacao-caixa', titulo: 'Movimentação de caixa', periodo: true },
  { slug: 'fechamentos-caixa', titulo: 'Fechamentos de caixa', periodo: true },
  // Remuneração de todo o quadro: mesma chave da aba de comissões do RH (decisão 22/11).
  { slug: 'comissoes', titulo: 'Comissões por colaborador', periodo: true, permissao: 'colaborador.remuneracao.view' },
  { slug: 'vale-gas', titulo: 'Vale-gás por situação', periodo: true },
  { slug: 'estoque-baixo', titulo: 'Estoque abaixo do mínimo', periodo: false },
  { slug: 'comodatos', titulo: 'Comodatos em aberto', periodo: false },
  { slug: 'aniversariantes', titulo: 'Aniversariantes do mês', periodo: false, mes: true },
  // F10 — central completa.
  { slug: 'vendas-entregador', titulo: 'Vendas por entregador', periodo: true },
  { slug: 'vendas-operacao', titulo: 'Vendas por operação (PDV/Disk)', periodo: true },
  { slug: 'vendas-produto', titulo: 'Vendas por produto', periodo: true },
  // F3-05 — o canal era gravado desde então e não aparecia em tela nenhuma.
  { slug: 'vendas-canal', titulo: 'Vendas por canal (painel, app, campo, central)', periodo: true },
  { slug: 'nf-emitidas', titulo: 'NF-e emitidas', periodo: true },
  { slug: 'nf-recebidas', titulo: 'NF de entrada (recebidas)', periodo: true },
  { slug: 'promocoes', titulo: 'Promoções e adesão', periodo: false },
  { slug: 'veiculos', titulo: 'Frota e abastecimentos', periodo: false },
  // Triagem F4 §5 — os dois classificados como PRÉ-GO-LIVE.
  { slug: 'fluxo-caixa', titulo: 'Fluxo de caixa projetado', periodo: true },
  { slug: 'clientes-sem-compra', titulo: 'Clientes sem compra (inativos)', periodo: false, dias: true },
]

/** Só os relatórios que o usuário pode abrir — sem isto o item dava 403 ao consultar. */
export function relatoriosVisiveis(can: (permissao: string) => boolean): RelatorioDef[] {
  return RELATORIOS.filter((r) => !r.permissao || can(r.permissao))
}

export function useRelatorio(slug: string, params: Record<string, unknown>, enabled: boolean) {
  return useQuery<unknown>({
    queryKey: ['relatorio', slug, params],
    queryFn: async () => (await api.get(`/relatorios/${slug}`, { params })).data.data,
    enabled,
  })
}

/** Baixa o relatório no formato dado (csv|pdf) disparando o download no browser. */
export async function baixarRelatorio(slug: string, formato: 'csv' | 'pdf', params: Record<string, unknown>): Promise<void> {
  const resp = await api.get(`/relatorios/${slug}`, { params: { ...params, formato }, responseType: 'blob' })
  const url = URL.createObjectURL(resp.data as Blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `${slug}.${formato}`
  document.body.appendChild(a)
  a.click()
  a.remove()
  URL.revokeObjectURL(url)
}
