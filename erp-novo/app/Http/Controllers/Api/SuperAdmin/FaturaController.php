<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Domain\Saas\FaturamentoPlataforma;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * PIE P2-A-05 (parte 3) — faturas da plataforma às revendas.
 *
 * `index` é do dono (`plataforma.papel:dono`). `retorno` é o webhook PÚBLICO do
 * PSP da plataforma, no mesmo desenho do `PixWebhookController`:
 *   1) segredo compartilhado no header `X-Webhook-Token`, se configurado;
 *   2) HMAC-SHA256 do corpo cru, se configurado;
 *   3) sem NENHUM dos dois configurado: recusa (fail-closed em todo ambiente);
 *   4) o serviço confere valor, situação e idempotência antes da baixa.
 * Os segredos são os DA PLATAFORMA — o da revenda não autentica fatura do SaaS.
 */
class FaturaController extends Controller
{
    public function __construct(private FaturamentoPlataforma $faturamento) {}

    /** GET /superadmin/faturas?competencia=AAAA-MM&situacao=aberta */
    public function index(Request $request): JsonResponse
    {
        $d = $request->validate([
            'competencia' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'situacao' => 'nullable|in:aberta,paga,cancelada',
        ]);

        return response()->json(['data' => $this->faturamento->listar($d['competencia'] ?? null, $d['situacao'] ?? null)]);
    }

    /** POST /superadmin/faturas/{id}/cancelar — só aberta; o motivo vai para a trilha. */
    public function cancelar(Request $request, int $id): JsonResponse
    {
        $motivo = $request->validate(['motivo' => 'required|string|min:3|max:500'])['motivo'];
        $fatura = $this->faturamento->cancelar($id, $motivo);

        return response()->json(['data' => ['id' => $fatura->id, 'situacao' => $fatura->situacao]]);
    }

    /** POST /superadmin/faturas/{id}/segunda-via — reusa a cobrança válida ou emite outra. */
    public function segundaVia(int $id): JsonResponse
    {
        return response()->json(['data' => $this->faturamento->segundaVia($id)]);
    }

    /** POST /superadmin/faturas/retorno — o PSP avisa o pagamento. */
    public function retorno(Request $request): JsonResponse
    {
        $cfg = (array) config('superadmin.faturamento.pix', []);
        $token = (string) ($cfg['webhook_secret'] ?? '');
        $hmac = (string) ($cfg['webhook_hmac_secret'] ?? '');

        if ($token === '' && $hmac === '') {
            Log::error('fatura.retorno: nenhum segredo da plataforma configurado — recusado (fail-closed).');

            return response()->json(['message' => 'Não autorizado.'], 401);
        }
        if ($token !== '' && ! hash_equals($token, (string) $request->header('X-Webhook-Token'))) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }
        if ($hmac !== '') {
            $enviada = (string) $request->header((string) ($cfg['webhook_signature_header'] ?? 'X-Webhook-Signature'), '');
            $enviada = str_starts_with($enviada, 'sha256=') ? substr($enviada, 7) : $enviada;
            if ($enviada === '' || ! hash_equals(hash_hmac('sha256', $request->getContent(), $hmac), $enviada)) {
                return response()->json(['message' => 'Assinatura inválida.'], 401);
            }
        }

        $d = $request->validate([
            'txid' => 'required|string|max:64',
            'valor' => 'required|numeric',
            'e2eid' => 'nullable|string|max:64',
        ]);

        try {
            $fatura = $this->faturamento->baixar($d);
        } catch (ValidationException $e) {
            // Dinheiro que o PSP diz ter recebido não some sem rastro.
            Log::warning('fatura.retorno: notificação recusada', ['txid' => $d['txid'], 'erros' => $e->errors()]);

            return response()->json(['message' => 'Retorno rejeitado.', 'erros' => $e->errors()], 422);
        }

        return response()->json(['data' => ['situacao' => $fatura->situacao]]);
    }
}
