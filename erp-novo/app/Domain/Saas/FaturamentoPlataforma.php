<?php

namespace App\Domain\Saas;

use App\Domain\Cobranca\Contracts\PixDriver;
use App\Domain\Integracao\CredencialNaoConfiguradaException;
use App\Domain\Tenant\ConexaoDeOwner;
use App\Models\Saas\Assinatura;
use App\Models\Saas\FaturaPlataforma;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * PIE P2-A-05 (parte 3) — fatura mensal da plataforma à revenda.
 *
 * Reaproveita o `PixDriver` do domínio Cobranca com a credencial DA PLATAFORMA
 * (`config/superadmin.php`, `faturamento.pix`), nunca a de uma revenda. O valor
 * é o `preco_mensal` do plano da assinatura; plano sem preço não fatura e fica
 * registrado (log + trilha).
 *
 * O status da assinatura nunca é escrito aqui: atraso e reativação passam pela
 * `CicloDeVidaAssinatura`. A fatura vencida vira "em atraso" pelo job diário
 * (`aplicarVencimentos`); a paga reativa no retorno, se não restar outra
 * vencida em aberto.
 *
 * Quem chama garante a conexão de owner (job: `EnxergaAtravesDaRls`; rotas:
 * `plataforma.owner`); o runtime só tem SELECT na tabela.
 */
class FaturamentoPlataforma
{
    public function __construct(
        private Container $container,
        private CicloDeVidaAssinatura $ciclo,
        private AuditoriaPlataforma $auditoria,
    ) {}

