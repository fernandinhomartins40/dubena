/**
 * Contraste da cor da marca (decisão 10 do dono, 21/11).
 *
 * A cor da marca é da revenda e NÃO muda: o que se calcula é a cor do texto que
 * vai sobre ela (e a do texto na cor da marca sobre o fundo claro/escuro), pela
 * luminância relativa do WCAG 2.x, até atingir 4,5:1 (AA, texto normal).
 * Nada aqui conhece o laranja da Dubena: entra a cor que o tema tiver.
 *
 * Cores aceitas: `#rrggbb` ou o triplo HSL dos tokens (`"23 100% 50%"`).
 * As derivadas saem como triplo HSL, que é o formato dos tokens do tema.
 */

type Rgb = [number, number, number] // 0..1
type Hsl = [number, number, number] // graus, %, %

export const AA = 4.5

function hslParaRgb([h, s, l]: Hsl): Rgb {
  const S = s / 100, L = l / 100
  const k = (n: number) => (n + h / 30) % 12
  const a = S * Math.min(L, 1 - L)
  const f = (n: number) => L - a * Math.max(-1, Math.min(k(n) - 3, 9 - k(n), 1))
  return [f(0), f(8), f(4)]
}

function rgbParaHsl([r, g, b]: Rgb): Hsl {
  const max = Math.max(r, g, b), min = Math.min(r, g, b), l = (max + min) / 2
  if (max === min) return [0, 0, l * 100]
  const d = max - min
  const s = l > 0.5 ? d / (2 - max - min) : d / (max + min)
  const h = max === r ? (g - b) / d + (g < b ? 6 : 0) : max === g ? (b - r) / d + 2 : (r - g) / d + 4
  return [h * 60, s * 100, l * 100]
}

function ler(cor: string): Rgb {
  const c = cor.trim()
  const hex = /^#([0-9a-f]{6})$/i.exec(c)
  if (hex) return [0, 2, 4].map((i) => parseInt(hex[1].slice(i, i + 2), 16) / 255) as Rgb
  const hsl = /^(-?[\d.]+)(?:deg)?\s+([\d.]+)%\s+([\d.]+)%$/.exec(c)
  if (hsl) return hslParaRgb([Number(hsl[1]), Number(hsl[2]), Number(hsl[3])])
  throw new Error(`Cor não reconhecida: ${cor}`)
}

const triplo = ([h, s, l]: Hsl) => `${Math.round(h)} ${Math.round(s)}% ${Math.round(l)}%`
const hex = (rgb: Rgb) => '#' + rgb.map((v) => Math.round(v * 255).toString(16).padStart(2, '0')).join('')

/** Luminância relativa (WCAG 2.x). */
export function luminancia(cor: string): number {
  const lin = (v: number) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
  const [r, g, b] = ler(cor).map(lin)
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** Razão de contraste, de 1 a 21. */
export function contraste(a: string, b: string): number {
  const [x, y] = [luminancia(a), luminancia(b)].sort((m, n) => n - m)
  return (x + 0.05) / (y + 0.05)
}

/** `topo` com opacidade `alfa` sobre `base` (o `bg-primary/15` do Tailwind). */
export function misturar(topo: string, base: string, alfa: number): string {
  const t = ler(topo), b = ler(base)
  return hex(t.map((v, i) => v * alfa + b[i] * (1 - alfa)) as Rgb)
}

/**
 * O tom MAIS PRÓXIMO de `cor` (mesmo matiz e saturação) com `minimo` de
 * contraste sobre `fundo`: escurece sobre fundo claro, clareia sobre escuro.
 * Sempre termina: no extremo (preto ou branco) o lado escolhido já passa de
 * 4,58:1, porque é o que mais contrasta com o fundo.
 */
export function tomLegivel(cor: string, fundo: string, minimo = AA): string {
  const [h, s, l0] = rgbParaHsl(ler(cor))
  const passo = contraste('#000000', fundo) >= contraste('#ffffff', fundo) ? -1 : 1
  for (let l = Math.round(l0); l >= 0 && l <= 100; l += passo) {
    const t = triplo([h, s, l])
    if (contraste(t, fundo) >= minimo) return t
  }
  return passo < 0 ? '0 0% 0%' : '0 0% 100%'
}

/** Texto sobre a cor da marca: branco se passa; senão o tom escuro da própria marca. */
export function textoSobre(fundo: string, minimo = AA): string {
  return contraste('#ffffff', fundo) >= minimo ? '0 0% 100%' : tomLegivel(fundo, fundo, minimo)
}

/**
 * Recalcula, a partir do `--primary` que o tema tiver agora, o texto sobre a
 * marca (`--primary-foreground`) e a marca como texto (`--primary-texto`).
 * Roda no início e a cada troca de tema, porque claro e escuro têm marca e
 * fundo diferentes. Sem a folha de estilo (teste, carga inicial) não faz nada,
 * e valem os valores do `index.css`.
 */
export function aplicarContrasteDaMarca(raiz: HTMLElement = document.documentElement): void {
  raiz.style.removeProperty('--primary-foreground')
  raiz.style.removeProperty('--primary-texto')
  const css = getComputedStyle(raiz)
  const marca = css.getPropertyValue('--primary').trim()
  const fundo = css.getPropertyValue('--background').trim()
  const cartao = css.getPropertyValue('--card').trim() || fundo
  if (!marca || !fundo) return
  try {
    raiz.style.setProperty('--primary-foreground', textoSobre(marca))
    // Contra o pior caso das superfícies: a faixa `bg-primary/15` do badge e
    // do cartão de atenção, sobre o fundo E sobre o cartão. No escuro o cartão
    // é mais claro que o fundo, e medir só o fundo deixava o badge de uma marca
    // roxa em 4,46:1 dentro de um cartão (axe, D3). O segundo passo parte do
    // primeiro e anda no mesmo sentido, então passa nas duas superfícies.
    const t = tomLegivel(marca, misturar(marca, fundo, 0.15))
    raiz.style.setProperty('--primary-texto', tomLegivel(t, misturar(marca, cartao, 0.15)))
  } catch { /* token em formato inesperado: ficam os valores do CSS */ }
}

/** Tokens que vestem a cor da marca (o `--ring` e o item ativo do menu também). */
const TOKENS_DA_MARCA = ['--primary', '--ring', '--sidebar-accent']

/**
 * Cor da marca da revenda (`tenant.cor_marca` do /me; C5 pendência 3). Grava a
 * cor nos tokens ANTES de recalcular o contraste, que lê o `--primary` em vigor.
 * Nulo ou fora de `#rrggbb` = volta à cor padrão da plataforma (a do CSS).
 * Inline na raiz vale para os dois temas: a revenda tem uma cor só.
 */
export function aplicarCorDaMarca(cor: string | null | undefined, raiz: HTMLElement = document.documentElement): void {
  const valida = cor && /^#[0-9a-f]{6}$/i.test(cor) ? triplo(rgbParaHsl(ler(cor))) : null
  for (const t of TOKENS_DA_MARCA) {
    if (valida) raiz.style.setProperty(t, valida)
    else raiz.style.removeProperty(t)
  }
  aplicarContrasteDaMarca(raiz)
}
