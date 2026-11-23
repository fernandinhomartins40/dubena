import { useState } from 'react'
import { Receipt, Copy, Ban, QrCode } from 'lucide-react'
import {
  type Column, Badge, Button, Field, Input, ResourceList, FormDialog, toast,
  Select, SelectTrigger, SelectValue, SelectContent, SelectItem,
} from '@/components/ui'
import { brl, data, dataHora } from '@/lib/format'
import { useSaFaturas, useSaFaturaAcoes, type SaFatura } from './api'

/** Situação da fatura; "vencida" é aberta com vencimento passado (o job põe a assinatura em atraso). */
export function situacaoFatura(f: Pick<SaFatura, 'situacao' | 'vencida'>) {
  if (f.situacao === 'paga') return <Badge variant="success">Paga</Badge>
  if (f.situacao === 'cancelada') return <Badge variant="secondary">Cancelada</Badge>
  return f.vencida ? <Badge variant="destructive">Vencida</Badge> : <Badge variant="warning">Aberta</Badge>
}

/**
 * PIE P2-A-05 (parte 3) — faturas da plataforma às revendas. Só do dono
 * (`plataforma.papel:dono`). A emissão é o job mensal `saas:fatura:emitir`, e a
 * baixa vem do retorno do PSP. Aqui: consulta, cancelamento da aberta (com
 * motivo) e 2ª via — a cobrança vigente, ou uma nova se a anterior venceu.
 */
export function SaFaturasPage() {
  const [cancelando, setCancelando] = useState<SaFatura | null>(null)
  const [via, setVia] = useState<SaFatura | null>(null)
  const { segundaVia } = useSaFaturaAcoes()

  async function emitirVia(f: SaFatura) {
    try {
      setVia(await segundaVia.mutateAsync(f.id))
    } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Não foi possível emitir a 2ª via.') }
  }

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
    {
      key: 'acoes', header: '', align: 'right',
      // Paga não cancela nem tem 2ª via (o backend também recusa).
      cell: (v) => v.situacao !== 'aberta' ? null : (
        <div className="flex items-center justify-end gap-1">
          <Button variant="ghost" size="icon" aria-label="2ª via" disabled={segundaVia.isPending} onClick={() => emitirVia(v)}><QrCode size={15} /></Button>
          <Button variant="ghost" size="icon" aria-label="Cancelar fatura" onClick={() => setCancelando(v)}><Ban size={15} /></Button>
        </div>
      ),
    },
  ]

  return (
    <>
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
    {cancelando && <CancelarFaturaDialog fatura={cancelando} onClose={() => setCancelando(null)} />}
    {via && (
      <FormDialog open onOpenChange={(v) => !v && setVia(null)} title={`2ª via — ${via.competencia}`} confirmLabel="Fechar" onConfirm={() => setVia(null)}
        description={via.reusada ? 'A cobrança emitida ainda vale: este é o mesmo PIX.' : 'A cobrança anterior venceu: foi emitido um PIX novo.'}>
        <div className="flex gap-2">
          <Input readOnly value={via.copia_e_cola ?? ''} aria-label="PIX copia e cola" onFocus={(e) => e.currentTarget.select()} />
          <Button variant="outline" onClick={() => { void navigator.clipboard?.writeText(via.copia_e_cola ?? '').then(() => toast.success('PIX copiado.')) }}><Copy /> Copiar</Button>
        </div>
      </FormDialog>
    )}
    </>
  )
}

/** Cancelar exige motivo: vai para a trilha da plataforma. */
export function CancelarFaturaDialog({ fatura, onClose }: { fatura: SaFatura; onClose: () => void }) {
  const { cancelar } = useSaFaturaAcoes()
  const [motivo, setMotivo] = useState('')
  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title={`Cancelar a fatura ${fatura.competencia}?`}
      description="A fatura deixa de ser cobrada. A assinatura não é reativada sozinha: se ela estiver em atraso por esta fatura, ajuste em Empresas > Assinatura."
      confirmLabel="Cancelar fatura" loading={cancelar.isPending}
      confirmDisabled={motivo.trim().length < 3} dirty={motivo !== ''}
      onConfirm={async () => {
        try {
          await cancelar.mutateAsync({ id: fatura.id, motivo: motivo.trim() })
          toast.success('Fatura cancelada.'); onClose()
        } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Não foi possível cancelar.') }
      }}
    >
      <Field label="Motivo" required hint="Obrigatório. Fica registrado na auditoria da plataforma.">
        <Input value={motivo} onChange={(e) => setMotivo(e.target.value)} maxLength={500} autoFocus />
      </Field>
    </FormDialog>
  )
}
