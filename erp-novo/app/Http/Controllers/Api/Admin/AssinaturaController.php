<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Saas\FaturamentoPlataforma;
use App\Domain\Saas\LicencaService;
use App\Domain\Saas\RecursoCatalogo;
use App\Domain\Saas\SituacaoAssinatura;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Assinatura do PRÓPRIO tenant (P2) — somente leitura para o admin da empresa.
 * Mostra o plano/assinatura corrente e os recursos efetivos (o que está
 * habilitado). A GESTÃO cross-tenant de planos/assinaturas é do SuperAdmin (P4).
 *
 * Não exige permissão específica: qualquer usuário autenticado da empresa pode
 * ver o que sua empresa contratou (não há dado sensível além do nome do plano).
 */
class AssinaturaController extends Controller
{
    public function __construct(
        private LicencaService $licenca,
        private TenantContext $tenant,
    ) {}

    /** GET /api/admin/assinatura — plano/assinatura e recursos da empresa ativa. */
    public function show(Request $request): JsonResponse
    {
        $empresaId = $this->tenant->requireEmpresaId();

        // PIE P2-A-06/P2-A-05: a assinatura do TENANT (a filial vê o plano da
        // rede) e em qualquer situação — a revenda em atraso ou suspensa
        // precisa ver isso aqui, não descobrir por um 402.
        $assinatura = $this->licenca->assinaturaCorrente($empresaId);
        $situacao = $assinatura?->situacao();

        $efetivos = $this->licenca->recursosEfetivos($empresaId);

        return response()->json(['data' => [
            'assinatura' => $assinatura ? [
                'status' => $assinatura->status,
                'situacao' => $situacao->rotulo(),
                'vigente' => $assinatura->vigente(),
                'somente_leitura' => $situacao->nucleoSomenteLeitura(),
                'em_atraso_desde' => $assinatura->em_atraso_desde?->toDateString(),
                'carencia_ate' => $assinatura->fimDaCarencia()?->toDateString(),
                // A data que importa para a revenda agora, conforme a situação.
                'vencimento' => match ($situacao) {
                    SituacaoAssinatura::TRIAL => $assinatura->trial_ate?->toDateString(),
                    SituacaoAssinatura::EM_ATRASO => $assinatura->fimDaCarencia()?->toDateString(),
                    default => $assinatura->fim?->toDateString(),
                },
                'inicio' => $assinatura->inicio?->toDateString(),
                'fim' => $assinatura->fim?->toDateString(),
                'trial_ate' => $assinatura->trial_ate?->toDateString(),
                'plano' => $assinatura->plano ? [
                    'slug' => $assinatura->plano->slug,
                    'nome' => $assinatura->plano->nome,
                    'preco_mensal' => (float) $assinatura->plano->preco_mensal,
                ] : null,
            ] : null,
            // Recursos efetivos + catálogo completo (para a UI marcar o que tem/não tem).
            'recursos' => $efetivos,
            'catalogo' => collect(RecursoCatalogo::comDescricoes())
                ->map(fn ($desc, $chave) => [
                    'chave' => $chave,
                    'descricao' => $desc,
                    'habilitado' => in_array($chave, $efetivos, true),
                ])->values(),
        ]]);
    }

    /**
     * GET /api/admin/assinatura/faturas — "Minhas faturas" (P2-A-05, parte 3).
     * Mesma regra de acesso do `show`: quem vê o plano vê o que ele custa, e a
     * revenda suspensa precisa achar aqui o que pagar (rota `livre` na licença).
     */
    public function faturas(FaturamentoPlataforma $faturamento): JsonResponse
    {
        return response()->json(['data' => $faturamento->daEmpresa($this->tenant->requireEmpresaId())]);
    }
}
