<?php

namespace App\Http\Controllers\Api\SuperAdmin;

use App\Domain\Saas\AuditoriaPlataforma;
use App\Domain\Saas\TransformationFreeze;
use App\Etl\MigratorRegistry;
use App\Http\Controllers\Controller;
use App\Jobs\ExecutarMigracaoJob;
use App\Models\Migracao\Migracao;
use App\Services\Migracao\MigracaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Ferramenta de migração de sistemas antigos (SuperAdmin).
 *
 * Fica no SuperAdmin porque a migração é cross-tenant por natureza: lê o banco
 * de um sistema legado inteiro e pode CRIAR empresas. O fluxo é um assistente:
 * criar → conectar → diagnosticar → mapear empresas → executar → conferir.
 */
class MigracaoController extends Controller
{
    public function __construct(
        private MigracaoService $service,
        private TransformationFreeze $freeze,
        private AuditoriaPlataforma $auditoria,
    ) {}

    /**
     * P2-E-10: a ferramenta lê bancos externos inteiros, cria empresas e grava
     * credenciais — ato cross-tenant que tem de ficar em `platform_audit_logs`.
     *
     * @param  array<string,mixed>|null  $depois
     */
    private function trilha(string $acao, int $migracaoId, ?array $depois = null): void
    {
        $this->auditoria->registrar($acao, null, 'migracoes', $migracaoId, null, $depois);
    }

    /** GET /superadmin/migracoes */
    public function index(): JsonResponse
    {
        $migracoes = Migracao::query()
            ->withCount('descartes')
            ->orderByDesc('id')
            ->limit(100)
            ->get([
                'id', 'descricao', 'origem_tipo', 'status', 'progresso',
                'etapa_atual', 'iniciada_em', 'concluida_em', 'created_at',
            ]);

        return response()->json(['data' => $migracoes]);
    }

    /** GET /superadmin/migracoes/{id} */
    public function show(int $id): JsonResponse
    {
        $migracao = Migracao::withCount('descartes')->findOrFail($id);

        return response()->json(['data' => $migracao]);
    }

    /** POST /superadmin/migracoes — cria e guarda as credenciais (cifradas). */
    public function store(Request $request): JsonResponse
    {
        $dados = $request->validate([
            'descricao' => ['required', 'string', 'max:255'],
            'origem_tipo' => ['required', 'string', 'in:'.implode(',', array_keys(MigracaoService::ORIGENS))],
            'config.host' => ['required', 'string', 'max:255'],
            'config.port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'config.database' => ['required', 'string', 'max:255'],
            'config.username' => ['required', 'string', 'max:255'],
            'config.password' => ['nullable', 'string', 'max:255'],
            'config.schema' => ['nullable', 'string', 'max:100'],
        ]);

        $migracao = Migracao::create([
            'descricao' => $dados['descricao'],
            'origem_tipo' => $dados['origem_tipo'],
            'config' => $dados['config'],
            'status' => Migracao::STATUS_PENDENTE,
            'platform_admin_id' => $request->user()?->id,
        ]);
        // Sem usuário nem senha na trilha: o destino basta para saber o que foi lido.
        $this->trilha('migracao.criada', $migracao->id, [
            'origem_tipo' => $dados['origem_tipo'],
            'host' => $dados['config']['host'],
            'database' => $dados['config']['database'],
        ]);

        return response()->json(['data' => $migracao->only([
            'id', 'descricao', 'origem_tipo', 'status',
        ])], 201);
    }

    /** POST /superadmin/migracoes/{id}/conectar — testa a conexão. */
    public function conectar(int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);
        $this->trilha('migracao.conectar', $migracao->id);

