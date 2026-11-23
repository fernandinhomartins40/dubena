<?php

namespace App\Http\Middleware;

use App\Domain\Saas\LicencaService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * F2-03 — enforcement de licença pelo CAMINHO da rota.
 *
 * O middleware `recurso:chave` já existia e estava correto, mas exigia ser
 * escrito rota a rota — e nenhuma das 604 rotas o usava. Aqui o recurso é
 * resolvido pelo caminho, e uma rota NOVA de um domínio já classificado nasce
 * coberta.
 *
 * PIE P2-A-03: a classificação deixou de ser "o que está no mapa é módulo, o
 * resto é núcleo". Esse "resto" era onde vazava: DRE por outro alias, NFC-e por
 * pedido, os apps inteiros. Agora TODA rota tem decisão explícita, e o guardião
 * (`LicencaPorRotaGuardiaoTest`) reprova rota do manifesto sem classificação.
 *
 * Decisões:
 *  - `nucleo`     — o que a revenda contrata por definição (cliente, pedido,
 *                   estoque, financeiro). Não depende de plano, mas fica SÓ
 *                   LEITURA quando a assinatura está suspensa (P2-A-05).
 *  - `livre`      — sessão e "Meu plano": nunca barra, nem suspensa (sair do
 *                   sistema ou ver por que está suspenso não pode dar 402).
 *  - `plataforma` — fora da licença de tenant: superadmin, webhooks, saúde,
 *                   catálogo público.
 *  - chave(s) de recurso, separadas por vírgula quando a rota exige as duas
 *    (a emissão fiscal pelo app de campo é app do entregador E NFC-e).
 *
 * As rotas públicas classificadas com recurso (login dos apps, marketplace)
 * não passam por este middleware: a porta delas está no controller/serviço, e
 * a classificação aqui é o registro dessa decisão.
 *
 * O padrão casa por SEGMENTO a partir de `api/`: `admin/geo` casa `admin/geo` e
 * `admin/geo/...`, não `admin/geografia`. `*` vale um segmento. O primeiro que
 * casar decide, então o específico vem antes do geral.
 *
 * Governado por `SAAS_ENFORCE_LICENCA`. Desligado, é passagem livre — a operação
 * atual não pode cair porque a grade de planos mudou.
 */
