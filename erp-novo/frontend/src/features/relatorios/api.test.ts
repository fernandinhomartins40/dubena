import { expect, it } from 'vitest'
import { relatoriosVisiveis } from './api'

const slugs = (negadas: string[]) => relatoriosVisiveis((p) => !negadas.includes(p)).map((r) => r.slug)

/** Decisão do dono 22/11: comissões é remuneração de todo o quadro. */
it('esconde comissões de quem não tem colaborador.remuneracao.view', () => {
  expect(slugs(['colaborador.remuneracao.view'])).not.toContain('comissoes')
  // Os demais continuam: só comissões depende da chave de remuneração.
  expect(slugs(['colaborador.remuneracao.view'])).toContain('vendas')
})

it('mostra comissões com a concessão', () => {
  expect(slugs([])).toContain('comissoes')
})
