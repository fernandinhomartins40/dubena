import { useQuery } from '@tanstack/react-query'
import { api } from '@/lib/api'
import type { MeuPlano } from './MeuPlanoPage'

// Fora do MeuPlanoPage: a página é carregada por lazy route, que só aceita componentes exportados.
export const useMeuPlano = () => useQuery<MeuPlano>({
  queryKey: ['meu-plano'],
  queryFn: async () => (await api.get<{ data: MeuPlano }>('/assinatura')).data.data,
  staleTime: 5 * 60_000,
})
