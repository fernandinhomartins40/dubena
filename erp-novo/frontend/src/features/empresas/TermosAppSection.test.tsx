import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { api } from '@/lib/api'
import { TermosAppSection } from './TermosAppSection'

/** PIE P2-B-07 — a revenda edita no painel os termos que o app mostra. */

const padrao = {
  empresa_id: 2, nome: 'Gás Exemplo', versao: 'padrao-2026-11-21', titulo: 'Termos de venda da revenda',
  texto: 'Ao fazer pedidos pelo aplicativo, você compra diretamente de Gás Exemplo.', padrao: true, publicado_em: null,
}

function montar() {
  vi.spyOn(api, 'get').mockResolvedValue({ data: { data: padrao } } as never)
  const put = vi.spyOn(api, 'put').mockResolvedValue({ data: { data: { ...padrao, padrao: false, versao: 'abc123' } } })
  render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><TermosAppSection empresaId={2} /></QueryClientProvider>)
  return put
}

afterEach(() => vi.restoreAllMocks())

it('sem texto próprio avisa que o app usa o padrão e não manda nada sem edição', async () => {
  montar()
  expect(await screen.findByText(/texto padrão da plataforma/)).toBeInTheDocument()
  expect(screen.getByRole('button', { name: /Publicar termos/ })).toBeDisabled()
})

it('publica o texto digitado no endpoint da empresa', async () => {
  const put = montar()
  const user = userEvent.setup()
  await user.type(await screen.findByLabelText('Termos de venda no aplicativo'), 'Nossos termos.')
  await user.click(screen.getByRole('button', { name: /Publicar termos/ }))
  await waitFor(() => expect(put).toHaveBeenCalledWith('/empresas/2/termos-app', { texto: 'Nossos termos.' }))
})
