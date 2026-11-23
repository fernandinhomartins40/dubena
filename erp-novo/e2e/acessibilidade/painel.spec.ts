import { test, expect, semErroGrave } from '../support/fixtures'

/**
 * Varredura axe do painel (A3 fez à mão, rodada 4; D3 fixou como jornada).
 * Cada tela nos temas claro e escuro, pela fixture `acessibilidade`, que
 * reprova em violação critical/serious. Rota nova de peso entra nesta lista.
 */
const TELAS: [string, string][] = [
  ['inicio', ''],
  ['pedidos', 'pedidos'],
  ['clientes', 'clientes'],
  ['lancamentos', 'financeiro?tab=lancamentos'],
  ['caixa', 'financeiro?tab=caixa'],
  ['acessos', 'acessos'],
  ['produtos', 'produtos'],
  ['estoque', 'estoque'],
  ['central', 'central'],
  ['configuracoes', 'configuracoes'],
  ['configuracoes-sistema', 'configuracoes?tab=geral'],
]

for (const [nome, rota] of TELAS) {
  test(`axe — ${nome}`, async ({ page, entrar, evidencia, acessibilidade }) => {
    // Login + dois axe (claro e escuro) levam ~30 s no celular; a primeira jornada
    // da execução, com o Vite frio, passou dos 60 s padrão (D3).
    test.slow()
    await entrar('admin')
    await page.goto(rota)
    await page.waitForLoadState('networkidle')
    await acessibilidade(nome)
    semErroGrave(evidencia)
  })
}

/**
 * A3 pendência 5: no Pixel 7 o "Abrir" das tabelas tinha 16 px de altura e o
 * "Início" da trilha também. O axe não acusa (a linha é clicável e há
 * espaçamento), então é medido aqui: 24 px é o mínimo do WCAG 2.2 (2.5.8).
 */
test('alvos de toque do "Abrir" e da trilha têm 24 px no celular', async ({ page, entrar, evidencia, isMobile }) => {
  test.skip(!isMobile, 'o alvo de toque é exigência do celular')
  await entrar('admin')
  const medidos: string[] = []
  for (const rota of ['clientes', 'produtos']) {
    await page.goto(rota)
    await expect(page.getByRole('button', { name: /^Abrir / }).first()).toBeVisible()
    const alvos = page.getByRole('button', { name: /^Abrir / }).or(page.getByRole('navigation', { name: 'Você está em' }).getByRole('link'))
    for (const alvo of await alvos.all()) {
      const caixa = await alvo.boundingBox()
      if (caixa) medidos.push(`${rota} ${await alvo.getAttribute('aria-label') ?? await alvo.textContent()}: ${Math.round(caixa.height)}`)
      expect(caixa?.height ?? 0, `${rota}: ${await alvo.textContent()}`).toBeGreaterThanOrEqual(24)
    }
  }
  await test.info().attach('alvos-medidos.txt', { body: medidos.join('\n'), contentType: 'text/plain' })
  // Guardião: tem de ter medido tabela e trilha, senão o verde é vazio.
  expect(medidos.length).toBeGreaterThan(2)
  expect(medidos.some((m) => m.includes('Início'))).toBe(true)
  semErroGrave(evidencia)
})