    /**
     * Emite a fatura da competência para cada assinatura ativa ou em atraso.
     * Rodar de novo não duplica: `unique(assinatura_id, competencia)`.
     *
     * @return array{competencia: string, emitidas: list<int>, existentes: int, sem_preco: list<int>}
     */
    public function faturar(?string $competencia = null): array
    {
        $competencia ??= now()->format('Y-m');
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $competencia)) {
            throw new \InvalidArgumentException("Competência inválida: {$competencia} (use AAAA-MM).");
        }

        // Antes de ler qualquer assinatura: sem emissor válido, nada é criado.
        [$driver, $credencial] = $this->emissor();

        $vencimento = Carbon::createFromFormat('Y-m-d', "{$competencia}-01")->startOfDay()
            ->addDays(max(0, (int) config('superadmin.faturamento.vencimento_dias')));

        $resultado = ['competencia' => $competencia, 'emitidas' => [], 'existentes' => 0, 'sem_preco' => []];

        $assinaturas = Assinatura::withoutTenant()->with('plano')
            ->whereIn('status', [SituacaoAssinatura::ATIVA->value, SituacaoAssinatura::EM_ATRASO->value])
            ->orderBy('id')->get();

        foreach ($assinaturas as $assinatura) {
            $preco = round((float) ($assinatura->plano?->preco_mensal ?? 0), 2);
            if ($preco <= 0) {
                $this->registrarSemPreco($assinatura, $competencia);
                $resultado['sem_preco'][] = $assinatura->id;

                continue;
            }

            // Atalho de leitura; a garantia contra duplicidade é o índice único.
            if (FaturaPlataforma::query()->where('assinatura_id', $assinatura->id)->where('competencia', $competencia)->exists()) {
                $resultado['existentes']++;

                continue;
            }

            try {
                $fatura = $this->emitir($assinatura, $competencia, $preco, $vencimento, $driver, $credencial);
            } catch (UniqueConstraintViolationException) {
                // Outra execução emitiu primeiro (cron duplicado): não é erro.
                $resultado['existentes']++;

                continue;
            }

            $resultado['emitidas'][] = $fatura->id;
        }

        return $resultado;
    }

    /**
     * Baixa pelo retorno do PSP. Idempotente (retorno reentregue não repete o
     * efeito), com trava na linha e conferência do valor, como o `PixService`.
     *
     * @param  array{txid: string, valor: float|string, e2eid?: ?string}  $payload
     */
    public function baixar(array $payload): FaturaPlataforma
    {
        $txid = (string) ($payload['txid'] ?? '');

        return DB::transaction(function () use ($payload, $txid) {
            $fatura = FaturaPlataforma::query()->where('txid', $txid)->lockForUpdate()->first();
            if (! $fatura) {
                throw ValidationException::withMessages(['txid' => 'Fatura não encontrada.']);
            }

            if ($fatura->situacao === FaturaPlataforma::PAGA) {
                return $fatura;
            }
            if ($fatura->situacao !== FaturaPlataforma::ABERTA) {
                throw ValidationException::withMessages(['situacao' => 'Fatura não está aberta.']);
            }

            $valorPago = round((float) $payload['valor'], 2);
            if (abs($valorPago - (float) $fatura->valor) > 0.001) {
                throw ValidationException::withMessages([
                    'valor' => "Valor pago ({$valorPago}) difere do faturado ({$fatura->valor}).",
                ]);
            }

            $fatura->forceFill([
                'situacao' => FaturaPlataforma::PAGA,
                'valor_pago' => $valorPago,
                'e2eid' => $payload['e2eid'] ?? null,
                'paga_em' => now(),
            ])->save();

            $this->auditoria->registrar(
                acao: 'fatura.paga',
                empresaId: $fatura->empresa_id,
                entidade: 'plataforma_faturas',
                entidadeId: $fatura->id,
                depois: ['competencia' => $fatura->competencia, 'valor_pago' => $valorPago],
            );

            $this->reativarSeQuitada($fatura);

            return $fatura->refresh();
        });
    }

    /**
     * Faturas que valem para a empresa (as do tenant dela), mais recentes primeiro.
     *
     * @return list<array<string, mixed>>
     */
    public function daEmpresa(int $empresaId): array
    {
        // Owner: a fatura é dado da plataforma sobre o tenant; o filtro pela
        // assinatura do tenant da empresa é o que separa uma revenda da outra.
        return ConexaoDeOwner::executar(fn () => FaturaPlataforma::query()
            ->whereIn('assinatura_id', Assinatura::withoutTenant()->daEmpresa($empresaId)->select('id'))
            ->orderByDesc('competencia')->orderByDesc('id')->limit(36)->get()
            ->map(fn (FaturaPlataforma $f) => $this->apresentar($f, comCobranca: true))->all());
    }

    /**
     * Lista da plataforma (superadmin).
     *
     * @return list<array<string, mixed>>
     */
    public function listar(?string $competencia = null, ?string $situacao = null): array
    {
        return FaturaPlataforma::query()
            ->leftJoin('empresas', 'empresas.id', '=', 'plataforma_faturas.empresa_id')
            ->leftJoin('planos', 'planos.id', '=', 'plataforma_faturas.plano_id')
            ->when($competencia, fn ($q) => $q->where('plataforma_faturas.competencia', $competencia))
            ->when($situacao, fn ($q) => $q->where('plataforma_faturas.situacao', $situacao))
            ->orderByDesc('plataforma_faturas.competencia')->orderByDesc('plataforma_faturas.id')
            ->limit(500)
            ->get(['plataforma_faturas.*', 'empresas.razao_social', 'empresas.nome_fantasia', 'planos.nome as plano_nome'])
            ->map(fn (FaturaPlataforma $f) => $this->apresentar($f, comCobranca: false) + [
                'empresa_id' => $f->empresa_id,
                'tenant_account_id' => $f->tenant_account_id,
                'empresa' => $f->nome_fantasia ?: $f->razao_social,
                'plano' => $f->plano_nome,
                'e2eid' => $f->e2eid,
            ])->all();
    }

    /** @return array<string, mixed> */
    private function apresentar(FaturaPlataforma $f, bool $comCobranca): array
    {
        $vencida = $f->situacao === FaturaPlataforma::ABERTA && $f->vencimento->lt(now()->startOfDay());

        return [
            'id' => $f->id,
            'competencia' => $f->competencia,
            'valor' => (float) $f->valor,
            'vencimento' => $f->vencimento->toDateString(),
            'situacao' => $f->situacao,
            'vencida' => $vencida,
            'paga_em' => $f->paga_em?->toIso8601String(),
            'valor_pago' => $f->valor_pago !== null ? (float) $f->valor_pago : null,
            // O copia-e-cola só interessa a quem paga, e só enquanto está aberta.
            'copia_e_cola' => $comCobranca && $f->situacao === FaturaPlataforma::ABERTA ? $f->copia_e_cola : null,
        ];
    }

    /**
     * Driver + credencial da plataforma, ou recusa (fail-closed).
     *
     *  - Produção sem a credencial completa: recusa, qualquer que seja o driver.
     *  - O container recusa `PIX_DRIVER=fake` em produção e driver não
     *    implementado (F5-05; `AppServiceProvider`), e o `FakePixDriver` se
     *    recusa de novo se for instanciado direto.
     *  - Driver real sem a credencial completa: recusa em qualquer ambiente.
     *
     * @return array{PixDriver, array<string, mixed>}
     */
    private function emissor(): array
    {
        $cfg = (array) config('superadmin.faturamento.pix', []);
        $completa = filled($cfg['client_id'] ?? null) && filled($cfg['client_secret'] ?? null) && filled($cfg['chave'] ?? null);

        if (app()->isProduction() && ! $completa) {
            throw CredencialNaoConfiguradaException::plataforma();
        }

        $driver = $this->container->make(PixDriver::class);
        if ($driver->nome() !== 'fake' && ! $completa) {
            throw CredencialNaoConfiguradaException::plataforma();
        }

        return [$driver, [
            'psp' => (string) ($cfg['psp'] ?? $driver->nome()),
            'client_id' => $cfg['client_id'] ?? null,
            'client_secret' => $cfg['client_secret'] ?? null,
            'chave' => $cfg['chave'] ?? null,
            'ambiente' => (string) ($cfg['ambiente'] ?? 'homologacao'),
        ]];
    }

    /** @param  array<string, mixed>  $credencial */
    private function emitir(Assinatura $assinatura, string $competencia, float $preco, Carbon $vencimento, PixDriver $driver, array $credencial): FaturaPlataforma
    {
        return DB::transaction(function () use ($assinatura, $competencia, $preco, $vencimento, $driver, $credencial) {
            $txid = Str::lower(Str::random(32));

            // Insert ANTES do PSP: a linha ocupa a chave (assinatura, competência)
            // e uma execução concorrente esbarra no índice em vez de também
            // registrar cobrança no PSP. Falha do PSP desfaz a linha, e o
            // próximo run tenta de novo.
            $fatura = FaturaPlataforma::query()->create([
                'assinatura_id' => $assinatura->id,
                'tenant_account_id' => $assinatura->tenant_account_id,
                'empresa_id' => $assinatura->empresa_id,
                'plano_id' => $assinatura->plano_id,
                'competencia' => $competencia,
                'valor' => $preco,
                'vencimento' => $vencimento->toDateString(),
                'situacao' => FaturaPlataforma::ABERTA,
                'txid' => $txid,
                'psp' => $driver->nome(),
            ]);

            // A cobrança vale até o fim da carência: pagar no último dia dela
            // ainda evita a suspensão.
            $expira = max(3600, (int) now()->diffInSeconds(
                $vencimento->copy()->addDays(Assinatura::carenciaDias())->endOfDay(),
            ));
            $emissao = $driver->criarCobranca(['txid' => $txid, 'valor' => $preco, 'expira_segundos' => $expira], $credencial);

            $fatura->forceFill([
                'copia_e_cola' => $emissao['copia_e_cola'],
                'qrcode' => $emissao['qrcode'] ?? null,
            ])->save();

            $this->auditoria->registrar(
                acao: 'fatura.emitida',
                empresaId: $assinatura->empresa_id,
                entidade: 'plataforma_faturas',
                entidadeId: $fatura->id,
                depois: ['competencia' => $competencia, 'valor' => $preco, 'vencimento' => $vencimento->toDateString(), 'assinatura_id' => $assinatura->id],
            );

            return $fatura;
        });
    }

    private function registrarSemPreco(Assinatura $assinatura, string $competencia): void
    {
        Log::warning('Fatura da plataforma não emitida: plano sem preço.', [
            'assinatura_id' => $assinatura->id,
            'plano_id' => $assinatura->plano_id,
            'competencia' => $competencia,
        ]);
        $this->auditoria->registrar(
            acao: 'fatura.sem_preco',
            empresaId: $assinatura->empresa_id,
            entidade: 'assinaturas',
            entidadeId: $assinatura->id,
            depois: ['competencia' => $competencia, 'plano_id' => $assinatura->plano_id],
            motivo: 'Plano sem preço mensal: nenhuma fatura emitida.',
        );
    }

    /** Pagou e não resta outra vencida em aberto: volta a ativa pela máquina de estados. */
    private function reativarSeQuitada(FaturaPlataforma $fatura): void
    {
        $assinatura = Assinatura::withoutTenant()->lockForUpdate()->find($fatura->assinatura_id);
        if (! $assinatura || ! in_array($assinatura->situacao(), [SituacaoAssinatura::EM_ATRASO, SituacaoAssinatura::SUSPENSA], true)) {
            return;
        }

        $restaVencida = FaturaPlataforma::query()
            ->where('assinatura_id', $assinatura->id)
            ->where('situacao', FaturaPlataforma::ABERTA)
            ->where('vencimento', '<', now()->toDateString())
            ->exists();
        if ($restaVencida) {
            return;
        }

        $this->ciclo->transicionar($assinatura, SituacaoAssinatura::ATIVA, 'retorno:fatura', "fatura {$fatura->competencia} paga");
    }
}
