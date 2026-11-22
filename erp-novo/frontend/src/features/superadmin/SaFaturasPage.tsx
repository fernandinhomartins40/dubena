import { useState } from 'react'
import { Receipt } from 'lucide-react'
import {
  type Column, Badge, Field, Input, ResourceList,
  Select, SelectTrigger, SelectValue, SelectContent, SelectItem,
} from '@/components/ui'
import { brl, data, dataHora } from '@/lib/format'
import { useSaFaturas, type SaFatura } from './api'

/** Situação da fatura; "vencida" é aberta com vencimento passado (o job põe a assinatura em atraso). */
export function situacaoFatura(f: Pick<SaFatura, 'situacao' | 'vencida'>) {
  if (f.situacao === 'paga') return <Badge variant="success">Paga</Badge>
  if (f.situacao === 'cancelada') return <Badge variant="secondary">Cancelada</Badge>
  return f.vencida ? <Badge variant="destructive">Vencida</Badge> : <Badge variant="warning">Aberta</Badge>
}

/**
 * PIE P2-A-05 (parte 3) — faturas da plataforma às revendas. Só do dono
 * (`plataforma.papel:dono`). A emissão é o job mensal `saas:fatura:emitir`, e a
 * baixa vem do retorno do PSP: aqui é consulta.
 */
export function SaFaturasPage() {
  const [competencia, setCompetencia] = useState('')
  const [situacao, setSituacao] = useState('todas')
  const { data: linhas, isLoading } = useSaFaturas({
    competencia: /^\d{4}-\d{2}$/.test(competencia) ? competencia : undefined,
    situacao: situacao === 'todas' ? undefined : situacao,
  })

  const columns: Column<SaFatura>[] = [
    { key: 'competencia', header: 'Competência', cell: (v) => <span className="tabular-nums">{v.competencia}</span> },
    { key: 'empresa', header: 'Revenda', cell: (v) => v.empresa ?? (v.empresa_id ? `#${v.empresa_id}` : '—') },
    { key: 'plano', header: 'Plano', cell: (v) => v.plano ?? '—' },
    { key: 'valor', header: 'Valor', align: 'right', cell: (v) => <span className="tabular-nums">{brl(v.valor)}</span> },
    { key: 'vencimento', header: 'Vencimento', cell: (v) => <span className="tabular-nums">{data(v.vencimento)}</span> },
    { key: 'situacao', header: 'Situação', cell: (v) => situacaoFatura(v) },
    { key: 'paga_em', header: 'Paga em', cell: (v) => (v.paga_em ? <span className="tabular-nums text-sm">{dataHora(v.paga_em)}</span> : '—') },
  ]

  return (
    <ResourceList
      title="Faturas"
      subtitle="Cobrança mensal da plataforma às revendas (valor do plano; baixa pelo retorno do PSP)"
      filtros={
        <div className="flex flex-wrap items-end gap-3">
          <Field label="Competência" hint="AAAA-MM">
            <Input value={competencia} onChange={(e) => setCompetencia(e.target.value)} placeholder="2026-12" inputMode="numeric" maxLength={7} />
          </Field>
          <Field label="Situação">
            <Select value={situacao} onValueChange={setSituacao}>
              <SelectTrigger><SelectValue /></SelectTrigger>
              <SelectContent>
                <SelectItem value="todas">Todas</SelectItem>
                <SelectItem value="aberta">Abertas</SelectItem>
                <SelectItem value="paga">Pagas</SelectItem>
                <SelectItem value="cancelada">Canceladas</SelectItem>
              </SelectContent>
            </Select>
          </Field>
        </div>
      }
      columns={columns}
      rows={linhas}
      loading={isLoading}
      rowKey={(v) => v.id}
      emptyIcon={<Receipt />}
      emptyTitle="Nenhuma fatura"
      emptyDescription="As faturas aparecem aqui depois do job mensal de faturamento."
    />
  )
}
