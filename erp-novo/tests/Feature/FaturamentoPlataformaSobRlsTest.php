<?php

namespace Tests\Feature;

use App\Domain\Saas\FaturamentoPlataforma;
use App\Domain\Tenant\ConexaoDeOwner;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PIE P2-A-05 (parte 3) no Postgres de verdade.
 *
 * O job de faturamento roda no console e o retorno do PSP é público: os dois
 * sem envelope de tenant, onde o runtime (`erp_app`) lê ZERO assinaturas. Aqui
 * se prova que eles enxergam (owner), que a duplicidade é barrada pelo BANCO e
 * que o runtime não tem como escrever numa fatura.
 *
 * `DatabaseTransactions` nas duas conexões: o cenário é gravado pela de owner,
 * a mesma que `ConexaoDeOwner` usa, e tudo some no rollback. Para provar a RLS
 * (e não só o isolamento entre conexões), a leitura "como runtime" é feita na
 * MESMA transação com `SET LOCAL ROLE erp_app`.
 */
class FaturamentoPlataformaSobRlsTest extends TestCase
{
    use DatabaseTransactions;

    /** As duas conexões só existem no portão Postgres; em sqlite o teste é pulado. */
    protected function connectionsToTransact(): array
    {
        return config('database.default') === 'pgsql' ? ['pgsql', 'pgsql_owner'] : [config('database.default')];
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS é específico do PostgreSQL; pulado em '.DB::connection()->getDriverName().'.');
        }
        config()->set('superadmin.faturamento.vencimento_dias', 10);
        config()->set('superadmin.faturamento.pix.webhook_secret', 'segredo-c3');
        config()->set('superadmin.faturamento.pix.webhook_hmac_secret', null);
    }

    private function inserir(string $tabela, array $linha): int
    {
        $agora = now();

        return DB::connection('pgsql_owner')->table($tabela)->insertGetId($linha + ['created_at' => $agora, 'updated_at' => $agora]);
    }

    /** @return array{empresa:int, assinatura:int} */
    private function revenda(float $preco, string $status = 'ativa'): array
    {
        $marca = fake()->uuid();
        $grupo = $this->inserir('grupos', ['descricao' => "C3 {$marca}", 'ativo' => true]);
        $tenant = $this->inserir('tenant_accounts', ['legal_name' => "C3 {$marca}", 'status' => 'active']);
        $empresa = $this->inserir('empresas', ['grupo_id' => $grupo, 'razao_social' => "C3 {$marca}", 'ativo' => true]);
        $this->inserir('tenant_companies', [
            'tenant_account_id' => $tenant, 'empresa_id' => $empresa, 'status' => 'APPROVED',
            'approved_at' => now(), 'ownership_evidence_ref' => 'teste:c3',
        ]);
        $plano = $this->inserir('planos', ['slug' => "c3-{$marca}", 'nome' => 'Plano C3', 'preco_mensal' => $preco, 'ativo' => true]);
        $assinatura = $this->inserir('assinaturas', [
            'empresa_id' => $empresa, 'tenant_account_id' => $tenant, 'plano_id' => $plano,
            'status' => $status, 'inicio' => '2026-01-01', 'em_atraso_desde' => $status === 'em_atraso' ? now()->subDays(3)->toDateString() : null,
        ]);

        return ['empresa' => $empresa, 'assinatura' => $assinatura];
    }

    /** Conta como a role do runtime, na MESMA transação do owner (onde o cenário existe). */
    private function contarComoRuntime(string $tabela, int $id): int
    {
        $owner = DB::connection('pgsql_owner');
        $owner->statement('SET LOCAL ROLE erp_app');
        try {
            return (int) $owner->table($tabela)->where('id', $id)->count();
        } finally {
            $owner->statement('RESET ROLE');
        }
    }

    private function faturasDa(int $assinatura): \Illuminate\Support\Collection
    {
        return DB::connection('pgsql_owner')->table('plataforma_faturas')->where('assinatura_id', $assinatura)->get();
    }

    public function test_job_emite_como_owner_e_rerun_nao_duplica(): void
    {
        $r = $this->revenda(249.90);

        // Pré-condição que dá sentido ao teste: o runtime, sozinho, não vê o contrato.
        $this->assertSame(0, $this->contarComoRuntime('assinaturas', $r['assinatura']));

        $this->artisan('saas:fatura:emitir', ['--competencia' => '2026-12'])->assertSuccessful();
        $this->artisan('saas:fatura:emitir', ['--competencia' => '2026-12'])->assertSuccessful();

        $faturas = $this->faturasDa($r['assinatura']);
        $this->assertCount(1, $faturas, 'rerun do job não duplica');
        $this->assertSame('249.90', (string) $faturas[0]->valor);
        $this->assertSame('aberta', $faturas[0]->situacao);
    }

    public function test_banco_recusa_segunda_fatura_da_mesma_competencia(): void
    {
        $r = $this->revenda(100);
        ConexaoDeOwner::executar(fn () => app(FaturamentoPlataforma::class)->faturar('2026-12'));
        $f = $this->faturasDa($r['assinatura'])->first();

        $recusado = false;
        try {
            DB::connection('pgsql_owner')->transaction(fn () => DB::connection('pgsql_owner')->table('plataforma_faturas')->insert([
                'assinatura_id' => $f->assinatura_id, 'plano_id' => $f->plano_id, 'competencia' => '2026-12',
                'valor' => 1, 'vencimento' => '2026-12-11', 'situacao' => 'aberta', 'txid' => 'duplicada-'.$f->id, 'psp' => 'fake',
            ]));
        } catch (UniqueConstraintViolationException) {
            $recusado = true;
        }
        $this->assertTrue($recusado, 'unique(assinatura_id, competencia) no banco');
        $this->assertCount(1, $this->faturasDa($r['assinatura']));
    }

    /** A revenda não marca a própria fatura como paga: o runtime só tem SELECT. */
    public function test_runtime_nao_escreve_em_fatura(): void
    {
        $negado = null;
        try {
            DB::transaction(fn () => DB::table('plataforma_faturas')->where('id', -1)->update(['situacao' => 'paga']));
        } catch (QueryException $e) {
            $negado = $e->getCode();
        }
        $this->assertSame('42501', $negado, 'permission denied para erp_app');
    }

    public function test_retorno_baixa_uma_vez_e_reativa_pela_maquina_de_estados(): void
    {
        $r = $this->revenda(80, 'em_atraso');
        ConexaoDeOwner::executar(fn () => app(FaturamentoPlataforma::class)->faturar(now()->format('Y-m')));
        $f = $this->faturasDa($r['assinatura'])->first();

        foreach ([1, 2] as $_) {
            $this->withHeader('X-Webhook-Token', 'segredo-c3')->postJson('/api/superadmin/faturas/retorno', [
                'txid' => $f->txid, 'valor' => 80, 'e2eid' => 'E2E-C3',
            ])->assertOk()->assertJsonPath('data.situacao', 'paga');
        }

        $owner = DB::connection('pgsql_owner');
        $this->assertSame('paga', $owner->table('plataforma_faturas')->where('id', $f->id)->value('situacao'));
        $this->assertSame('ativa', $owner->table('assinaturas')->where('id', $r['assinatura'])->value('status'));
        $this->assertSame(1, $owner->table('assinatura_eventos')->where('assinatura_id', $r['assinatura'])
            ->whereRaw('detalhes::text like ?', ['%retorno:fatura%'])->count(), 'uma transição, mesmo com o retorno reentregue');
        $this->assertSame(1, $owner->table('platform_audit_logs')->where('acao', 'fatura.paga')->where('entidade_id', $f->id)->count());
    }

    public function test_minhas_faturas_enxerga_pela_conexao_de_owner(): void
    {
        $a = $this->revenda(120);
        $b = $this->revenda(300);
        ConexaoDeOwner::executar(fn () => app(FaturamentoPlataforma::class)->faturar('2026-12'));
        $fa = $this->faturasDa($a['assinatura'])->first();

        $this->assertSame(0, $this->contarComoRuntime('plataforma_faturas', $fa->id), 'sem envelope o runtime não vê');

        $minhas = app(FaturamentoPlataforma::class)->daEmpresa($a['empresa']);
        $this->assertCount(1, $minhas);
        $this->assertSame($fa->id, $minhas[0]['id']);
        $this->assertNotContains($this->faturasDa($b['assinatura'])->first()->id, array_column($minhas, 'id'));
    }
}
