<?php

namespace Tests\Migration;

use App\Etl\Migrators\ComplementosMigrator;
use App\Etl\Migrators\PedidosMigrator;
use App\Etl\Support\MigrationContext;
use App\Models\Empresa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * O ETL classifica as flags da condição de pagamento na carga (PIE rodada 4, D2).
 *
 * As migrations que classificam `pix_online` (29/10) e `aceita_na_entrega`/
 * `disponivel_app` (21/11) rodam ANTES do `etl:run`, com a tabela vazia. Se o
 * migrator não aplicar a mesma regra, a carga real entra com tudo desligado:
 * o app não gera PIX e nenhum entregador conclui entrega. Os dois migrators
 * gravam `condicaopagamentos` (o primeiro a rodar vence), então os dois são
 * cobertos.
 */
class CondicaoPagamentoClassificacaoEtlTest extends TestCase
{
    use RefreshDatabase;

    private string $legadoConn = 'legado_teste';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set("database.connections.{$this->legadoConn}", [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::connection($this->legadoConn)->getPdo();
    }

    public static function migrators(): array
    {
        return ['pedidos' => [PedidosMigrator::class], 'complementos' => [ComplementosMigrator::class]];
    }

    #[DataProvider('migrators')]
    public function test_carga_classifica_pix_porta_e_app_pelo_nome(string $classe): void
    {
        $empresa = Empresa::factory()->create();
        $leg = DB::connection($this->legadoConn);

        $leg->statement('create table condicaopagamentos (id integer, grupo_id integer, descricao text, num_parcelas integer, intervalo integer, dias_primeira integer, ativo text, created_at text)');
        $leg->table('condicaopagamentos')->insert([
            ['id' => 1, 'grupo_id' => $empresa->grupo_id, 'descricao' => 'PIX', 'num_parcelas' => 1, 'intervalo' => 0, 'dias_primeira' => 0, 'ativo' => '1'],
            ['id' => 2, 'grupo_id' => $empresa->grupo_id, 'descricao' => 'Dinheiro', 'num_parcelas' => 1, 'intervalo' => 0, 'dias_primeira' => 0, 'ativo' => '1'],
            ['id' => 3, 'grupo_id' => $empresa->grupo_id, 'descricao' => '30 dias', 'num_parcelas' => 1, 'intervalo' => 30, 'dias_primeira' => 30, 'ativo' => '1'],
            ['id' => 4, 'grupo_id' => $empresa->grupo_id, 'descricao' => 'Cartão 3x', 'num_parcelas' => 3, 'intervalo' => 30, 'dias_primeira' => 30, 'ativo' => '1'],
        ]);
        // Tabelas mínimas para cada migrator chegar ao bloco de condições.
        $leg->statement('create table condicaopagamentoparcelas (id integer, condicaopagamento_id integer, dias integer, percentualvalor real, created_at text)');
        $leg->statement('create table pedidooperacaos (id integer, grupo_id integer, descricao text, ativo integer)');
        $leg->statement('create table pedidosituacaos (id integer, grupo_id integer, descricao text, fechadoconcluido integer, fechadocancelado integer, entregafinalizada integer, entregacancelada integer, ativo integer)');
        $leg->statement('create table pedidos (id integer, empresa_id integer, grupo_id integer, cliente_id integer, pedidooperacao_id integer, pedidosituacao_id integer, condicaopagamento_id integer, entregasetor_id integer, atendenteuser_id integer, entregadoruser_id integer, datahora text, datahoraacao text, entregaurgente integer, entregataxa real, entregatrocopara real, valorvenda real, valordesconto real, observacao text, fechadoconcluido integer)');

        (new $classe)->migrar(new MigrationContext(conexaoLegado: $this->legadoConn));

        $flags = fn (int $id) => array_map('boolval', (array) DB::table('condicaopagamentos')
            ->where('id', $id)->first(['pix_online', 'aceita_na_entrega', 'disponivel_app']));

        $this->assertSame(['pix_online' => true, 'aceita_na_entrega' => true, 'disponivel_app' => true], $flags(1), 'PIX migrado sem pix_online: o app não gera a cobrança');
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => true, 'disponivel_app' => true], $flags(2));
        // A prazo: fora do app por padrão (crédito exige aprovação).
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => false, 'disponivel_app' => false], $flags(3));
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => true, 'disponivel_app' => false], $flags(4));
    }
}
