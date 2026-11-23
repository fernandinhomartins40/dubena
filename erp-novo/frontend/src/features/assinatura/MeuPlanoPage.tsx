import { CheckCircle2, CircleSlash } from 'lucide-react'
import { AsyncState, Badge, Card, CardContent, CardHeader, CardTitle, PageHeader } from '@/components/ui'
import { MinhasFaturas } from './MinhasFaturas'
import { useMeuPlano } from './useMeuPlano'

export interface MeuPlano {
  assinatura: null | {
    status: 'trial' | 'ativa' | 'em_atraso' | 'suspensa' | 'cancelada'
    situacao: string
    vigente: boolean
    somente_leitura: boolean
    vencimento: string | null
    carencia_ate: string | null
    plano: { slug: string; nome: string; preco_mensal: number } | null
  }
  catalogo: { chave: string; descricao: string; habilitado: boolean }[]
}

const VARIANTE = { trial: 'warning', ativa: 'success', em_atraso: 'warning', suspensa: 'destructive', cancelada: 'secondary' } as const

const data = (iso: string | null) => (iso ? new Date(`${iso}T12:00:00`).toLocaleDateString('pt-BR') : null)

/** O que a revenda precisa saber sobre a situação, em uma frase — e o que fazer. */
function aviso(a: NonNullable<MeuPlano['assinatura']>): string | null {
  if (a.status === 'trial') return a.vigente ? `Período de teste até ${data(a.vencimento) ?? 'sem data definida'}.` : 'O período de teste terminou. Contrate o plano com a plataforma para continuar.'
  if (a.status === 'em_atraso') return `Pagamento em atraso. Tudo continua funcionando até ${data(a.carencia_ate) ?? 'o fim da carência'}; depois o sistema fica só para consulta. Regularize com a plataforma.`
  if (a.status === 'suspensa') return 'Assinatura suspensa: o sistema está em modo de consulta. Notas fiscais já iniciadas continuam podendo ser concluídas. Regularize com a plataforma.'
  if (a.status === 'cancelada') return 'Assinatura cancelada — somente leitura. Você pode consultar e exportar os seus dados, mas não criar nem alterar nada. Notas fiscais já iniciadas continuam podendo ser concluídas. Para voltar a operar, contrate um plano com a plataforma.'
  return null
}

/**
 * PIE P2-A-05 (parte 4) — "Meu plano". A revenda não via o próprio plano: o
 * primeiro sinal de pendência era um 402 no meio da operação.
 */
export function MeuPlanoPage() {
  const query = useMeuPlano()
  const a = query.data?.assinatura

  return <div>
    <PageHeader title="Meu plano" subtitle="O que a sua revenda contratou e a situação da assinatura." />
    <AsyncState loading={query.isLoading} error={query.error} onRetry={() => { void query.refetch() }}>
      <div className="grid gap-4 lg:grid-cols-2">
        <Card>
          <CardHeader><CardTitle>Assinatura</CardTitle></CardHeader>
          <CardContent className="space-y-3 text-sm">
            {!a && <p>A revenda não tem plano contratado. Procure o suporte da plataforma.</p>}
            {a && <>
              <p className="flex flex-wrap items-center gap-2">
                <span className="text-lg font-semibold">{a.plano?.nome ?? 'Plano'}</span>
                <Badge variant={VARIANTE[a.status]}>{a.situacao}</Badge>
              </p>
              {a.vencimento && <p><span className="text-muted-foreground">Vencimento: </span>{data(a.vencimento)}</p>}
              {aviso(a) && <p role="status" className="rounded-lg border p-3">{aviso(a)}</p>}
            </>}
          </CardContent>
        </Card>
        <Card>
          <CardHeader><CardTitle>Recursos</CardTitle></CardHeader>
          <CardContent>
            <ul className="divide-y text-sm">
              {query.data?.catalogo.map((r) => <li key={r.chave} className="flex items-center gap-2 py-2">
                {r.habilitado
                  ? <CheckCircle2 size={16} className="shrink-0 text-success" aria-hidden="true" />
                  : <CircleSlash size={16} className="shrink-0 text-muted-foreground" aria-hidden="true" />}
                <span className={r.habilitado ? '' : 'text-muted-foreground'}>{r.descricao}</span>
                <span className="sr-only">{r.habilitado ? '(incluído)' : '(fora do plano)'}</span>
              </li>)}
            </ul>
          </CardContent>
        </Card>
      </div>
      <div className="mt-4"><MinhasFaturas /></div>
    </AsyncState>
  </div>
}
