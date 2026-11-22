import { useQuery } from '@tanstack/react-query'
import { Copy } from 'lucide-react'
import { api } from '@/lib/api'
import { brl, data } from '@/lib/format'
import { AsyncState, Badge, Button, Card, CardContent, CardHeader, CardTitle, toast } from '@/components/ui'

export interface MinhaFatura {
  id: number
  competencia: string
  valor: number
  vencimento: string
  situacao: 'aberta' | 'paga' | 'cancelada'
  vencida: boolean
  paga_em: string | null
  copia_e_cola: string | null
}

function situacao(f: MinhaFatura) {
  if (f.situacao === 'paga') return <Badge variant="success">Paga</Badge>
  if (f.situacao === 'cancelada') return <Badge variant="secondary">Cancelada</Badge>
  return f.vencida ? <Badge variant="destructive">Vencida</Badge> : <Badge variant="warning">Em aberto</Badge>
}

/**
 * PIE P2-A-05 (parte 3) — "Minhas faturas": o que a plataforma cobra da
 * revenda, com o PIX copia-e-cola da que está em aberto. A rota é `livre` na
 * licença: a revenda suspensa precisa achar aqui o que pagar.
 */
export function MinhasFaturas() {
  const query = useQuery<MinhaFatura[]>({
    queryKey: ['meu-plano', 'faturas'],
    queryFn: async () => (await api.get<{ data: MinhaFatura[] }>('/assinatura/faturas')).data.data,
  })

  async function copiar(codigo: string) {
    try {
      await navigator.clipboard.writeText(codigo)
      toast.success('Código PIX copiado.')
    } catch {
      toast.error('Não foi possível copiar. Selecione o código e copie manualmente.')
    }
  }

  return (
    <Card>
      <CardHeader><CardTitle>Minhas faturas</CardTitle></CardHeader>
      <CardContent>
        <AsyncState loading={query.isLoading} error={query.error} onRetry={() => { void query.refetch() }}>
          {query.data?.length === 0 && <p className="text-sm text-muted-foreground">Nenhuma fatura emitida até agora.</p>}
          <ul className="divide-y text-sm">
            {query.data?.map((f) => <li key={f.id} className="space-y-2 py-3">
              <div className="flex flex-wrap items-center gap-x-4 gap-y-1">
                <span className="font-medium tabular-nums">{f.competencia}</span>
                <span className="tabular-nums">{brl(f.valor)}</span>
                <span className="text-muted-foreground">Vence em {data(f.vencimento)}</span>
                {situacao(f)}
              </div>
              {f.copia_e_cola && <div className="flex flex-wrap items-center gap-2">
                <code className="max-w-full truncate rounded bg-muted px-2 py-1 text-xs" title={f.copia_e_cola}>{f.copia_e_cola}</code>
                <Button variant="outline" size="sm" onClick={() => { void copiar(f.copia_e_cola as string) }}><Copy size={14} /> Copiar PIX</Button>
              </div>}
            </li>)}
          </ul>
        </AsyncState>
      </CardContent>
    </Card>
  )
}