class RecursoPorRota
{
    /** @var array<string, string> */
    private const CLASSIFICACAO = [
        // ── Módulos opcionais do painel ──
        'admin/monitora' => 'monitora',
        'admin/pos-vendas' => 'crm',
        'admin/promocoes' => 'crm',
        'admin/sorteios' => 'crm',
        'admin/checklists' => 'crm',
        'admin/metas' => 'crm',
        // PIE P2-E-02: os aliases que a SPA usa passavam sem licença — cobrança
        // CNAB, DRE e mala direta saíam no plano que não os contratou.
        'admin/crm' => 'crm',
        'admin/cobranca' => 'cobranca',
        'admin/financeiro/dre' => 'relatorios_avancados',
        'admin/cupons-fiscais' => 'nfce',
        'admin/veiculos' => 'frota',
        'admin/boletos' => 'cobranca',
        'admin/pix' => 'cobranca',
        'admin/notas' => 'nfce',
        'admin/fiscal' => 'nfce',
        'admin/relatorios' => 'relatorios_avancados',
        // PIE P2-A-03: a NFC-e por pedido chegava ao controller sem licença.
        'admin/pedidos/*/emitir-nfce' => 'nfce',

        // ── Sem 402 nem com a assinatura suspensa ──
        'admin/assinatura' => 'livre',
        // A1: trocar a própria senha não é escrita de núcleo — a revenda
        // suspensa ainda precisa tirar da conta quem a senha vazada deixou entrar.
        'admin/seguranca/senha' => 'livre',
        'logout' => 'livre',
        'me' => 'livre',
        'app/v1/logout' => 'livre',
        'app/v1/token' => 'livre',
        'app/v1/devices' => 'livre',

        // ── Apps (PIE P2-A-03) ──
        'app/v1/entregador/fiscal' => 'app_entregador,nfce',
        'app/v1/entregador' => 'app_entregador',
        'app/v1/login' => 'app_entregador',           // porta: AppAuthController::login
        'app/v1/cliente' => 'app_consumidor',         // porta: AppAuthController (login/cadastro)
        'app/v1/marketplace/empresas' => 'marketplace', // porta: MarketplaceService::empresasNoPonto
        'app/v1/marketplace/cidades' => 'plataforma',  // catálogo de cidades da plataforma
        'app/v1/termos' => 'plataforma',               // P2-B-07: termos lidos antes do login
        'app/v1/init' => 'app_consumidor',
        'app/v1/produtos' => 'app_consumidor',
        'app/v1/cupom' => 'app_consumidor',
        'app/v1/carrinho' => 'app_consumidor',
        'app/v1/config' => 'app_consumidor',
        'app/v1/reseller' => 'app_consumidor',
        'app/v1/feriados' => 'app_consumidor',
        'app/v1/poligonos' => 'app_consumidor',
        'app/v1/perfil' => 'app_consumidor',
        'app/v1/enderecos' => 'app_consumidor',
        'app/v1/pedidos' => 'app_consumidor',

        // ── Plataforma e público ──
        'superadmin' => 'plataforma',
        'health' => 'plataforma',
        'login' => 'plataforma',
        'definir-senha' => 'plataforma',
        'pix/webhook' => 'plataforma',
        'pabx' => 'plataforma',

        // Ponte dos APKs legados (F0): morre com eles, e quem os usa é a
        // operação que já existia — não é porta de venda de módulo.
        'legado' => 'nucleo',

        // ── Núcleo do painel ──
        'admin/alcadas' => 'nucleo',
        'admin/alertas' => 'nucleo',
        'admin/auditoria' => 'nucleo',
        'admin/bens' => 'nucleo',
        'admin/cadastros' => 'nucleo',
        'admin/caixa' => 'nucleo',
        'admin/cartoes' => 'nucleo',
        'admin/central' => 'nucleo',
        'admin/central-vendas' => 'nucleo',
        'admin/cheques' => 'nucleo',
        'admin/cidades' => 'nucleo',
        'admin/clientes' => 'nucleo',
        'admin/colaboradores' => 'nucleo',
        'admin/comodatos' => 'nucleo',
        'admin/conciliacao-contabil' => 'nucleo',
        'admin/config-global' => 'nucleo',
        'admin/convenios' => 'nucleo',
        'admin/dashboard' => 'nucleo',
        'admin/departamentos' => 'nucleo',
        'admin/documentos' => 'nucleo',
        'admin/empresas' => 'nucleo',
        'admin/estoque' => 'nucleo',
        // Financeiro por sub-rota, não `admin/financeiro` inteiro: é onde já
        // houve um DRE "premium" saindo por alias (P2-E-02). Sub-rota nova aqui
        // precisa de decisão, em vez de herdar núcleo.
        'admin/financeiro/centros-custo' => 'nucleo',
        'admin/financeiro/contas' => 'nucleo',
        'admin/financeiro/lancamentos' => 'nucleo',
        'admin/financeiro/planos-conta' => 'nucleo',
        'admin/financeiro/conciliacao' => 'nucleo',
        'admin/financeiro/conciliacao-contabil' => 'nucleo',
        'admin/franqueados' => 'nucleo',
        'admin/gasdopovo' => 'nucleo',
        'admin/geo' => 'nucleo',
        'admin/grupos' => 'nucleo',
        'admin/logradouros' => 'nucleo',
        'admin/logradouros-oficiais' => 'nucleo',
        'admin/lookups' => 'nucleo',
        'admin/malotes' => 'nucleo',
        'admin/mcmm' => 'nucleo',
        'admin/missoes' => 'nucleo',
        'admin/municipios-ibge' => 'nucleo',
        'admin/papeis' => 'nucleo',
        'admin/pedidos' => 'nucleo',
        'admin/produto-config' => 'nucleo',
        'admin/produtos' => 'nucleo',
        'admin/produtos-precos' => 'nucleo',
        'admin/regioes' => 'nucleo',
        'admin/satelites' => 'nucleo',
        'admin/seguranca' => 'nucleo',
        'admin/setores' => 'nucleo',
        'admin/setores-org' => 'nucleo',
        'admin/taxas-entrega' => 'nucleo',
        'admin/telefonia' => 'nucleo',
        'admin/unidades' => 'nucleo',
        'admin/usuarios' => 'nucleo',
        'admin/vale-gas' => 'nucleo',
    ];

