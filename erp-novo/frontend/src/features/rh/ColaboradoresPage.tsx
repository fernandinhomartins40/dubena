import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import { Plus, MoreHorizontal, Pencil, Ban, RotateCcw, Users, ArrowLeft, Save, Settings } from 'lucide-react'
import {
  Button, Card, CardContent, PageHeader, Input, Badge, DataTable, type Column, EmptyState, Field, Textarea, AsyncSelect, SearchBar,
  Tabs, TabsList, TabsTrigger, TabsContent,
  DropdownMenu, DropdownMenuTrigger, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator,
  ConfirmDialog, CheckboxField, toast,
} from '@/components/ui'
import { useAuth } from '@/lib/auth'
import { useResourceForm } from '@/lib/useResourceForm'
import { useBusca } from '@/lib/useBusca'
import { data as fmtData } from '@/lib/format'
import {
  useColaboradores, useColaborador, useSalvarColaborador,
  useDesativarColaborador, useReativarColaborador,
  type Colaborador, type SituacaoColaborador,
} from './api'
import { FamiliaTab } from './tabs/FamiliaTab'
import { RecessosTab } from './tabs/RecessosTab'
import { ComissoesTab } from './tabs/ComissoesTab'
import { ExamesTab } from './tabs/ExamesTab'
import { TurnosTab } from './tabs/TurnosTab'
import { PontoTab } from './tabs/PontoTab'

