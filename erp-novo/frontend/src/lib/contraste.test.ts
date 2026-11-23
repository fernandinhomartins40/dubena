import { afterEach, describe, expect, it } from 'vitest'
import { aplicarContrasteDaMarca, aplicarCorDaMarca, contraste, luminancia, misturar, textoSobre, tomLegivel } from './contraste'

// Vetores conhecidos, escritos como literais (WCAG 2.x).
describe('contraste (WCAG)', () => {
  it('extremos', () => {
    expect(luminancia('#000000')).toBe(0)
    expect(luminancia('#ffffff')).toBe(1)
    expect(contraste('#ffffff', '#000000')).toBe(21)
    expect(contraste('#000000', '#ffffff')).toBe(21)
    expect(contraste('#777777', '#777777')).toBe(1)
  })

  it('branco sobre #FF6200 dá 3:1 e reprova no AA', () => {
    expect(contraste('#ffffff', '#FF6200')).toBeCloseTo(3.0, 2)
  })

  it('aceita o triplo HSL dos tokens', () => {
    // 23 100% 50% é o #FF6200 do tema.
    expect(contraste('#ffffff', '23 100% 50%')).toBeCloseTo(3.0, 1)
    expect(contraste('#767676', '#ffffff')).toBeCloseTo(4.54, 2) // o cinza AA clássico
  })

  it('mistura com opacidade', () => {
    expect(misturar('#000000', '#ffffff', 0.5)).toBe('#808080')
  })
})

describe('texto sobre a cor da marca', () => {
  const marcas = ['#FF6200', '#FFD400', '#00A86B', '#1E88E5', '#E53935', '#7B1FA2', '#000000', '#ffffff', '#808080']

  it('branco quando passa', () => {
    expect(textoSobre('#000000')).toBe('0 0% 100%')
    expect(textoSobre('#1F1F1F')).toBe('0 0% 100%')
    expect(textoSobre('#7B1FA2')).toBe('0 0% 100%')
  })

  it('no laranja da Dubena, um tom escuro do próprio laranja', () => {
    const t = textoSobre('#FF6200')
    expect(t).not.toBe('0 0% 100%')
    expect(t.startsWith('23 100% ')).toBe(true)
    expect(contraste(t, '#FF6200')).toBeGreaterThanOrEqual(4.5)
    // O valor de partida do index.css é este mesmo resultado.
    expect(textoSobre('23 100% 50%')).toBe('23 100% 15%')
  })

  it('qualquer cor de revenda sai com pelo menos 4,5:1', () => {
    for (const m of marcas) expect(contraste(textoSobre(m), m)).toBeGreaterThanOrEqual(4.5)
  })

  it('a marca como texto: escurece no claro, clareia no escuro', () => {
    for (const m of marcas) {
      expect(contraste(tomLegivel(m, '#ffffff'), '#ffffff')).toBeGreaterThanOrEqual(4.5)
      expect(contraste(tomLegivel(m, '#141414'), '#141414')).toBeGreaterThanOrEqual(4.5)
    }
    // Já passa: devolve a própria cor.
    expect(tomLegivel('0 0% 0%', '#ffffff')).toBe('0 0% 0%')
  })
})

describe('aplicarContrasteDaMarca', () => {
  afterEach(() => { document.documentElement.removeAttribute('style') })

  it('deriva os tokens do --primary que o tema tiver', () => {
    const raiz = document.documentElement
    raiz.style.setProperty('--primary', '23 100% 50%')
    raiz.style.setProperty('--background', '80 14% 96%')
    aplicarContrasteDaMarca(raiz)
    expect(raiz.style.getPropertyValue('--primary-foreground')).toBe('23 100% 15%')
    const texto = raiz.style.getPropertyValue('--primary-texto')
    expect(contraste(texto, misturar('23 100% 50%', '80 14% 96%', 0.15))).toBeGreaterThanOrEqual(4.5)

    // Outra revenda, outra cor: o resultado acompanha.
    raiz.style.setProperty('--primary', '270 68% 38%')
    aplicarContrasteDaMarca(raiz)
    expect(raiz.style.getPropertyValue('--primary-foreground')).toBe('0 0% 100%')
  })

  it('aplicarCorDaMarca grava a cor da revenda e recalcula o texto sobre ela', () => {
    const raiz = document.documentElement
    raiz.style.setProperty('--background', '80 14% 96%')
    // Amarelo-claro: branco reprova, o texto tem de virar o tom escuro dele.
    aplicarCorDaMarca('#FFD400', raiz)
    expect(raiz.style.getPropertyValue('--primary')).toBe('50 100% 50%')
    expect(raiz.style.getPropertyValue('--ring')).toBe('50 100% 50%')
    const sobre = raiz.style.getPropertyValue('--primary-foreground')
    expect(sobre).not.toBe('0 0% 100%')
    expect(contraste(sobre, '#FFD400')).toBeGreaterThanOrEqual(4.5)
    expect(contraste(raiz.style.getPropertyValue('--primary-texto'), misturar('#FFD400', '80 14% 96%', 0.15))).toBeGreaterThanOrEqual(4.5)

    // Azul-escuro: branco passa.
    aplicarCorDaMarca('#003366', raiz)
    expect(raiz.style.getPropertyValue('--primary-foreground')).toBe('0 0% 100%')

    // Sem cor (ou inválida): sai o inline e vale a cor padrão do CSS.
    aplicarCorDaMarca('red', raiz)
    expect(raiz.style.getPropertyValue('--primary')).toBe('')
    aplicarCorDaMarca(null, raiz)
    expect(raiz.style.getPropertyValue('--sidebar-accent')).toBe('')
  })

  it('no escuro, a marca como texto passa também dentro do cartão (mais claro que o fundo)', () => {
    const raiz = document.documentElement
    raiz.style.setProperty('--background', '0 0% 8%')
    raiz.style.setProperty('--card', '0 0% 11%')
    // Roxo: medido só contra o fundo, o badge no cartão dava 4,46:1 no axe.
    aplicarCorDaMarca('#7c3aed', raiz)
    const texto = raiz.style.getPropertyValue('--primary-texto')
    expect(contraste(texto, misturar('#7c3aed', '0 0% 11%', 0.15))).toBeGreaterThanOrEqual(4.5)
    expect(contraste(texto, misturar('#7c3aed', '0 0% 8%', 0.15))).toBeGreaterThanOrEqual(4.5)
  })

  it('sem tokens (sem folha de estilo) não faz nada', () => {
    aplicarContrasteDaMarca(document.documentElement)
    expect(document.documentElement.style.getPropertyValue('--primary-foreground')).toBe('')
  })
})