    /**
     * Documento fiscal JÁ INICIADO: transmitir, consultar, cancelar, corrigir e
     * imprimir a nota que existe. P2-A-05: pendência comercial nunca bloqueia
     * isso — nota parada no meio é problema com o fisco e com o cliente, não
     * com a plataforma. Vale para quem tem NFC-e no plano contratado, mesmo
     * fora da vigência; quem nunca contratou não tem nota a continuar.
     *
     * @var list<string>
     */
    private const FISCAL_EM_ANDAMENTO = [
        'admin/notas/{id}',
        'admin/fiscal/nfe/{id}',
        'admin/cupons-fiscais/{id}',
        'app/v1/entregador/fiscal/notas/{id}',
    ];

    /**
     * Métodos de escrita que só LEEM. Com o núcleo só leitura (suspensa ou
     * cancelada), a revenda tem de continuar consultando e exportando o que é
     * dela — e estas duas rotas são POST por desenho, não por gravarem dado de
     * negócio: a exportação de clientes leva a lista de campos no corpo (grava
     * só a trilha da extração), e ativar empresa é trocar a empresa que se está
     * consultando. Rota nova assim entra aqui; GET que grava não existe no
     * núcleo além dos `firstOrCreate` de configuração padrão (ver E2).
     *
     * @var list<string>
     */
    private const ESCRITA_QUE_SO_LE = [
        'admin/clientes/exportacao',
        'admin/empresas/{id}/ativar',
    ];

    public function __construct(private LicencaService $licenca) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('saas_transformation.enforcement.licenca')) {
            return $next($request);
        }

        $caminho = $request->path();
        $decisao = self::decisao($caminho);
        if ($decisao === null || in_array($decisao, ['livre', 'plataforma'], true)) {
            return $next($request);
        }

        if ($this->fiscalEmAndamento($caminho)) {
            return $next($request);
        }

        $recursos = self::recursosDaDecisao($decisao);
        foreach ($recursos as $chave) {
            $this->licenca->exigir($chave);
        }

        // Suspensa ou cancelada: o núcleo segue legível, nada se grava. Vale
        // pelo MÉTODO, não rota a rota, para escrita nova nascer barrada.
        if (! $request->isMethodSafe() && ! $this->soLe($caminho) && $this->licenca->nucleoSomenteLeitura()) {
            return response()->json($this->licenca->bloqueio($recursos[0] ?? null), 402);
        }

        return $next($request);
    }

    /**
     * Decisão de licença de um caminho, ou null se ninguém decidiu.
     *
     * `null` em runtime passa (núcleo), para uma rota esquecida não derrubar a
     * operação; quem impede o esquecimento é o guardião, na suíte.
     */
    public static function decisao(string $caminho): ?string
    {
        $resto = self::semPrefixo($caminho);
        foreach (self::CLASSIFICACAO as $padrao => $decisao) {
            if (self::casa($padrao, $resto)) {
                return $decisao;
            }
        }

        return null;
    }

    /** Recurso exigido por um caminho (o primeiro, se forem dois), ou null se não é módulo opcional. */
    public static function recursoDaRota(string $caminho): ?string
    {
        $decisao = self::decisao($caminho);

        return $decisao === null ? null : (self::recursosDaDecisao($decisao)[0] ?? null);
    }

    /** @return list<string> */
    private static function recursosDaDecisao(string $decisao): array
    {
        return in_array($decisao, ['nucleo', 'livre', 'plataforma'], true) ? [] : explode(',', $decisao);
    }

    private function fiscalEmAndamento(string $caminho): bool
    {
        $resto = self::semPrefixo($caminho);
        foreach (self::FISCAL_EM_ANDAMENTO as $padrao) {
            if (self::casa($padrao, $resto)) {
                return in_array('nfce', $this->licenca->estado()['plano_recursos'], true);
            }
        }

        return false;
    }

    private function soLe(string $caminho): bool
    {
        $resto = self::semPrefixo($caminho);

        foreach (self::ESCRITA_QUE_SO_LE as $padrao) {
            if (self::casa($padrao, $resto)) {
                return true;
            }
        }

        return false;
    }

    private static function semPrefixo(string $caminho): string
    {
        $caminho = ltrim($caminho, '/');

        return str_starts_with($caminho, 'api/') ? substr($caminho, 4) : $caminho;
    }

    private static function casa(string $padrao, string $resto): bool
    {
        // `{id}` é número (ou o próprio `{id}` do manifesto): `notas/emitir`
        // é nota NOVA, não nota em andamento.
        $regex = '#^'.str_replace(['\*', '\{id\}'], ['[^/]+', '(\d+|\{[^/]+\})'], preg_quote($padrao, '#')).'(/|$)#';

        return (bool) preg_match($regex, $resto);
    }
}
