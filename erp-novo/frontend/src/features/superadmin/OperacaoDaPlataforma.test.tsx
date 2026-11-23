import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import type { ReactNode } from 'react'
import { vi, it, expect, afterEach, beforeEach } from 'vitest'
import { SaEmpresasPage } from './SaEmpresasPage'
import { SaFaturasPage } from './SaFaturasPage'
import { SaOperadoresPage } from './SaOperadoresPage'
import { SaAuthProvider } from './auth'
import { saApi, setSaToken } from './api'
import { toast } from '@/components/ui'

/**
 * PIE rodada 4, onda 4 (D1) — operação da plataforma na SPA: destinos da
 * assinatura vindos do backend, divergência da B1, convite novo do dono,
 * cancelar fatura com motivo e 2ª via, e criação de operador.
 */
beforeEach(() => { setSaToken('token-de-teste') })
afterEach(() => { vi.restoreAllMocks(); setSaToken(null) })

const empresa = {
  id: 7, razao_social: 'Revenda X Ltda', nome_fantasia: 'Revenda X', cnpj: null, grupo: null, ativo: true,
  plano: 'essencial', status_assinatura: 'suspensa', destinos_assinatura: ['suspensa', 'ativa', 'cancelada'], assinatura_divergente: true,
}
const fatura = {
  id: 31, competencia: '2026-12', valor: 150, vencimento: '2026-12-11', situacao: 'aberta', vencida: false,
  paga_em: null, valor_pago: null, empresa_id: 7, empresa: 'Revenda X', plano: 'Essencial',
}

function mount(el: ReactNode, rotas: Record<string, unknown> = {}) {
  vi.spyOn(saApi, 'get').mockImplementation(async (url: string) => {
    if (url === '/me') return { data: { admin: { id: 1, nome: 'Dona', email: 'dona@plat.test', papel: 'dono' } } }
    if (url in rotas) return { data: { data: rotas[url] } }
    return { data: { data: [] } }
  })
  render(
    <MemoryRouter>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <SaAuthProvider>{el}</SaAuthProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

it('assinatura só oferece os destinos que o backend permite, e a divergência aparece', async () => {
  mount(<SaEmpresasPage />, { '/empresas': [empresa], '/planos': [] })
  expect(await screen.findByText('Aguardando plano da rede')).toBeVisible()

  await userEvent.setup().click(await screen.findByRole('button', { name: 'Assinatura' }))
  const dialogo = await screen.findByRole('dialog')
  // O Select do Radix espelha as opções num <select> nativo dentro do form.
  const opcoes = Array.from(dialogo.querySelectorAll('select option')).map((o) => (o as HTMLOptionElement).value).filter(Boolean)
  expect(opcoes).toContain('ativa')
  expect(opcoes).not.toContain('trial')
  expect(opcoes).not.toContain('em_atraso')
})

it('novo convite do dono pede confirmação e mostra o link uma vez', async () => {
  mount(<SaEmpresasPage />, { '/empresas': [empresa] })
  const post = vi.spyOn(saApi, 'post').mockResolvedValue({ data: { data: {
    dono: { id: 5, nome: 'Dono', email: 'dono@x.test' }, convite: { token: 'tok-novo', expira_em: '2026-12-04T10:00:00Z' },
  } } })
  const user = userEvent.setup()

  await user.click(await screen.findByRole('button', { name: 'Novo convite do dono' }))
  expect(post).not.toHaveBeenCalled()
  await user.click(await screen.findByRole('button', { name: 'Gerar convite' }))

  await waitFor(() => expect(post).toHaveBeenCalledWith('/revendas/7/convite'))
  const campo = await screen.findByLabelText('Link de convite do dono')
  expect((campo as HTMLInputElement).value).toContain('token=tok-novo')
})

it('cancelar fatura exige motivo e 2ª via mostra o PIX', async () => {
  mount(<SaFaturasPage />, { '/faturas': [fatura] })
  const post = vi.spyOn(saApi, 'post').mockImplementation(async (url: string) => (url.endsWith('segunda-via')
    ? { data: { data: { ...fatura, copia_e_cola: 'PIX-NOVO', reusada: false } } }
    : { data: { data: { id: 31, situacao: 'cancelada' } } }))
  const user = userEvent.setup()

  await user.click(await screen.findByRole('button', { name: 'Cancelar fatura' }))
  const dialogo = await screen.findByRole('dialog')
  const botao = within(dialogo).getByRole('button', { name: 'Cancelar fatura' })
  expect(botao).toBeDisabled()
  await user.type(within(dialogo).getByLabelText(/Motivo/), 'emitida em duplicidade')
  await user.click(botao)
  await waitFor(() => expect(post).toHaveBeenCalledWith('/faturas/31/cancelar', { motivo: 'emitida em duplicidade' }))

  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
  await user.click(screen.getByRole('button', { name: '2ª via' }))
  await waitFor(() => expect(post).toHaveBeenCalledWith('/faturas/31/segunda-via'))
  expect(((await screen.findByLabelText('PIX copia e cola')) as HTMLInputElement).value).toBe('PIX-NOVO')
})

it('fatura paga não oferece cancelar nem 2ª via', async () => {
  mount(<SaFaturasPage />, { '/faturas': [{ ...fatura, situacao: 'paga' }] })
  expect(await screen.findByText('Paga')).toBeVisible()
  expect(screen.queryByRole('button', { name: 'Cancelar fatura' })).toBeNull()
  expect(screen.queryByRole('button', { name: '2ª via' })).toBeNull()
})

it('cria operador de suporte e mostra o erro do backend ao rebaixar o último dono', async () => {
  mount(<SaOperadoresPage />, { '/operadores': [{ id: 1, nome: 'Dona', email: 'dona@plat.test', papel: 'dono', ativo: true, twofa_habilitado: true }] })
  const post = vi.spyOn(saApi, 'post').mockResolvedValue({ data: { data: {} } })
  vi.spyOn(saApi, 'put').mockRejectedValue({ response: { status: 422, data: {
    message: 'x', errors: { papel: ['A plataforma precisa de pelo menos um dono ativo: promova outro operador antes.'] },
  } } })
  const erro = vi.spyOn(toast, 'error')
  const user = userEvent.setup()

  await user.click(await screen.findByRole('button', { name: 'Desativar' }))
  await waitFor(() => expect(erro).toHaveBeenCalledWith(expect.stringMatching(/pelo menos um dono ativo/)))

  await user.click(screen.getByRole('button', { name: /Novo operador/ }))
  const dialogo = await screen.findByRole('dialog')
  await user.type(within(dialogo).getByLabelText(/Nome/), 'Ana')
  await user.type(within(dialogo).getByLabelText(/E-mail/), 'ana@plat.test')
  await user.type(within(dialogo).getByLabelText(/Senha inicial/), 'Senha-Forte-2026')
  await user.click(within(dialogo).getByRole('button', { name: 'Criar operador' }))
  await waitFor(() => expect(post).toHaveBeenCalledWith('/operadores', { nome: 'Ana', email: 'ana@plat.test', password: 'Senha-Forte-2026', papel: 'suporte' }))
})
