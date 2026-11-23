<?php

namespace Tests\Feature;

use App\Domain\Saas\LicencaService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * PIE P2-A-06 / P2-A-05 no Postgres de verdade, pela role do runtime.
 *
 * A assinatura é lida pela conexão de owner (`LicencaService`) e o job diário
 * roda no console: os dois caminhos que, sob RLS e sem envelope, leriam ZERO
 * linhas e negariam tudo (ou não venceriam nada) sem erro. Sqlite não tem RLS,
 * então só aqui isso é provado.
 *
 * Sem `RefreshDatabase`: o cenário é gravado pela conexão de owner, que commita
 * por conta própria (mesmo arranjo de `SuperAdminSobRlsTest`), e é apagado no
 * fim.
 */
class AssinaturaDoTenantSobRlsTest extends TestCase
{
    /** @var array<string, list<int>> tabela => ids criados, apagados no tearDown */
    private array $criados = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('RLS é específico do PostgreSQL; pulado em '.DB::connection()->getDriverName().'.');
        }
    }

    protected function tearDown(): void
    {
        $owner = DB::connection('pgsql_owner');
        foreach (['assinatura_eventos' => 'assinatura_id', 'assinaturas' => 'id', 'tenant_companies' => 'id',
            'plano_recurso' => 'plano_id', 'planos' => 'id', 'empresas' => 'id', 'tenant_accounts' => 'id', 'grupos' => 'id'] as $tabela => $coluna) {
            $chave = $tabela === 'assinatura_eventos' ? 'assinaturas' : ($tabela === 'plano_recurso' ? 'planos' : $tabela);
            if (! empty($this->criados[$chave])) {
                $owner->table($tabela)->whereIn($coluna, $this->criados[$chave])->delete();
            }
        }
        parent::tearDown();
    }

    private function inserir(string $tabela, array $linha): int
    {
        $agora = now();
        $id = DB::connection('pgsql_owner')->table($tabela)->insertGetId($linha + ['created_at' => $agora, 'updated_at' => $agora]);
        $this->criados[$tabela][] = $id;

        return $id;
    }

    /** @return array{tenant:int, matriz:int, filial:int, plano:int} */
    private function rede(): array
    {
        $marca = fake()->uuid();
        $grupo = $this->inserir('grupos', ['descricao' => "B1 {$marca}", 'ativo' => true]);
        $tenant = $this->inserir('tenant_accounts', ['legal_name' => "B1 {$marca}", 'status' => 'active']);
        $ids = [];
        foreach (['matriz', 'filial'] as $papel) {
            $ids[$papel] = $this->inserir('empresas', ['grupo_id' => $grupo, 'razao_social' => "B1 {$papel} {$marca}", 'ativo' => true]);
            $this->inserir('tenant_companies', [
                'tenant_account_id' => $tenant, 'empresa_id' => $ids[$papel], 'status' => 'APPROVED',
                'approved_at' => now(), 'ownership_evidence_ref' => 'teste:b1',
            ]);
        }
        $plano = $this->inserir('planos', ['slug' => "b1-{$marca}", 'nome' => 'Essencial B1', 'preco_mensal' => 1, 'ativo' => true]);
        DB::connection('pgsql_owner')->table('plano_recurso')->insert(['plano_id' => $plano, 'recurso_chave' => 'nfce']);

        return ['tenant' => $tenant, 'matriz' => $ids['matriz'], 'filial' => $ids['filial'], 'plano' => $plano];
    }

    public function test_filial_herda_a_assinatura_do_tenant_sob_rls(): void
    {
        $r = $this->rede();
        $assinatura = $this->inserir('assinaturas', [
            'empresa_id' => $r['matriz'], 'tenant_account_id' => $r['tenant'], 'plano_id' => $r['plano'],
            'status' => 'ativa', 'inicio' => now()->subDay()->toDateString(),
        ]);

        // Pré-condição que dá sentido ao teste: o runtime, sozinho, não enxerga o contrato.
        $this->assertSame(0, DB::table('assinaturas')->where('id', $assinatura)->count());

        $licenca = app(LicencaService::class);
        $licenca->invalidar();
        $this->assertTrue($licenca->recursoHabilitado('nfce', $r['filial']), 'a filial herda nfce do tenant');
        $this->assertTrue($licenca->recursoHabilitado('nfce', $r['matriz']));
        $this->assertFalse($licenca->recursoHabilitado('crm', $r['filial']));
    }

    /**
     * E2 (decisão de 22/11): a porta do só-leitura depende de ENXERGAR a
     * cancelada. Pelo runtime ela é invisível — se o estado fosse lido por ele,
     * a cancelada voltaria a gravar sem erro nenhum.
     */
    public function test_cancelada_deixa_a_filial_so_leitura_sob_rls(): void
    {
        $r = $this->rede();
        $cancelada = $this->inserir('assinaturas', [
            'empresa_id' => $r['matriz'], 'tenant_account_id' => $r['tenant'], 'plano_id' => $r['plano'],
            'status' => 'cancelada', 'inicio' => now()->subMonth()->toDateString(), 'fim' => now()->subDay()->toDateString(),
        ]);
        $this->assertSame(0, DB::table('assinaturas')->where('id', $cancelada)->count());

        $licenca = app(LicencaService::class);
        $licenca->invalidar();
        $this->assertTrue($licenca->nucleoSomenteLeitura($r['filial']), 'a filial herda o só-leitura do tenant');
        $this->assertSame('assinatura_cancelada', $licenca->bloqueio(null, $r['filial'])['motivo']);
        // E a nota iniciada continua: o plano contratado (com nfce) segue visível.
        $this->assertContains('nfce', $licenca->estado($r['filial'])['plano_recursos']);
    }

    /** Aceite P2-A-05 no banco: o job do console enxerga e vence o trial de ontem. */
    public function test_job_diario_vence_trial_sob_rls(): void
    {
        $r = $this->rede();
        $trial = $this->inserir('assinaturas', [
            'empresa_id' => $r['matriz'], 'tenant_account_id' => $r['tenant'], 'plano_id' => $r['plano'],
            'status' => 'trial', 'inicio' => now()->subDays(15)->toDateString(), 'trial_ate' => now()->subDay()->toDateString(),
        ]);

        $this->artisan('saas:assinatura:ciclo')
            ->expectsOutputToContain("#{$trial}: trial -> suspensa")
            ->assertSuccessful();

        $owner = DB::connection('pgsql_owner');
        $this->assertSame('suspensa', $owner->table('assinaturas')->where('id', $trial)->value('status'));
        $this->assertTrue($owner->table('assinatura_eventos')->where('assinatura_id', $trial)->exists(), 'transição deixou trilha');
        $this->assertFalse(app(LicencaService::class)->recursoHabilitado('nfce', $r['filial']));
    }
}
