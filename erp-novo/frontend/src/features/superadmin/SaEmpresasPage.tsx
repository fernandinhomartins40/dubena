import { useState } from 'react'
import { Building2, CreditCard, SlidersHorizontal, Ban, CheckCircle2, AlertTriangle, Plus, Copy, MailPlus } from 'lucide-react'
import {
  Button, Badge, type Column, Field, Input, Switch, Select, SelectTrigger, SelectValue, SelectContent, SelectItem,
  ResourceList, FormDialog, SearchBar, AsyncState, StatCard, toast,
} from '@/components/ui'
import {
  useSaEmpresas, useSaEmpresaAcoes, useSaPlanos, useSaRecursos, useSaOverride,
  useSaLimites, useSaLimiteOverride, useSaProvisionarRevenda, useSaReemitirConvite, linkDoConvite,
  ehDono, type SaEmpresa, type SaRevendaCriada,
} from './api'
import { useSaAuth } from './auth'

const STATUS_LABEL: Record<string, string> = {
  trial: 'Trial', ativa: 'Ativa', em_atraso: 'Em atraso', suspensa: 'Suspensa', cancelada: 'Cancelada',
}
function statusBadge(s: string | null) {
  if (!s) return <Badge variant="secondary">Sem assinatura</Badge>
  if (s === 'ativa' || s === 'trial') return <Badge variant="success">{STATUS_LABEL[s]}</Badge>
  // PIE P2-A-05: atraso tem carência (tudo funciona); suspensa é só consulta.
  if (s === 'em_atraso') return <Badge variant="warning">{STATUS_LABEL[s]}</Badge>
  if (s === 'suspensa') return <Badge variant="destructive">{STATUS_LABEL[s]}</Badge>
  return <Badge variant="secondary">{STATUS_LABEL[s] ?? s}</Badge>
}

