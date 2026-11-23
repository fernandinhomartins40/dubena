import { afterEach, expect, it, vi } from 'vitest'
import { initializeTheme } from './theme'

afterEach(() => {
  vi.unstubAllGlobals()
  localStorage.clear()
  document.documentElement.classList.remove('dark')
})

function sistema(dark: boolean) {
  let ouvinte: ((e: { matches: boolean }) => void) | null = null
  vi.stubGlobal('matchMedia', () => ({ matches: dark, addEventListener: (_: string, f: typeof ouvinte) => { ouvinte = f } }))
  return (agora: boolean) => ouvinte?.({ matches: agora })
}

it('sem escolha salva, acompanha a troca de tema do sistema com a tela aberta', () => {
  const trocar = sistema(false)
  initializeTheme()
  expect(document.documentElement.classList.contains('dark')).toBe(false)
  trocar(true)
  expect(document.documentElement.classList.contains('dark')).toBe(true)
})

it('com escolha salva, o sistema não manda', () => {
  localStorage.setItem('erpnovo.ui.theme', 'light')
  const trocar = sistema(false)
  initializeTheme()
  trocar(true)
  expect(document.documentElement.classList.contains('dark')).toBe(false)
})
