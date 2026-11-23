import { Link } from 'react-router-dom'
import { useMeuPlano } from './useMeuPlano'

/**
 * Faixa no topo do painel quando a assinatura deixa o sistema só leitura
 * (suspensa ou cancelada). Sem ela, o primeiro sinal era o 402 no meio de um
 * cadastro já digitado. Lê o mesmo "Meu plano" (mesma chave de cache).
 */
export function AvisoSomenteLeitura() {
  const a = useMeuPlano().data?.assinatura
  if (!a?.somente_leitura) return null

  const texto = a.status === 'cancelada'
    ? 'Assinatura cancelada — somente leitura. Consulte e exporte os seus dados; criar e alterar está bloqueado.'
    : 'Assinatura suspensa — somente leitura. Consulte e exporte os seus dados; criar e alterar está bloqueado.'

  return <div role="status" className="mb-4 rounded-lg border border-destaque bg-destaque/10 p-3 text-sm">
    {texto} <Link to="/meu-plano" className="font-medium underline">Ver Meu plano</Link>
  </div>
}