export function ColaboradoresListPage() {
  const navigate = useNavigate()
  const { can } = useAuth()
  const { busca, setBusca, q, page, setPage, submit } = useBusca()
  const [situacao, setSituacao] = useState<SituacaoColaborador>('ativos')
  const { data, isLoading, isFetching } = useColaboradores(q, page, situacao)
  const desativar = useDesativarColaborador()
  const reativar = useReativarColaborador()
  const [del, setDel] = useState<Colaborador | null>(null)
  const [motivo, setMotivo] = useState('')
  const [reat, setReat] = useState<Colaborador | null>(null)

  function trocarAba(valor: string) {
    setSituacao(valor as SituacaoColaborador)
    setPage(1) // a pagina atual pode nao existir na outra aba
  }

  const columns: Column<Colaborador>[] = [
    {
      key: 'nome', header: 'Nome', cell: (c) => (
        <div className="flex items-center gap-3">
          <div className="grid size-9 place-items-center rounded-full bg-secondary text-muted-foreground shrink-0"><Users size={16} /></div>
          <div>
            <div className="font-medium flex items-center gap-2">
              {c.nome}
              {/* Desligado e desativado sao coisas diferentes: o primeiro e fato
                  trabalhista, o segundo e o cadastro fora da lista. */}
              {c.datadesligamento && <Badge variant="secondary">desligado</Badge>}
              {!c.ativo && <Badge variant="secondary">desativado</Badge>}
            </div>
            {c.cargo && <div className="text-xs text-muted-foreground">{c.cargo}</div>}
          </div>
        </div>
      ),
    },
    { key: 'cpf', header: 'CPF', cell: (c) => <span className="text-muted-foreground tabular-nums">{c.cpf || '—'}</span> },
    ...(situacao === 'ativos'
      ? [{ key: 'adm', header: 'Admissão', cell: (c: Colaborador) => fmtData(c.dataadmissao) }]
      : [{
          key: 'desativacao', header: 'Desativado em',
          cell: (c: Colaborador) => c.desativado_em ? (
            <div className="min-w-0">
              <div className="tabular-nums">{fmtData(c.desativado_em)}</div>
              <div className="text-xs text-muted-foreground truncate">
                {[c.desativado_por_nome, c.motivo_desativacao].filter(Boolean).join(' · ') || '—'}
              </div>
            </div>
          ) : <span className="text-muted-foreground">—</span>,
        }]),
    {
      key: 'acoes', header: '', align: 'right', width: 'w-16', cell: (c) => (
        <div onClick={(e) => e.stopPropagation()} className="flex justify-end">
          <DropdownMenu>
            <DropdownMenuTrigger asChild><Button variant="ghost" size="icon"><MoreHorizontal size={18} /></Button></DropdownMenuTrigger>
            <DropdownMenuContent align="end">
              {can('colaborador.edit') && <DropdownMenuItem onClick={() => navigate(`/colaboradores/${c.id}`)}><Pencil /> Editar</DropdownMenuItem>}
              {can('colaborador.delete') && (
                <>
                  <DropdownMenuSeparator />
                  {c.ativo
                    ? <DropdownMenuItem destructive onClick={() => { setDel(c); setMotivo('') }}><Ban /> Desativar</DropdownMenuItem>
                    : <DropdownMenuItem onClick={() => setReat(c)}><RotateCcw /> Reativar</DropdownMenuItem>}
                </>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      ),
    },
  ]
  return (
    <div>
      <PageHeader title="Colaboradores" subtitle={data ? `${data.meta.total} ${situacao === 'inativos' ? 'desativados' : 'colaboradores'}` : 'Carregando…'}
        action={<div className="flex gap-2">
          {can('colaborador.view') && <Button variant="outline" onClick={() => navigate('/configuracoes?tab=colaboradores')}><Settings size={16} /> Configurações</Button>}
          {can('colaborador.create') && <Button onClick={() => navigate('/colaboradores/novo')}><Plus size={16} /> Novo colaborador</Button>}
        </div>} />
      <Tabs value={situacao} onValueChange={trocarAba}>
        <TabsList>
          <TabsTrigger value="ativos">Ativos</TabsTrigger>
          <TabsTrigger value="inativos">Desativados</TabsTrigger>
          <TabsTrigger value="todos">Todos</TabsTrigger>
        </TabsList>
      </Tabs>
      <SearchBar value={busca} onChange={setBusca} onSearch={submit} placeholder="Buscar por nome…" />
      <DataTable columns={columns} rows={data?.data} loading={isLoading} rowKey={(c) => c.id} onRowClick={can('colaborador.edit') ? (c) => navigate(`/colaboradores/${c.id}`) : undefined}
        page={data?.meta.current_page} lastPage={data?.meta.last_page} onPageChange={setPage} fetching={isFetching}
        empty={<EmptyState icon={<Users />}
          title={situacao === 'inativos' ? 'Nenhum colaborador desativado' : 'Nenhum colaborador'}
          description={situacao === 'inativos' ? 'Colaboradores desativados aparecem aqui e podem ser reativados.' : undefined} />} />

      <ConfirmDialog
        open={!!del} onOpenChange={(o) => { if (!o) { setDel(null); setMotivo('') } }}
        title="Desativar colaborador"
        confirmLabel="Desativar"
        description={<><strong>{del?.nome}</strong> sai da lista de ativos, mas <strong>nada é apagado</strong>: família, recessos, comissões, exames, turnos e ponto continuam registrados. Pode ser reativado na aba “Desativados”.</>}
        loading={desativar.isPending}
        onConfirm={async () => {
          try {
            await desativar.mutateAsync({ id: del!.id, motivo: motivo.trim() || undefined })
            toast.success('Colaborador desativado. O histórico foi preservado.')
            setDel(null); setMotivo('')
          } catch (e: any) {
            toast.error(e?.response?.data?.errors?.colaborador?.[0] ?? e?.response?.data?.message ?? 'Erro.')
          }
        }}
      >
        <Field label="Motivo (opcional)" hint="Ex.: desligado, cadastro duplicado, mudou de função.">
          <Textarea value={motivo} onChange={(e) => setMotivo(e.target.value)} rows={2} maxLength={255} placeholder="Por que este cadastro está sendo desativado?" />
        </Field>
      </ConfirmDialog>

      <ConfirmDialog
        open={!!reat} onOpenChange={(o) => !o && setReat(null)}
        title="Reativar colaborador" confirmLabel="Reativar" variant="default"
        description={<>Devolver <strong>{reat?.nome}</strong> à lista de ativos?</>}
        loading={reativar.isPending}
        onConfirm={async () => {
          try { await reativar.mutateAsync(reat!.id); toast.success('Colaborador reativado.') }
          catch (e: any) { toast.error(e?.response?.data?.message ?? 'Erro.') }
          finally { setReat(null) }
        }}
      />
    </div>
  )
}

// Telefone, entregador, rua, complemento e UF existem no banco e o servidor
// aceita — mas o formulário não os oferecia: marcar alguém como entregador ou
// guardar o telefone dele só era possível direto no banco. E-mail e sexo saíram:
// não há coluna, o valor era descartado.
const VAZIO = { nome: '', telefone: '', entregador: false, numero: '', cidade_id: null as number | null, bairro_id: null as number | null, rua_id: null as number | null, complemento: '', uf: '', cpf: '', rg: '', cargo_id: null as number | null, datanascimento: '', dataadmissao: '', datadesligamento: '', cep: '', user_id: null as number | null }

export function ColaboradorFormPage() {
  const { id } = useParams(); const navigate = useNavigate()
  const editId = id && id !== 'novo' ? Number(id) : null
  const { data: existente } = useColaborador(editId)
  const salvar = useSalvarColaborador()
  const { form, campo, erros, submit } = useResourceForm<any>({ vazio: { ...VAZIO }, existente })
  const [labels, setLabels] = useState<Record<string, string | null>>({})
  const [aba, setAba] = useState('dados')
  // Saúde e salário têm permissão própria (P2-E-11): o Gerente padrão não as tem.
  const { can } = useAuth()
  const saude = !!editId && can('colaborador.saude.view')
  const remuneracao = !!editId && can('colaborador.remuneracao.view')

  useEffect(() => {
    if (existente) setLabels({ cidade: existente.cidade_label, bairro: existente.bairro_label, rua: existente.rua_label, cargo: existente.cargo_label, usuario: existente.user_label })
  }, [existente])

  async function onSubmit() {
    try { const salvo = await submit((data) => salvar.mutateAsync({ id: editId, data })); toast.success(editId ? 'Atualizado.' : 'Cadastrado.'); navigate(`/colaboradores/${salvo.id}`) }
    catch (e: any) { if (e?.response?.status === 422) { setAba('dados'); toast.error('Verifique os campos.') } else toast.error('Erro ao salvar.') }
  }

  return (
    <div>
      <PageHeader breadcrumb={<button onClick={() => navigate('/colaboradores')} className="hover:text-foreground">Colaboradores</button>}
        title={editId ? (form.nome || 'Colaborador') : 'Novo colaborador'}
        action={<><Button variant="outline" onClick={() => navigate('/colaboradores')}><ArrowLeft size={16} /> Voltar</Button><Button loading={salvar.isPending} onClick={onSubmit}><Save size={16} /> Salvar</Button></>} />
      <Tabs value={aba} onValueChange={setAba}>
        <TabsList className="overflow-x-auto">
          <TabsTrigger value="dados">Dados</TabsTrigger>
          {editId && <TabsTrigger value="familia">Família</TabsTrigger>}
          {saude && <TabsTrigger value="recessos">Recessos</TabsTrigger>}
          {remuneracao && <TabsTrigger value="comissoes">Comissões</TabsTrigger>}
          {saude && <TabsTrigger value="exames">Exames</TabsTrigger>}
          {editId && <TabsTrigger value="turnos">Turnos</TabsTrigger>}
          {editId && <TabsTrigger value="ponto">Ponto</TabsTrigger>}
        </TabsList>
        <TabsContent value="dados">
          <Card><CardContent className="pt-6 grid grid-cols-1 md:grid-cols-2 gap-4">
            <Field label="Nome" required error={erros.nome} className="md:col-span-2"><Input value={form.nome} error={!!erros.nome} onChange={(e) => campo('nome', e.target.value)} /></Field>
            <Field label="Cargo"><AsyncSelect endpoint="/lookups/cargos" value={form.cargo_id} valueLabel={labels.cargo} onChange={(id, o) => { campo('cargo_id', id); setLabels((l) => ({ ...l, cargo: o?.label ?? null })) }} /></Field>
            <Field label="Telefone"><Input type="tel" inputMode="tel" value={form.telefone ?? ''} onChange={(e) => campo('telefone', e.target.value)} /></Field>
            <div className="flex items-end pb-2"><CheckboxField label="É entregador (aparece na Central de entregas)" checked={!!form.entregador} onChange={(b) => campo('entregador', b)} /></div>
            <Field label="Usuário de acesso ao app" hint="O e-mail com que esta pessoa entra no app do entregador. Sem ele, o login do app é recusado." error={erros.user_id}><AsyncSelect endpoint="/lookups/usuarios" value={form.user_id ?? null} valueLabel={labels.usuario} onChange={(id, o) => { campo('user_id', id); setLabels((l) => ({ ...l, usuario: o?.label ?? null })) }} /></Field>
            {/* E-mail saiu: `colaboradores` não tem a coluna e o valor era descartado.
                O e-mail de quem acessa o sistema fica no usuário (Usuários e permissões). */}
            <Field label="CPF"><Input value={form.cpf ?? ''} onChange={(e) => campo('cpf', e.target.value)} /></Field>
            <Field label="RG"><Input value={form.rg ?? ''} onChange={(e) => campo('rg', e.target.value)} /></Field>
            <Field label="Nascimento"><Input type="date" value={form.datanascimento ?? ''} onChange={(e) => campo('datanascimento', e.target.value)} /></Field>
            <Field label="Admissão"><Input type="date" value={form.dataadmissao ?? ''} onChange={(e) => campo('dataadmissao', e.target.value)} /></Field>
            <Field label="Desligamento"><Input type="date" value={form.datadesligamento ?? ''} onChange={(e) => campo('datadesligamento', e.target.value)} /></Field>
            <Field label="Cidade" required error={erros.cidade_id}><AsyncSelect endpoint="/lookups/cidades" value={form.cidade_id} valueLabel={labels.cidade} error={!!erros.cidade_id} onChange={(id, o) => { campo('cidade_id', id); setLabels((l) => ({ ...l, cidade: o?.label ?? null, bairro: null, rua: null })); campo('bairro_id', null); campo('rua_id', null); if (o?.uf) campo('uf', String(o.uf)) }} /></Field>
            <Field label="Bairro" required error={erros.bairro_id}><AsyncSelect endpoint="/lookups/bairros" params={{ cidade_id: form.cidade_id }} value={form.bairro_id} valueLabel={labels.bairro} disabled={!form.cidade_id} error={!!erros.bairro_id} onChange={(id, o) => { campo('bairro_id', id); setLabels((l) => ({ ...l, bairro: o?.label ?? null })) }} /></Field>
            <Field label="Rua"><AsyncSelect endpoint="/lookups/ruas" params={{ cidade_id: form.cidade_id }} value={form.rua_id ?? null} valueLabel={labels.rua} disabled={!form.cidade_id} onChange={(id, o) => { campo('rua_id', id); setLabels((l) => ({ ...l, rua: o?.label ?? null })) }} /></Field>
            <Field label="Número" required error={erros.numero}><Input value={form.numero} error={!!erros.numero} onChange={(e) => campo('numero', e.target.value)} /></Field>
            <Field label="Complemento"><Input value={form.complemento ?? ''} onChange={(e) => campo('complemento', e.target.value)} /></Field>
            <Field label="CEP"><Input value={form.cep ?? ''} onChange={(e) => campo('cep', e.target.value)} /></Field>
            <Field label="UF"><Input maxLength={2} value={form.uf ?? ''} onChange={(e) => campo('uf', e.target.value.toUpperCase())} /></Field>
          </CardContent></Card>
        </TabsContent>
        {editId && <TabsContent value="familia"><Card><CardContent className="pt-6"><FamiliaTab colaboradorId={editId} /></CardContent></Card></TabsContent>}
        {saude && <TabsContent value="recessos"><RecessosTab colaboradorId={editId} /></TabsContent>}
        {remuneracao && <TabsContent value="comissoes"><ComissoesTab colaboradorId={editId} /></TabsContent>}
        {saude && <TabsContent value="exames"><Card><CardContent className="pt-6"><ExamesTab colaboradorId={editId} /></CardContent></Card></TabsContent>}
        {editId && <TabsContent value="turnos"><Card><CardContent className="pt-6"><TurnosTab colaboradorId={editId} /></CardContent></Card></TabsContent>}
        {editId && <TabsContent value="ponto"><Card><CardContent className="pt-6"><PontoTab colaboradorId={editId} /></CardContent></Card></TabsContent>}
      </Tabs>
    </div>
  )
}
