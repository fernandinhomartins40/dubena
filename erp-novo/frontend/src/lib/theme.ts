import { useState } from 'react'
import { aplicarContrasteDaMarca } from './contraste'

const KEY = 'erpnovo.ui.theme'
const salvo = (): 'dark' | 'light' | null => {
  try { const v = localStorage.getItem(KEY); return v === 'dark' || v === 'light' ? v : null } catch { return null }
}
function aplicar(dark: boolean) {
  document.documentElement.classList.toggle('dark', dark)
  aplicarContrasteDaMarca()
}
export function initializeTheme() {
  const media = window.matchMedia?.('(prefers-color-scheme: dark)')
  const s = salvo()
  aplicar(s ? s === 'dark' : media?.matches ?? false)
  // Sem escolha salva, o tema acompanha o sistema também com a tela aberta
  // (o celular troca sozinho ao anoitecer). Escolha feita no botão manda.
  media?.addEventListener?.('change', (e) => { if (!salvo()) aplicar(e.matches) })
}
export function useTheme() {
  const [dark, setDark] = useState(() => document.documentElement.classList.contains('dark'))
  function toggleDark() {
    // Lê a classe, não o estado: o sistema pode ter trocado o tema depois do render.
    const next = !document.documentElement.classList.contains('dark')
    aplicar(next)
    try { localStorage.setItem(KEY, next ? 'dark' : 'light') } catch { /* preferência em memória */ }
    setDark(next)
  }
  return { dark, toggleDark }
}