/** Empresas (cross-tenant) — P4: busca, suspender/reativar, assinatura, overrides. */
export function SaEmpresasPage() {
  const [q, setQ] = useState('')
  const { data, isLoading } = useSaEmpresas(q || undefined)
  // PIE decisão 9: o suporte vê e suspende/reativa; o resto é do dono (o
  // backend barra por rota — aqui só não se oferece o que daria 403).
  const dono = ehDono(useSaAuth().admin)

  const [assinaturaDe, setAssinaturaDe] = useState<SaEmpresa | null>(null)
  const [recursosDe, setRecursosDe] = useState<SaEmpresa | null>(null)
  const [acesso, setAcesso] = useState<{ empresa: SaEmpresa; acao: 'suspender' | 'reativar' } | null>(null)
  const [novaRevenda, setNovaRevenda] = useState(false)
  const [conviteDe, setConviteDe] = useState<SaEmpresa | null>(null)

  const todas = data ?? []
  const ativas = todas.filter((e) => e.ativo).length
  const inadimplentes = todas.filter((e) => e.status_assinatura === 'em_atraso' || e.status_assinatura === 'suspensa').length

  const columns: Column<SaEmpresa>[] = [
    {
      key: 'empresa', header: 'Empresa',
      cell: (v) => (
        <div>
          <div className="font-medium">{v.nome_fantasia || v.razao_social}</div>
          <div className="text-xs text-muted-foreground">{v.cnpj ?? '—'}{v.grupo ? ` · ${v.grupo}` : ''}</div>
        </div>
      ),
    },
    { key: 'plano', header: 'Plano', cell: (v) => v.plano ? <Badge variant="outline">{v.plano}</Badge> : <span className="text-muted-foreground">—</span> },
    {
      key: 'status', header: 'Assinatura',
      cell: (v) => (
        <div className="flex flex-wrap items-center gap-1">
          {statusBadge(v.status_assinatura)}
          {/* B1: contrato por empresa que a migração não unificou; definir o plano da rede o substitui. */}
          {v.assinatura_divergente && <Badge variant="warning" title="Contratos diferentes entre as empresas do tenant: defina o plano da rede em Assinatura.">Aguardando plano da rede</Badge>}
        </div>
      ),
    },
    { key: 'ativo', header: 'Acesso', cell: (v) => v.ativo ? <Badge variant="success">Ativa</Badge> : <Badge variant="destructive">Suspensa</Badge> },
    {
      key: 'acoes', header: '', align: 'right',
      cell: (v) => (
        <div className="flex items-center justify-end gap-1">
          {dono && <Button variant="ghost" size="icon" aria-label="Assinatura" onClick={() => setAssinaturaDe(v)}><CreditCard size={15} /></Button>}
          {dono && <Button variant="ghost" size="icon" aria-label="Recursos" onClick={() => setRecursosDe(v)}><SlidersHorizontal size={15} /></Button>}
          {dono && <Button variant="ghost" size="icon" aria-label="Novo convite do dono" onClick={() => setConviteDe(v)}><MailPlus size={15} /></Button>}
          {v.ativo ? (
            <Button variant="ghost" size="icon" aria-label="Suspender" onClick={() => setAcesso({ empresa: v, acao: 'suspender' })}><Ban size={15} /></Button>
          ) : (
            <Button variant="ghost" size="icon" aria-label="Reativar" onClick={() => setAcesso({ empresa: v, acao: 'reativar' })}><CheckCircle2 size={15} /></Button>
          )}
        </div>
      ),
    },
  ]

  return (
    <>
      <div className="mb-4 grid grid-cols-3 gap-4">
        <StatCard titulo="Total" valor={todas.length} icon={Building2} accent="primary" />
        <StatCard titulo="Ativas" valor={ativas} icon={CheckCircle2} accent="success" />
        <StatCard titulo="Inadimplentes" valor={inadimplentes} icon={AlertTriangle} accent="destructive" />
      </div>

      <ResourceList
        title="Empresas"
        subtitle="Todas as empresas da plataforma (acesso cross-tenant, auditado)"
        action={dono ? <Button onClick={() => setNovaRevenda(true)}><Plus /> Nova revenda</Button> : undefined}
        filtros={<SearchBar value={q} onChange={setQ} onSearch={() => { /* a query refaz ao mudar q */ }} placeholder="Buscar por razão social, fantasia ou CNPJ…" />}
        columns={columns}
        rows={data}
        loading={isLoading}
        rowKey={(v) => v.id}
        emptyIcon={<Building2 />}
        emptyTitle="Nenhuma empresa"
        emptyDescription="Nenhuma empresa corresponde à busca."
      />

      {novaRevenda && <NovaRevendaDialog onClose={() => setNovaRevenda(false)} />}
      {assinaturaDe && (
        <AssinaturaDialog empresa={assinaturaDe} onClose={() => setAssinaturaDe(null)} />
      )}
      {recursosDe && (
        <RecursosDialog empresa={recursosDe} onClose={() => setRecursosDe(null)} />
      )}
      {acesso && <AcessoDialog {...acesso} onClose={() => setAcesso(null)} />}
      {conviteDe && <ConviteDialog empresa={conviteDe} onClose={() => setConviteDe(null)} />}
    </>
  )
}

/**
 * Suspender/reativar com MOTIVO (PIE decisão 9): o suporte pode fazer as duas,
 * e o porquê fica na trilha da plataforma para o dono conferir.
 */
