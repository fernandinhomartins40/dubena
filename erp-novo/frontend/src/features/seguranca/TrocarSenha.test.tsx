import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { vi, it, expect, afterEach } from 'vitest'
import { api } from '@/lib/api'
import { TrocarSenhaCard } from './SegurancaPage'

/** A1 — troca da própria senha: envia a atual e mostra o erro do backend no campo. */
afterEach(() => { vi.restoreAllMocks() })

function mount() {
  render(<QueryClientProvider client={new QueryClient()}><TrocarSenhaCard /></QueryClientProvider>)
}

async function preencher(atual: string) {
  const user = userEvent.setup()
  await user.type(screen.getByLabelText(/Senha atual/), atual)
  await user.type(screen.getByLabelText(/^Nova senha/), 'Senha-Nova-2026')
  await user.type(screen.getByLabelText(/Confirme a nova senha/), 'Senha-Nova-2026')
  await user.click(screen.getByRole('button', { name: 'Trocar senha' }))
}

it('envia a senha atual e a nova ao backend', async () => {
  const put = vi.spyOn(api, 'put').mockResolvedValue({ data: { message: 'Senha alterada.' } })
  mount()
  await preencher('Senha-Antiga-1')
  await waitFor(() => expect(put).toHaveBeenCalledWith('/seguranca/senha', {
    senha_atual: 'Senha-Antiga-1', password: 'Senha-Nova-2026', password_confirmation: 'Senha-Nova-2026',
  }))
})

it('senha atual errada aparece no campo', async () => {
  vi.spyOn(api, 'put').mockRejectedValue({ response: { status: 422, data: {
    message: 'Senha atual incorreta.', errors: { senha_atual: ['Senha atual incorreta.'] },
  } } })
  mount()
  await preencher('errada')
  expect(await screen.findByText('Senha atual incorreta.', { selector: 'p, span, div' })).toBeVisible()
})
