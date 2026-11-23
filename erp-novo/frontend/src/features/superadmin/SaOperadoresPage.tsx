import { useState } from 'react'
import { Plus, UserCog } from 'lucide-react'
import {
  type Column, Badge, Button, Field, Input, ResourceList, FormDialog, toast,
  Select, SelectTrigger, SelectValue, SelectContent, SelectItem,
} from '@/components/ui'
import { useSaOperadores, useSaOperadorAcoes, type SaOperador } from './api'
import { useSaAuth } from './auth'

/**
 * Operadores da plataforma (PIE decisão 9) — só o dono. O backend recusa
 * deixar a plataforma sem dono ativo; aqui a mensagem dele é exibida. O
 * operador novo cadastra o 2FA no primeiro login, como os demais.
 */
export function SaOperadoresPage() {
  const { data, isLoading } = useSaOperadores()
  const { alterar } = useSaOperadorAcoes()
  const eu = useSaAuth().admin
  const [novo, setNovo] = useState(false)

  async function mudar(o: SaOperador, body: { papel?: 'dono' | 'suporte'; ativo?: boolean }) {
    try {
      await alterar.mutateAsync({ id: o.id, ...body })
      toast.success('Operador atualizado.')
    } catch (e: any) {
      const d = e?.response?.data
      toast.error((Object.values(d?.errors ?? {})[0] as string[] | undefined)?.[0] ?? d?.message ?? 'Não foi possível alterar.')
    }
  }

  const columns: Column<SaOperador>[] = [
    {
      key: 'nome', header: 'Operador',
      cell: (o) => (
        <div>
          <div className="font-medium">{o.nome}{o.id === eu?.id ? ' (você)' : ''}</div>
          <div className="text-xs text-muted-foreground">{o.email}</div>
        </div>
      ),
    },
    {
      key: 'papel', header: 'Papel',
      cell: (o) => (
        <Select value={o.papel} onValueChange={(p) => mudar(o, { papel: p as 'dono' | 'suporte' })} disabled={alterar.isPending}>
          <SelectTrigger className="w-32" aria-label={`Papel de ${o.nome}`}><SelectValue /></SelectTrigger>
          <SelectContent>
            <SelectItem value="dono">Dono</SelectItem>
            <SelectItem value="suporte">Suporte</SelectItem>
          </SelectContent>
        </Select>
      ),
    },
    { key: '2fa', header: '2FA', cell: (o) => o.twofa_habilitado ? <Badge variant="success">Ativo</Badge> : <Badge variant="warning">No 1º login</Badge> },
    { key: 'ativo', header: 'Acesso', cell: (o) => o.ativo ? <Badge variant="success">Ativo</Badge> : <Badge variant="destructive">Desativado</Badge> },
    {
      key: 'acoes', header: '', align: 'right',
      cell: (o) => (
        <Button variant="ghost" size="sm" disabled={alterar.isPending} onClick={() => mudar(o, { ativo: !o.ativo })}>
          {o.ativo ? 'Desativar' : 'Reativar'}
        </Button>
      ),
    },
  ]

  return (
    <>
      <ResourceList
        title="Operadores"
        subtitle="Quem opera a plataforma. Suporte vê revendas e suspende com motivo; dono faz o resto."
        action={<Button onClick={() => setNovo(true)}><Plus /> Novo operador</Button>}
        columns={columns}
        rows={data}
        loading={isLoading}
        rowKey={(o) => o.id}
        emptyIcon={<UserCog />}
        emptyTitle="Nenhum operador"
        emptyDescription="Crie o primeiro operador de suporte."
      />
      {novo && <NovoOperadorDialog onClose={() => setNovo(false)} />}
    </>
  )
}

export function NovoOperadorDialog({ onClose }: { onClose: () => void }) {
  const { criar } = useSaOperadorAcoes()
  const [form, setForm] = useState({ nome: '', email: '', password: '', papel: 'suporte' as 'dono' | 'suporte' })
  const [erros, setErros] = useState<Record<string, string>>({})

  async function salvar() {
    setErros({})
    try {
      await criar.mutateAsync(form)
      toast.success('Operador criado. No primeiro login ele cadastra a verificação em duas etapas.')
      onClose()
    } catch (e: any) {
      const d = e?.response?.data
      setErros(Object.fromEntries(Object.entries(d?.errors ?? {}).map(([k, v]) => [k, (v as string[])[0]])))
      toast.error(d?.message ?? 'Não foi possível criar o operador.')
    }
  }

  return (
    <FormDialog
      open onOpenChange={(v) => !v && onClose()}
      title="Novo operador"
      description="A senha inicial é sua para entregar; o 2FA o operador cadastra no primeiro login."
      confirmLabel="Criar operador" loading={criar.isPending} onConfirm={salvar}
      confirmDisabled={!form.nome.trim() || !form.email.trim() || form.password.length < 12}
    >
      <Field label="Nome" required error={erros.nome}><Input value={form.nome} onChange={(e) => setForm({ ...form, nome: e.target.value })} /></Field>
      <Field label="E-mail" required error={erros.email}><Input type="email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} /></Field>
      <Field label="Senha inicial" required error={erros.password} hint="Mínimo 12, com maiúscula, minúscula e número.">
        <Input type="password" autoComplete="new-password" value={form.password} onChange={(e) => setForm({ ...form, password: e.target.value })} />
      </Field>
      <Field label="Papel">
        <Select value={form.papel} onValueChange={(p) => setForm({ ...form, papel: p as 'dono' | 'suporte' })}>
          <SelectTrigger><SelectValue /></SelectTrigger>
          <SelectContent>
            <SelectItem value="suporte">Suporte</SelectItem>
            <SelectItem value="dono">Dono</SelectItem>
          </SelectContent>
        </Select>
      </Field>
    </FormDialog>
  )
}