export function AcessoDialog({ empresa, acao, onClose }: { empresa: SaEmpresa; acao: 'suspender' | 'reativar'; onClose: () => void }) {
  const acoes = useSaEmpresaAcoes()
  const [motivo, setMotivo] = useState('')
  const mut = acao === 'suspender' ? acoes.suspender : acoes.reativar
  const nome = empresa.nome_fantasia || empresa.razao_social
  return (
    <FormDialog
      open
      onOpenChange={(v) => !v && onClose()}
      title={acao === 'suspender' ? `Suspender ${nome}?` : `Reativar ${nome}?`}
      description={acao === 'suspender'
        ? 'O acesso de todos os usuários desta empresa será bloqueado imediatamente. A ação é auditada e pode ser revertida com Reativar.'
        : 'O acesso dos usuários desta empresa volta imediatamente. A ação é auditada.'}
      confirmLabel={acao === 'suspender' ? 'Suspender empresa' : 'Reativar empresa'}
      loading={mut.isPending}
      confirmDisabled={motivo.trim().length < 3}
      dirty={motivo !== ''}
      onConfirm={async () => {
        await mut.mutateAsync({ id: empresa.id, motivo: motivo.trim() })
        toast.success(acao === 'suspender' ? 'Empresa suspensa.' : 'Empresa reativada.')
        onClose()
      }}
    >
      <Field label="Motivo" required hint="Obrigatório. Fica registrado na auditoria da plataforma.">
        <Input value={motivo} onChange={(e) => setMotivo(e.target.value)} maxLength={500} autoFocus />
      </Field>
    </FormDialog>
  )
}

/**
 * PIE P2-A-01 — cria a revenda (tenant, empresa, dono, catálogo e assinatura)
 * numa chamada só. Depois de criada, o diálogo troca o formulário pelo link de
 * convite do dono: ele só existe nesta resposta (o banco guarda o hash), então
 * fechar sem copiar obriga a gerar outro.
 */
export function NovaRevendaDialog({ onClose }: { onClose: () => void }) {
  const { data: planos } = useSaPlanos()
  const provisionar = useSaProvisionarRevenda()
  const [form, setForm] = useState({ razao_social: '', nome_fantasia: '', cnpj: '', dono_nome: '', dono_email: '', plano_id: '', trial_dias: '14' })
  const [erros, setErros] = useState<Record<string, string>>({})
  const [criada, setCriada] = useState<SaRevendaCriada | null>(null)
  const set = (k: keyof typeof form) => (v: string) => setForm((f) => ({ ...f, [k]: v }))
  const vendaveis = (planos?.planos ?? []).filter((p) => p.ativo && !p.transitorio)

  async function salvar() {
    setErros({})
    try {
      setCriada(await provisionar.mutateAsync({
        razao_social: form.razao_social, nome_fantasia: form.nome_fantasia || null, cnpj: form.cnpj || null,
        dono_nome: form.dono_nome, dono_email: form.dono_email,
        // Sem plano escolhido o backend usa o padrão configurado (e recusa se ele não existir).
        plano_id: form.plano_id ? Number(form.plano_id) : null,
        trial_dias: form.trial_dias === '' ? null : Number(form.trial_dias),
      }))
    } catch (e: any) {
      const d = e?.response?.data
      setErros(Object.fromEntries(Object.entries(d?.errors ?? {}).map(([k, v]) => [k, (v as string[])[0]])))
      toast.error(d?.message ?? 'Erro ao criar a revenda.')
    }
  }

  if (criada) {
    return (
      <FormDialog open onOpenChange={(v) => !v && onClose()} title="Revenda criada" confirmLabel="Fechar" onConfirm={onClose} widthClass="max-w-2xl">
        <p className="text-sm">
          Plano <strong>{criada.plano}</strong> ({criada.status_assinatura}{criada.trial_ate ? ` até ${new Date(`${criada.trial_ate}T12:00:00`).toLocaleDateString('pt-BR')}` : ''}).
          O dono <strong>{criada.dono.email}</strong> define a própria senha por este link:
        </p>
        <ConviteLink dono={criada.dono} convite={criada.convite} />
      </FormDialog>
    )
  }

  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title="Nova revenda"
      description="Cria a conta, a empresa, o acesso do dono, os papéis padrão, o plano de contas, o catálogo inicial (preços zerados) e a assinatura. Tudo ou nada."
      confirmLabel="Criar revenda" loading={provisionar.isPending} onConfirm={salvar} widthClass="max-w-2xl"
      confirmDisabled={!form.razao_social.trim() || !form.dono_nome.trim() || !form.dono_email.trim()}
    >
      <div className="grid gap-3 sm:grid-cols-2">
        <Field label="Razão social" required error={erros.razao_social}><Input value={form.razao_social} onChange={(e) => set('razao_social')(e.target.value)} /></Field>
        <Field label="Nome fantasia" error={erros.nome_fantasia}><Input value={form.nome_fantasia} onChange={(e) => set('nome_fantasia')(e.target.value)} /></Field>
        <Field label="CNPJ" error={erros.cnpj}><Input value={form.cnpj} inputMode="numeric" onChange={(e) => set('cnpj')(e.target.value)} /></Field>
        <Field label="Plano" error={erros.plano_id} hint="Vazio = plano padrão da plataforma">
          <Select value={form.plano_id} onValueChange={set('plano_id')}>
            <SelectTrigger><SelectValue placeholder="Plano padrão" /></SelectTrigger>
            <SelectContent>{vendaveis.map((p) => <SelectItem key={p.id} value={String(p.id)}>{p.nome}</SelectItem>)}</SelectContent>
          </Select>
        </Field>
        <Field label="Dias de trial" error={erros.trial_dias} hint="0 = assinatura já ativa"><Input type="number" min={0} max={365} value={form.trial_dias} onChange={(e) => set('trial_dias')(e.target.value)} /></Field>
        <div />
        <Field label="Nome do dono" required error={erros.dono_nome}><Input value={form.dono_nome} onChange={(e) => set('dono_nome')(e.target.value)} /></Field>
        <Field label="E-mail do dono" required error={erros.dono_email}><Input type="email" value={form.dono_email} onChange={(e) => set('dono_email')(e.target.value)} /></Field>
      </div>
    </FormDialog>
  )
}

