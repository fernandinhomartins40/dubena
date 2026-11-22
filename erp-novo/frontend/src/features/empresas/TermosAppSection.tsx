import { useState } from 'react'
import { Badge, Button, Field, Skeleton, Textarea, toast } from '@/components/ui'
import { useSalvarTermosApp, useTermosApp } from './api'

/**
 * Termos de venda que o app do consumidor mostra a quem escolhe esta revenda
 * (PIE P2-B-07, marketplace). Sem texto próprio, o app usa o padrão da
 * plataforma com o nome da revenda — nunca o de outra. Mudar o texto muda a
 * versão, e o consumidor aceita de novo no próximo acesso.
 */
export function TermosAppSection({ empresaId }: { empresaId: number }) {
  const { data, isLoading } = useTermosApp(empresaId)
  const salvar = useSalvarTermosApp(empresaId)
  const [texto, setTexto] = useState<string | null>(null)

  if (isLoading || !data) return <Skeleton className="h-40 w-full" />

  const atual = texto ?? (data.padrao ? '' : data.texto)

  async function onSalvar() {
    try {
      await salvar.mutateAsync(atual)
      setTexto(null)
      toast.success(atual.trim() === '' ? 'O app volta a mostrar o texto padrão da plataforma.' : 'Termos publicados. O consumidor aceita a nova versão no próximo acesso.')
    } catch (e: any) {
      toast.error(e?.response?.data?.message ?? 'Erro ao salvar os termos.')
    }
  }

  return (
    <div className="space-y-3">
      <div className="flex items-center gap-2 flex-wrap">
        {data.padrao
          ? <Badge variant="warning">Usando o texto padrão da plataforma</Badge>
          : <Badge variant="success">Texto próprio · versão {data.versao}</Badge>}
        {data.publicado_em && <span className="text-xs text-muted-foreground">publicado em {new Date(data.publicado_em).toLocaleString('pt-BR')}</span>}
      </div>
      <Field label="Termos de venda no aplicativo" hint="Separe os parágrafos com uma linha em branco. Deixe vazio para usar o padrão da plataforma.">
        <Textarea
          rows={14}
          value={atual}
          placeholder={data.padrao ? data.texto : undefined}
          onChange={(e) => setTexto(e.target.value)}
          aria-label="Termos de venda no aplicativo"
        />
      </Field>
      <Button loading={salvar.isPending} onClick={onSalvar} disabled={texto === null}>Publicar termos</Button>
    </div>
  )
}
