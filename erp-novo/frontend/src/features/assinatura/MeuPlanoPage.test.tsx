import { render, screen } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { vi, it, expect, afterEach } from 'vitest'
import { MeuPlanoPage, type MeuPlano } from './MeuPlanoPage'
import { api } from '@/lib/api'
import type { MinhaFatura } from './MinhasFaturas'
import { AvisoSomenteLeitura } from './AvisoSomenteLeitura'

afterEach(() => { vi.restoreAllMocks() })

function mount(d: MeuPlano, faturas: MinhaFatura[] = []) {
  vi.spyOn(api, 'get').mockImplementation(async (url: string) => ({ data: { data: url === '/assinatura/faturas' ? faturas : d } }))
  return render(<MemoryRouter><QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MeuPlanoPage /></QueryClientProvider></MemoryRouter>)
}

const catalogo = [
  { chave: 'nfce', descricao: 'Emissão de NFC-e', habilitado: true },
  { chave: 'crm', descricao: 'CRM', habilitado: false },
]

it('mostra plano, situação, vencimento e o que fazer no atraso', async () => {
  mount({
    assinatura: { status: 'em_atraso', situacao: 'Pagamento em atraso', vigente: true, somente_leitura: false, vencimento: '2026-12-01', carencia_ate: '2026-12-01', plano: { slug: 'essencial', nome: 'Essencial', preco_mensal: 349.9 } },
    catalogo,
  })

  expect(await screen.findByText('Essencial')).toBeVisible()
  expect(screen.getByText('Pagamento em atraso')).toBeVisible()
  expect(screen.getByRole('status')).toHaveTextContent('Tudo continua funcionando até 01/12/2026')
  expect(screen.getByText('(fora do plano)')).toBeInTheDocument()
  expect(api.get).toHaveBeenCalledWith('/assinatura')
})

it('suspensa diz que é só consulta e que a nota iniciada continua', async () => {
  mount({
    assinatura: { status: 'suspensa', situacao: 'Suspensa', vigente: false, somente_leitura: true, vencimento: null, carencia_ate: '2026-11-01', plano: { slug: 'essencial', nome: 'Essencial', preco_mensal: 349.9 } },
    catalogo,
  })

  expect(await screen.findByRole('status')).toHaveTextContent('modo de consulta')
  expect(screen.getByRole('status')).toHaveTextContent('Notas fiscais já iniciadas')
})

const cancelada: MeuPlano = {
  assinatura: { status: 'cancelada', situacao: 'Cancelada', vigente: false, somente_leitura: true, vencimento: null, carencia_ate: null, plano: { slug: 'essencial', nome: 'Essencial', preco_mensal: 349.9 } },
  catalogo,
}

function montarAviso(d: MeuPlano) {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { data: d } })
  return render(<MemoryRouter><QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><AvisoSomenteLeitura /><p>carregado</p></QueryClientProvider></MemoryRouter>)
}

it('cancelada diz somente leitura, que exporta e que a nota iniciada continua', async () => {
  mount(cancelada)
  expect(await screen.findByRole('status')).toHaveTextContent('somente leitura')
  expect(screen.getByRole('status')).toHaveTextContent('exportar')
  expect(screen.getByRole('status')).toHaveTextContent('Notas fiscais já iniciadas')
})

it('faixa do painel avisa a cancelada e some na ativa', async () => {
  const { unmount } = montarAviso(cancelada)
  expect(await screen.findByRole('status')).toHaveTextContent('Assinatura cancelada — somente leitura')
  expect(screen.getByRole('link', { name: 'Ver Meu plano' })).toHaveAttribute('href', '/meu-plano')
  unmount()
  vi.restoreAllMocks()

  montarAviso({ ...cancelada, assinatura: { ...cancelada.assinatura!, status: 'ativa', situacao: 'Ativa', vigente: true, somente_leitura: false } })
  expect(await screen.findByText('carregado')).toBeVisible()
  await new Promise((r) => setTimeout(r, 0))
  expect(screen.queryByRole('status')).toBeNull()
})

it('sem assinatura não inventa plano', async () => {
  mount({ assinatura: null, catalogo })
  expect(await screen.findByText(/não tem plano contratado/)).toBeVisible()
})

it('minhas faturas mostra a vencida com o PIX e a paga sem código', async () => {
  mount({ assinatura: null, catalogo }, [
    { id: 2, competencia: '2026-12', valor: 349.9, vencimento: '2026-12-11', situacao: 'aberta', vencida: true, paga_em: null, copia_e_cola: '000201PIXDAPLATAFORMA' },
    { id: 1, competencia: '2026-11', valor: 349.9, vencimento: '2026-11-11', situacao: 'paga', vencida: false, paga_em: '2026-11-05T10:00:00Z', copia_e_cola: null },
  ])

  expect(await screen.findByText('Vencida')).toBeVisible()
  expect(screen.getByText('Paga')).toBeVisible()
  expect(screen.getByText('000201PIXDAPLATAFORMA')).toBeVisible()
  expect(screen.getAllByRole('button', { name: /Copiar PIX/ })).toHaveLength(1)
  expect(api.get).toHaveBeenCalledWith('/assinatura/faturas')
})