        try {
            return response()->json(['data' => $this->service->conectar($migracao)]);
        } catch (\Throwable $e) {
            // P2-E-10: a mensagem do driver (host recusado, timeout, usuário
            // inválido) fazia desta rota uma sonda de rede. O detalhe vai ao log.
            report($e);

            return response()->json(['message' => 'Não foi possível conectar na origem. Confira host, porta, banco e credenciais; o detalhe está no log da plataforma.'], 422);
        }
    }

    /**
     * POST /superadmin/migracoes/{id}/diagnosticar
     *
     * Conta as entidades e levanta problemas SEM gravar nada. Devolve as
     * empresas da origem para o passo de mapeamento.
     */
    public function diagnosticar(int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);
        $migracao->update(['status' => Migracao::STATUS_DIAGNOSTICANDO]);
        $this->trilha('migracao.diagnosticar', $migracao->id);

        try {
            $diagnostico = $this->service->diagnosticar($migracao);
            $migracao->update([
                'diagnostico' => $diagnostico,
                'status' => Migracao::STATUS_AGUARDANDO_MAPEAMENTO,
            ]);

            return response()->json(['data' => $diagnostico]);
        } catch (\Throwable $e) {
            report($e);
            // Genérica também no registro: `show` devolve `erro`, e a mensagem
            // crua chegaria ao cliente por esse outro caminho.
            $mensagem = 'Falha no diagnóstico. O detalhe está no log da plataforma.';
            $migracao->update(['status' => Migracao::STATUS_FALHOU, 'erro' => $mensagem]);

            return response()->json(['message' => $mensagem], 422);
        }
    }

    /**
     * PUT /superadmin/migracoes/{id}/mapeamento
     *
     * Grava a decisão do usuário: para cada empresa da origem, mapear num
     * tenant existente, criar novo, ou ignorar. É o único passo que exige
     * humano — nome de empresa não é chave confiável.
     */
    public function mapeamento(Request $request, int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);

        $dados = $request->validate([
            'mapa' => ['required', 'array', 'min:1'],
            'mapa.*.id_origem' => ['required', 'integer'],
            'mapa.*.acao' => ['required', 'string', 'in:mapear,criar,ignorar'],
            'mapa.*.empresa_id' => ['nullable', 'integer', 'exists:empresas,id'],
        ]);

        foreach ($dados['mapa'] as $linha) {
            if ($linha['acao'] === 'mapear' && empty($linha['empresa_id'])) {
                return response()->json([
                    'message' => 'Ação "mapear" exige o tenant de destino (empresa_id).',
                ], 422);
            }
        }

        $migracao->update(['mapa_empresas' => $dados['mapa']]);
        $this->trilha('migracao.mapeamento', $migracao->id, ['mapa' => $dados['mapa']]);

        return response()->json(['data' => ['mapa' => $dados['mapa']]]);
    }

    /** POST /superadmin/migracoes/{id}/executar — enfileira a carga. */
    public function executar(Request $request, int $id): JsonResponse
    {
        $this->freeze->assertMigrationWritesAllowed();

        $migracao = Migracao::findOrFail($id);

        if ($migracao->emAndamento()) {
            return response()->json(['message' => 'Esta migração já está em andamento.'], 409);
        }

        $dados = $request->validate([
            'apenas' => ['nullable', 'array'],
            'apenas.*' => [
                'string',
                'max:50',
                Rule::in(array_map(fn ($m) => $m->nome(), MigratorRegistry::resolved())),
            ],
        ]);

        $migracao->update([
            'status' => Migracao::STATUS_MIGRANDO,
            'progresso' => 0,
            'erro' => null,
        ]);

        $this->trilha('migracao.executar', $migracao->id, ['apenas' => $dados['apenas'] ?? []]);
        ExecutarMigracaoJob::dispatch($migracao->id, $dados['apenas'] ?? [], (int) $request->user()->id);

        return response()->json(['data' => ['status' => $migracao->status]], 202);
    }

    /** POST /superadmin/migracoes/{id}/simular — dry-run, não grava. */
    public function simular(int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);
        $this->trilha('migracao.simular', $migracao->id);

        try {
            return response()->json(['data' => $this->service->executar($migracao, [], true)]);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Falha na simulação. O detalhe está no log da plataforma.'], 422);
        }
    }

    /** GET /superadmin/migracoes/{id}/validar — invariantes origem×destino. */
    public function validar(int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);

        return response()->json(['data' => $this->service->validar($migracao)]);
    }

    /** GET /superadmin/migracoes/{id}/descartes — o que não entrou, e por quê. */
    public function descartes(Request $request, int $id): JsonResponse
    {
        $migracao = Migracao::findOrFail($id);

        $descartes = $migracao->descartes()
            ->when($request->query('entidade'), fn ($q, $e) => $q->where('entidade', $e))
            ->orderByDesc('id')
            ->paginate(50);

        return response()->json($descartes);
    }

    /** GET /superadmin/migracoes/{id}/descartes.csv — para conferência offline. */
    public function descartesCsv(int $id): StreamedResponse
    {
        $migracao = Migracao::findOrFail($id);
        // As linhas descartadas são o dado cru do legado (PII): o download fica na trilha.
        $this->trilha('migracao.descartes_csv', $migracao->id, ['linhas' => $migracao->descartes()->count()]);

        return Response::streamDownload(function () use ($migracao) {
            $saida = fopen('php://output', 'w');
            fwrite($saida, "\xEF\xBB\xBF"); // BOM: Excel abre com acento correto
            fputcsv($saida, ['migrador', 'entidade', 'motivo', 'chave_origem', 'dados']);

            $migracao->descartes()->orderBy('id')->chunk(1000, function ($linhas) use ($saida) {
                foreach ($linhas as $d) {
                    fputcsv($saida, [
                        $d->migrador, $d->entidade, $d->motivo, $d->chave_origem,
                        $d->dados !== null ? json_encode($d->dados, JSON_UNESCAPED_UNICODE) : '',
                    ]);
                }
            });

            fclose($saida);
        }, "migracao-{$migracao->id}-descartes.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