/** Link do convite do dono — aparece uma vez só (o banco guarda o hash). */
function ConviteLink({ dono, convite }: Pick<SaRevendaCriada, 'dono' | 'convite'>) {
  const link = linkDoConvite({ email: dono.email, token: convite.token })
  return (
    <>
      <div role="alert" className="my-3 rounded-lg border border-amber-500/40 bg-amber-500/5 p-3 text-sm">
        Copie agora: o link aparece <strong>só uma vez</strong> e vale até {new Date(convite.expira_em).toLocaleString('pt-BR')}.
        Envie apenas ao dono da revenda — quem abrir o link define a senha dele.
      </div>
      <div className="flex gap-2">
        <Input readOnly value={link} aria-label="Link de convite do dono" onFocus={(e) => e.currentTarget.select()} />
        <Button variant="outline" onClick={() => { void navigator.clipboard?.writeText(link).then(() => toast.success('Link copiado.')) }}><Copy /> Copiar</Button>
      </div>
    </>
  )
}

/**
 * Convite novo do dono (link perdido ou vencido). Pergunta antes: o link
 * anterior morre, e quem abrir o novo define a senha do dono.
 */
export function ConviteDialog({ empresa, onClose }: { empresa: SaEmpresa; onClose: () => void }) {
  const reemitir = useSaReemitirConvite()
  const nome = empresa.nome_fantasia || empresa.razao_social
  if (reemitir.data) {
    return (
      <FormDialog open onOpenChange={(v) => !v && onClose()} title={`Convite — ${nome}`} confirmLabel="Fechar" onConfirm={onClose} widthClass="max-w-2xl">
        <p className="text-sm">O dono <strong>{reemitir.data.dono.email}</strong> define a senha por este link:</p>
        <ConviteLink {...reemitir.data} />
      </FormDialog>
    )
  }
  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title={`Novo convite do dono — ${nome}?`}
      description="Gera um link novo para o dono definir a senha. O link anterior deixa de valer. A ação é auditada."
      confirmLabel="Gerar convite" loading={reemitir.isPending}
      onConfirm={async () => {
        try { await reemitir.mutateAsync(empresa.id) } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Não foi possível gerar o convite.') }
      }}
    >{null}</FormDialog>
  )
}

