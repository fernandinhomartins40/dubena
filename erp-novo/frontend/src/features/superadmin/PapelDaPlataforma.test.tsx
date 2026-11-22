import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter } from 'react-router-dom'
import { vi, it, expect, afterEach, beforeEach } from 'vitest'
import { SaEmpresasPage } from './SaEmpresasPage'
import { SaLayout } from './SaLayout'
import { SaAuthProvider } from './auth'
import { saApi, setSaToken } from './api'

/**
 * PIE decisão 9 — a SPA reflete o papel que o backend impõe: o suporte não vê
 * ações de dono, e suspender/reativar pede motivo.
 */
beforeEach(() => {
  setSaToken('token-de-teste')
  // jsdom não tem matchMedia; o ResponsiveSidebar do layout pergunta se é desktop.
  window.matchMedia = vi.fn().mockImplementation((query: string) => ({
    matches: false, media: query, onchange: null, // false = desktop: menu lateral aberto
    addEventListener: vi.fn(), removeEventListener: vi.fn(), addListener: vi.fn(), removeListener: vi.fn(), dispatchEvent: vi.fn(),
  }))
})
afterEach(() => { vi.restoreAllMocks(); setSaToken(null) })

const empresa = { id: 7, razao_social: 'Revenda X Ltda', nome_fantasia: 'Revenda X', cnpj: null, grupo: null, ativo: true, plano: 'Essencial', status_assinatura: 'ativa' }

function mount(papel: 'dono' | 'suporte') {
  vi.spyOn(saApi, 'get').mockImplementation(async (url: string) => {
    if (url === '/me') return { data: { admin: { id: 1, nome: 'Operador', email: 'op@plat.test', papel } } }
    if (url === '/empresas') return { data: { data: [empresa] } }
    return { data: { data: [] } }
  })
  render(
    <MemoryRouter initialEntries={['/superadmin/empresas']}>
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <SaAuthProvider><SaLayout><SaEmpresasPage /></SaLayout></SaAuthProvider>
      </QueryClientProvider>
    </MemoryRouter>,
  )
}

it('suporte não vê ações nem menus do dono', async () => {
  mount('suporte')
  expect(await screen.findByText('Revenda X')).toBeVisible()
  expect(screen.getByRole('button', { name: 'Suspender' })).toBeVisible()
  // O menu está renderizado (senão a ausência abaixo não provaria nada).
  expect(screen.getAllByRole('link', { name: /Empresas/ }).length).toBeGreaterThan(0)
  expect(screen.queryByRole('button', { name: /Nova revenda/ })).toBeNull()
  expect(screen.queryByRole('button', { name: 'Assinatura' })).toBeNull()
  expect(screen.queryByRole('link', { name: /Faturas/ })).toBeNull()
  expect(screen.queryByRole('link', { name: /Migração/ })).toBeNull()
})

it('dono vê tudo', async () => {
  mount('dono')
  expect(await screen.findByText('Revenda X')).toBeVisible()
  await waitFor(() => expect(screen.getByRole('button', { name: /Nova revenda/ })).toBeVisible())
  expect(screen.getByRole('button', { name: 'Assinatura' })).toBeVisible()
  expect(screen.getAllByRole('link', { name: /Faturas/ }).length).toBeGreaterThan(0)
})

it('suspender exige motivo e o envia ao backend', async () => {
  mount('suporte')
  const post = vi.spyOn(saApi, 'post').mockResolvedValue({ data: { message: 'ok' } })
  const user = userEvent.setup()

  await user.click(await screen.findByRole('button', { name: 'Suspender' }))
  const confirmar = await screen.findByRole('button', { name: 'Suspender empresa' })
  expect(confirmar).toBeDisabled()

  await user.type(screen.getByLabelText(/Motivo/), 'chargeback no cartão')
  await user.click(confirmar)

  await waitFor(() => expect(post).toHaveBeenCalledWith('/empresas/7/suspender', { motivo: 'chargeback no cartão' }))
})