/** Define plano + status da assinatura de uma empresa. */
function AssinaturaDialog({ empresa, onClose }: { empresa: SaEmpresa; onClose: () => void }) {
  const { data: planos } = useSaPlanos()
  const { definirAssinatura } = useSaEmpresaAcoes()
  const [planoId, setPlanoId] = useState<string>('')
  const [status, setStatus] = useState<string>(empresa.status_assinatura ?? 'ativa')

  async function salvar() {
    if (!planoId) { toast.error('Escolha um plano.'); return }
    try {
      await definirAssinatura.mutateAsync({ id: empresa.id, plano_id: Number(planoId), status })
      toast.success('Assinatura definida.'); onClose()
    } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Erro ao definir assinatura.') }
  }

  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title={`Assinatura — ${empresa.nome_fantasia || empresa.razao_social}`}
      description="Define o plano e o status da assinatura desta empresa."
      confirmLabel="Definir assinatura"
      loading={definirAssinatura.isPending}
      onConfirm={salvar}
    >
      <Field label="Plano" required>
        <Select value={planoId} onValueChange={setPlanoId}>
          <SelectTrigger><SelectValue placeholder="Selecione um plano" /></SelectTrigger>
          <SelectContent>
            {/* Plano de transição (F2-04) fora da lista: o backend o recusa,
                e oferecer o que será recusado só produz um erro evitável.
                Quem JÁ está nele continua — a restrição é sobre entrar. */}
            {(planos?.planos ?? []).filter((p) => !p.transitorio || String(p.id) === planoId).map((p) => (
              <SelectItem key={p.id} value={String(p.id)}>
                {p.nome}{p.transitorio ? ' (transição)' : ''}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </Field>
      <Field label="Status">
        <Select value={status} onValueChange={setStatus}>
          <SelectTrigger><SelectValue /></SelectTrigger>
          <SelectContent>
            {/* Só os destinos que a máquina de estados aceita (vêm do backend):
                oferecer os demais só produzia um 422 evitável. */}
            {(empresa.destinos_assinatura ?? Object.keys(STATUS_LABEL)).map((k) => <SelectItem key={k} value={k}>{STATUS_LABEL[k] ?? k}</SelectItem>)}
          </SelectContent>
        </Select>
      </Field>
    </FormDialog>
  )
}

/**
 * Recursos e limites EFETIVOS da empresa, com override auditado.
 *
 * Sobrepor o plano contratado é exceção comercial, então `motivo` é obrigatório
 * e o prazo é oferecido em destaque: cortesia sem validade vira permanente por
 * esquecimento. O diálogo pergunta ANTES de aplicar — o switch sozinho aplicaria
 * uma exceção sem que ninguém registrasse por quê.
 */
function RecursosDialog({ empresa, onClose }: { empresa: SaEmpresa; onClose: () => void }) {
  const { data: efetivos, isLoading, error } = useSaRecursos(empresa.id)
  const { data: limitesEfetivos } = useSaLimites(empresa.id)
  const { data: planosResp } = useSaPlanos()
  const override = useSaOverride()
  const limiteOverride = useSaLimiteOverride()
  const catalogo = planosResp?.catalogo ?? []
  const catalogoLimites = planosResp?.catalogoLimites ?? []
  const ativos = new Set(efetivos ?? [])

  // Exceção pendente de justificativa. Enquanto houver uma aqui, o formulário
  // de motivo fica aberto e nada é enviado.
  const [pendente, setPendente] = useState<
    | { tipo: 'recurso'; chave: string; rotulo: string; habilitado: boolean }
    | { tipo: 'limite'; chave: string; rotulo: string; valor: number | null }
    | null
  >(null)
  const [motivo, setMotivo] = useState('')
  const [expiraEm, setExpiraEm] = useState('')
  const [rascunhoLimite, setRascunhoLimite] = useState<Record<string, string>>({})

  async function confirmar() {
    if (!pendente || !motivo.trim()) return
    try {
      if (pendente.tipo === 'recurso') {
        await override.set.mutateAsync({
          empresaId: empresa.id, chave: pendente.chave,
          habilitado: pendente.habilitado, motivo, expiraEm: expiraEm || null,
        })
      } else {
        await limiteOverride.set.mutateAsync({
          empresaId: empresa.id, chave: pendente.chave,
          valor: pendente.valor, motivo, expiraEm: expiraEm || null,
        })
      }
      toast.success('Override registrado.')
      setPendente(null); setMotivo(''); setExpiraEm('')
    } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Erro ao aplicar override.') }
  }

  const salvando = override.set.isPending || limiteOverride.set.isPending

  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title={`Plano da empresa — ${empresa.nome_fantasia || empresa.razao_social}`}
      description="Recursos e limites efetivos (plano + overrides). Toda exceção exige motivo e fica auditada."
      confirmLabel="Fechar"
      onConfirm={onClose}
      widthClass="max-w-2xl"
    >
      <AsyncState loading={isLoading} error={error} empty={catalogo.length === 0} emptyTitle="Catálogo de recursos indisponível">
        <p className="mb-1 text-sm font-medium">Recursos</p>
        <ul className="mb-4 divide-y divide-border">
          {catalogo.map((r) => {
            const on = ativos.has(r.chave)
            return (
              <li key={r.chave} className="flex items-center justify-between gap-3 py-2.5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{r.descricao}</p>
                  <p className="truncate text-xs text-muted-foreground">{r.chave}</p>
                </div>
                <Switch
                  checked={on} disabled={salvando}
                  onCheckedChange={(c) => setPendente({ tipo: 'recurso', chave: r.chave, rotulo: r.descricao, habilitado: c })}
                />
              </li>
            )
          })}
        </ul>

        <p className="mb-1 text-sm font-medium">Limites</p>
        <p className="mb-2 text-xs text-muted-foreground">Em branco = ilimitado. Zero bloqueia por completo.</p>
        <ul className="divide-y divide-border">
          {catalogoLimites.map((l) => {
            const efetivo = limitesEfetivos?.[l.chave]
            const rascunho = rascunhoLimite[l.chave] ?? (efetivo === null || efetivo === undefined ? '' : String(efetivo))
            return (
              <li key={l.chave} className="flex items-center justify-between gap-3 py-2.5">
                <div className="min-w-0">
                  <p className="truncate text-sm font-medium">{l.descricao}</p>
                  <p className="truncate text-xs text-muted-foreground">
                    Atual: {efetivo === null || efetivo === undefined ? 'ilimitado' : efetivo}
                  </p>
                </div>
                <div className="flex shrink-0 items-center gap-2">
                  <Input
                    type="number" min={0} placeholder="Ilimitado" className="w-28"
                    value={rascunho}
                    onChange={(e) => setRascunhoLimite((p) => ({ ...p, [l.chave]: e.target.value }))}
                  />
                  <Button
                    variant="outline" size="sm" disabled={salvando}
                    onClick={() => setPendente({
                      tipo: 'limite', chave: l.chave, rotulo: l.descricao,
                      valor: rascunho.trim() === '' ? null : Number(rascunho),
                    })}
                  >
                    Aplicar
                  </Button>
                </div>
              </li>
            )
          })}
        </ul>
      </AsyncState>

      {pendente && (
        <div className="mt-4 rounded-lg border border-amber-500/40 bg-amber-500/5 p-3">
          <p className="mb-2 text-sm font-medium">
            Sobrepor o plano — {pendente.rotulo}
          </p>
          <Field label="Motivo" required>
            <Input
              autoFocus value={motivo} onChange={(e) => setMotivo(e.target.value)}
              placeholder="ex.: cortesia comercial — chamado 4321"
            />
          </Field>
          <Field label="Expira em (deixe vazio para sem prazo)">
            <Input type="datetime-local" value={expiraEm} onChange={(e) => setExpiraEm(e.target.value)} />
          </Field>
          <div className="mt-2 flex justify-end gap-2">
            <Button variant="ghost" size="sm" onClick={() => { setPendente(null); setMotivo('') }}>Cancelar</Button>
            <Button size="sm" disabled={!motivo.trim() || salvando} onClick={confirmar}>Confirmar</Button>
          </div>
        </div>
      )}
    </FormDialog>
  )
}
