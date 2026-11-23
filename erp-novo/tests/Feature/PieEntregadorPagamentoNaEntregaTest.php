<?php

namespace Tests\Feature;

use App\Domain\Caixa\MaloteService;
use App\Domain\Estoque\EstoqueService;
use App\Domain\Financeiro\ReconciliacaoFinanceira;
use App\Domain\Logistica\JornadaService;
use App\Domain\Pedido\EfeitoPedido;
use App\Domain\Pedido\PedidoService;
use App\Domain\Satelite\SituacaoValeGas;
use App\Models\Caixa\ContaMovimento;
use App\Models\Cliente\Cliente;
use App\Models\Empresa;
use App\Models\Estoque\Setor;
use App\Models\Financeiro\CondicaoPagamento;
use App\Models\Financeiro\Financeiro;
use App\Models\Pedido\Pedido;
use App\Models\Pedido\PedidoComprovacao;
use App\Models\Pedido\PedidoSituacao;
use App\Models\Produto\Produto;
use App\Models\Satelite\ValeGas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * PIE P2-C-03 / P2-C-02 / P2-C-13 — pagamento na entrega e "Fechar o dia"
 * (decisão do dono, 21/11).
 *
 * O payload é o LITERAL da fila multipart do app (`entrega.service.ts`): tudo
 * texto, mais os arquivos e o `Idempotency-Key` gerado no aparelho.
 */
class PieEntregadorPagamentoNaEntregaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $entregador;

    private PedidoSituacao $pendente;

    private Setor $setor;

    private Produto $produto;

    private CondicaoPagamento $dinheiro;

    private CondicaoPagamento $pix;

    private CondicaoPagamento $prazo3x;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->empresa = Empresa::factory()->create();
        $g = $this->empresa->grupo_id;
        $this->entregador = User::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $g]);
        $this->setor = Setor::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $g]);
        $this->produto = Produto::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $g, 'preco_venda' => 100]);
        app(EstoqueService::class)->entrada($this->setor->id, $this->produto->id, 100, 10);
        $this->pendente = PedidoSituacao::factory()->efeito(EfeitoPedido::PENDENTE)->create(['grupo_id' => $g]);
        PedidoSituacao::factory()->efeito(EfeitoPedido::CONCLUIDO)->create(['grupo_id' => $g]);

        $cond = fn (string $d, bool $aVista, bool $naEntrega, int $parcelas = 1) => CondicaoPagamento::create([
            'grupo_id' => $g, 'descricao' => $d, 'a_vista' => $aVista, 'aceita_na_entrega' => $naEntrega,
            'num_parcelas' => $parcelas, 'intervalo_dias' => 30, 'dias_primeira' => $aVista ? 0 : 30, 'ativo' => true,
        ]);
        $this->dinheiro = $cond('Dinheiro', true, true);
        $this->pix = $cond('PIX na maquininha', true, true);
        // Combinada no pedido e NÃO aceita na porta: crédito que o escritório aprova.
        $this->prazo3x = $cond('Boleto 3x', false, false, 3);
    }

    private function pedido(?CondicaoPagamento $condicao = null): Pedido
    {
        $cliente = Cliente::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);

        return app(PedidoService::class)->criar([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'cliente_id' => $cliente->id, 'pedidosituacao_id' => $this->pendente->id, 'setor_id' => $this->setor->id,
            'entregador_user_id' => $this->entregador->id, 'condicaopagamento_id' => $condicao?->id,
        ], [['produto_id' => $this->produto->id, 'quantidade' => 1]]);
    }

    /** @param array<string,string> $pagamento campos novos, como texto (FormData) */
    private function concluir(Pedido $p, array $pagamento, ?string $chave = null)
    {
        // `withHeaders` acumula entre requests do mesmo teste: sem limpar, o
        // "reenvio sem chave" levaria a chave do envio anterior.
        $this->defaultHeaders = [];
        $headers = ['Accept' => 'application/json'];
        if ($chave !== null) {
            $headers['Idempotency-Key'] = $chave;
        }

        return $this->actingAs($this->entregador, 'sanctum')
            ->withHeaders($headers)
            ->post("/api/app/v1/entregador/pedidos/{$p->id}/concluir", $pagamento + [
                'recebido_por' => 'Ana',
                'latitude' => '-25.39',
                'longitude' => '-51.46',
                'foto' => UploadedFile::fake()->image('abc.jpg'),
            ]);
    }

    private function titulo(Pedido $p): ?Financeiro
    {
        return Financeiro::query()->where('origem', 'pedido')->where('origem_id', $p->id)->where('cancelado', false)->first();
    }

    private function vale(string $codigo, float $valor = 100): ValeGas
    {
        return ValeGas::query()->create([
            'empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id,
            'codigo' => $codigo, 'valor' => $valor, 'validade' => now()->addMonth()->toDateString(),
            'situacao' => SituacaoValeGas::PAGO->value,
        ]);
    }

    private function efeito(Pedido $p): EfeitoPedido
    {
        return $p->fresh()->load('situacao')->situacao->efeito;
    }

    public function test_forma_trocada_na_porta_troca_a_condicao_antes_de_gerar_o_titulo(): void
    {
        // Combinou boleto em 3x; na porta pagou em dinheiro. O título tem de
        // nascer à vista (1 parcela), não em 3 boletos para quem já pagou.
        $p = $this->pedido($this->prazo3x);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '100', 'troco' => '0'])
            ->assertCreated();

        $this->assertSame($this->dinheiro->id, (int) $p->fresh()->condicaopagamento_id);
        $this->assertSame(1, $this->titulo($p)->parcelas()->count());
        $comp = PedidoComprovacao::where('pedido_id', $p->id)->sole();
        $this->assertSame($this->prazo3x->id, (int) $comp->condicao_combinada_id, 'a trilha guarda a combinada');
        $this->assertEquals(100, $comp->valor_recebido);
    }

    public function test_troco_e_calculado_e_gravado(): void
    {
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '150', 'troco' => '50.00'])
            ->assertCreated();

        $comp = PedidoComprovacao::where('pedido_id', $p->id)->sole();
        $this->assertEquals(100, $comp->valor_devido);
        $this->assertEquals(150, $comp->valor_recebido);
        $this->assertEquals(50, $comp->troco);
        $this->assertNull($comp->condicao_combinada_id, 'mesma forma: não há troca para registrar');
    }

    public function test_troco_que_nao_fecha_e_recusado(): void
    {
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '150', 'troco' => '40'])
            ->assertStatus(422)->assertJsonValidationErrors('troco');
        $this->assertSame(EfeitoPedido::PENDENTE, $this->efeito($p));
    }

    public function test_forma_nao_aceita_na_entrega_da_422_e_nada_muda(): void
    {
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->prazo3x->id, 'valor_recebido' => '0'])
            ->assertStatus(422)->assertJsonValidationErrors('condicaopagamento_id');

        $this->assertSame(EfeitoPedido::PENDENTE, $this->efeito($p));
        $this->assertSame($this->dinheiro->id, (int) $p->fresh()->condicaopagamento_id);
        $this->assertSame(0, PedidoComprovacao::where('pedido_id', $p->id)->count());
        $this->assertNull($this->titulo($p));
        $this->assertSame([], Storage::disk('local')->allFiles("entregas/{$p->empresa_id}/{$p->id}"));
    }

    public function test_forma_combinada_que_nao_e_aceita_na_porta_tambem_da_422(): void
    {
        // O pedido nasceu em "Boleto 3x": repetir a combinada não dribla a regra.
        $p = $this->pedido($this->prazo3x);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->prazo3x->id, 'valor_recebido' => '0'])
            ->assertStatus(422)->assertJsonValidationErrors('condicaopagamento_id');
    }

    public function test_sem_forma_ou_sem_valor_recebido_da_422(): void
    {
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['valor_recebido' => '100'])->assertStatus(422)->assertJsonValidationErrors('condicaopagamento_id');
        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id])->assertStatus(422)->assertJsonValidationErrors('valor_recebido');
        $this->assertSame(EfeitoPedido::PENDENTE, $this->efeito($p));
    }

    public function test_recebido_menor_que_o_devido_da_422(): void
    {
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '99.99'])
            ->assertStatus(422)->assertJsonValidationErrors('valor_recebido');
        $this->assertSame(EfeitoPedido::PENDENTE, $this->efeito($p));
    }

    public function test_condicao_de_outro_grupo_ou_inativa_da_422(): void
    {
        $outra = Empresa::factory()->create();
        $alheia = CondicaoPagamento::create(['grupo_id' => $outra->grupo_id, 'descricao' => 'Dinheiro', 'a_vista' => true, 'aceita_na_entrega' => true, 'ativo' => true]);
        $inativa = CondicaoPagamento::create(['grupo_id' => $this->empresa->grupo_id, 'descricao' => 'Cheque', 'a_vista' => true, 'aceita_na_entrega' => true, 'ativo' => false]);
        $p = $this->pedido($this->dinheiro);

        foreach ([$alheia, $inativa] as $c) {
            $this->concluir($p, ['condicaopagamento_id' => (string) $c->id, 'valor_recebido' => '100'])
                ->assertStatus(422)->assertJsonValidationErrors('condicaopagamento_id');
        }
    }

    public function test_reenvio_com_a_mesma_chave_nao_duplica_titulo_nem_resgate_de_vale(): void
    {
        $p = $this->pedido($this->dinheiro);
        $vale = $this->vale('VG-REENVIO', 100);
        $payload = ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '0', 'troco' => '0', 'vale_gas_codigo' => 'VG-REENVIO'];
        $chave = '3b9d2f1a-6c4e-4e8b-9f21-7a5c0d3e1b42';

        $primeira = $this->concluir($p, $payload, $chave)->assertCreated();
        $segunda = $this->concluir($p, $payload, $chave)->assertCreated();
        // E o reenvio SEM chave (fila de app antigo) também não refaz nada.
        $this->concluir($p, $payload)->assertOk();

        $this->assertSame($primeira->json('data.comprovacao_id'), $segunda->json('data.comprovacao_id'));
        $this->assertSame(1, PedidoComprovacao::where('pedido_id', $p->id)->count());
        $this->assertSame(1, Financeiro::where('origem', 'pedido')->where('origem_id', $p->id)->count());
        $vale->refresh();
        $this->assertSame(SituacaoValeGas::UTILIZADO, $vale->situacao);
        $this->assertSame($p->id, (int) $vale->pedido_id);
        $this->assertSame(1, DB::table('pedido_comprovacoes')->where('vale_gas_id', $vale->id)->count());
    }

    public function test_vale_ja_resgatado_em_outro_pedido_da_422_e_a_conclusao_e_desfeita(): void
    {
        $this->vale('VG-UNICO', 100);
        $a = $this->pedido($this->dinheiro);
        $b = $this->pedido($this->dinheiro);
        $payload = ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '0', 'vale_gas_codigo' => 'VG-UNICO'];

        $this->concluir($a, $payload)->assertCreated();
        $this->concluir($b, $payload)->assertStatus(422)->assertJsonValidationErrors('vale_gas_codigo');

        $this->assertSame(EfeitoPedido::PENDENTE, $this->efeito($b));
        $this->assertSame($a->id, (int) ValeGas::where('codigo', 'VG-UNICO')->value('pedido_id'));
    }

    public function test_vale_cobre_parte_e_o_resto_e_cobrado_em_maos(): void
    {
        $this->vale('VG-PARCIAL', 60);
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '30', 'vale_gas_codigo' => 'VG-PARCIAL'])
            ->assertStatus(422)->assertJsonValidationErrors('valor_recebido');
        // O 422 desfaz o resgate: o vale continua bom para a tentativa certa.
        $this->assertSame(SituacaoValeGas::PAGO, ValeGas::where('codigo', 'VG-PARCIAL')->first()->situacao);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '50', 'troco' => '10', 'vale_gas_codigo' => 'VG-PARCIAL'])
            ->assertCreated();
        $comp = PedidoComprovacao::where('pedido_id', $p->id)->sole();
        $this->assertEquals(40, $comp->valor_devido);
        $this->assertEquals(10, $comp->troco);
    }

    /** @return array{aberto: float, baixado: float} soma das parcelas do título do pedido */
    private function saldoDoTitulo(Pedido $p): array
    {
        $parcelas = $this->titulo($p)->parcelas()->get();

        return [
            'aberto' => round((float) $parcelas->where('baixado', false)->sum('valor'), 2),
            'baixado' => round((float) $parcelas->where('baixado', true)->sum('valor_efetivado'), 2),
        ];
    }

    private function aBaixarNoMalote(Pedido $p): float
    {
        $d = app(MaloteService::class)->conferir($this->empresa->id, today()->toDateString(), today()->toDateString());

        return (float) collect($d['pedidos'])->firstWhere('pedido_id', $p->id)['valor_a_baixar'];
    }

    /** E1 (decisão do dono 22/11): o título é baixado na parte do vale, sem caixa. */
    public function test_vale_parcial_baixa_o_titulo_na_parte_do_vale_e_o_malote_cobra_so_o_em_maos(): void
    {
        $this->vale('VG-BAIXA', 60);
        $p = $this->pedido($this->dinheiro);
        $payload = ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '40', 'troco' => '0', 'vale_gas_codigo' => 'VG-BAIXA'];
        $chave = '0f1e2d3c-4b5a-4968-8776-655443322110';

        $this->concluir($p, $payload, $chave)->assertCreated();
        // Reenvio com a chave e sem ela (fila de app antigo): nada baixa de novo.
        $this->concluir($p, $payload, $chave)->assertCreated();
        $this->concluir($p, $payload)->assertOk();

        $this->assertSame(['aberto' => 40.0, 'baixado' => 60.0], $this->saldoDoTitulo($p));
        $this->assertSame(2, $this->titulo($p)->parcelas()->count());
        $this->assertEquals(PedidoComprovacao::where('pedido_id', $p->id)->sole()->valor_devido, $this->aBaixarNoMalote($p));
        // O vale já entrou no caixa pelo título dele: aqui não há lançamento.
        $this->assertSame(0, ContaMovimento::query()->count());
        // A divisão preserva Σ parcelas = título; a baixa tem valor e data.
        $this->assertSame([], app(ReconciliacaoFinanceira::class)
            ->divergencias($this->empresa->id, today()->toDateString(), today()->toDateString())->all());
    }

    public function test_vale_que_cobre_o_pedido_inteiro_quita_o_titulo(): void
    {
        $this->vale('VG-INTEIRO', 150);
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '0', 'vale_gas_codigo' => 'VG-INTEIRO'])
            ->assertCreated();

        // Excedente do vale não vira crédito: quita os 100 do pedido e só.
        $this->assertSame(['aberto' => 0.0, 'baixado' => 100.0], $this->saldoDoTitulo($p));
        $this->assertEquals(0, $this->aBaixarNoMalote($p));
    }

    public function test_pedido_com_vale_ainda_pode_ser_cancelado(): void
    {
        $cancelado = PedidoSituacao::factory()->efeito(EfeitoPedido::CANCELADO)->create(['grupo_id' => $this->empresa->grupo_id]);
        $this->vale('VG-CANCELA', 60);
        $p = $this->pedido($this->dinheiro);
        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '40', 'vale_gas_codigo' => 'VG-CANCELA'])
            ->assertCreated();

        // Sem reabrir a parte do vale, o estorno do título recusaria ("parcela baixada").
        app(PedidoService::class)->mudarSituacao($p->fresh(), $cancelado->id, null);

        $this->assertSame(EfeitoPedido::CANCELADO, $this->efeito($p));
        $this->assertNull($this->titulo($p));
    }

    public function test_vale_nao_pago_e_recusado_na_conclusao(): void
    {
        $vale = $this->vale('VG-EMITIDO');
        $vale->forceFill(['situacao' => SituacaoValeGas::EMITIDO->value])->save();
        $p = $this->pedido($this->dinheiro);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '0', 'vale_gas_codigo' => 'VG-EMITIDO'])
            ->assertStatus(422)->assertJsonValidationErrors('vale_gas_codigo');
    }

    public function test_pedido_pago_pelo_app_nao_troca_de_forma_e_nao_cobra_na_porta(): void
    {
        $pixApp = CondicaoPagamento::create(['grupo_id' => $this->empresa->grupo_id, 'descricao' => 'Pix (app)', 'a_vista' => true, 'pix_online' => true, 'ativo' => true]);
        $p = $this->pedido($pixApp);
        $pix = app(\App\Domain\Cobranca\PixService::class);
        $cobranca = $pix->criarCobrancaPedido($p);
        $pix->processarWebhook(['txid' => $cobranca->txid, 'valor' => (float) $cobranca->valor]);

        $this->concluir($p, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '100'])
            ->assertStatus(422)->assertJsonValidationErrors('condicaopagamento_id');

        // A combinada (mesmo sem "aceita na entrega": não é forma de porta) com
        // nada em mãos: o dinheiro já está no banco.
        $this->concluir($p, ['condicaopagamento_id' => (string) $pixApp->id, 'valor_recebido' => '0'])->assertCreated();
        $this->assertEquals(0, PedidoComprovacao::where('pedido_id', $p->id)->sole()->valor_devido);
    }

    public function test_condicoes_da_porta_listam_so_as_aceitas_na_entrega(): void
    {
        $ids = collect($this->actingAs($this->entregador, 'sanctum')
            ->getJson('/api/app/v1/entregador/condicoes-pagamento')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->dinheiro->id, $this->pix->id], $ids);
    }

    public function test_lista_de_pedidos_traz_a_forma_combinada(): void
    {
        $p = $this->pedido($this->pix);

        $item = collect($this->actingAs($this->entregador, 'sanctum')
            ->getJson('/api/app/v1/entregador/pedidos')->assertOk()->json('data'))->firstWhere('id', $p->id);

        $this->assertSame($this->pix->id, $item['condicaopagamento_id']);
        $this->assertSame('PIX na maquininha', $item['condicao']);
        $this->assertFalse($item['pago_online']);
    }

    public function test_fechar_o_dia_soma_o_dinheiro_em_maos_por_forma_e_lista_as_abertas(): void
    {
        app(JornadaService::class)->iniciar($this->entregador, null, null, 1000);
        $a = $this->pedido($this->dinheiro);
        $b = $this->pedido($this->dinheiro);
        $c = $this->pedido($this->pix);
        $aberto = $this->pedido($this->dinheiro);

        $this->concluir($a, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '150', 'troco' => '50'])->assertCreated();
        $this->concluir($b, ['condicaopagamento_id' => (string) $this->dinheiro->id, 'valor_recebido' => '100'])->assertCreated();
        $this->concluir($c, ['condicaopagamento_id' => (string) $this->pix->id, 'valor_recebido' => '100'])->assertCreated();

        $d = $this->actingAs($this->entregador, 'sanctum')->getJson('/api/app/v1/entregador/fechamento')->assertOk()->json('data');

        $forma = collect($d['por_forma'])->keyBy('condicao_id');
        $this->assertEquals(200, $forma[$this->dinheiro->id]['em_maos']);
        $this->assertSame(2, $forma[$this->dinheiro->id]['entregas']);
        $this->assertEquals(100, $forma[$this->pix->id]['em_maos']);
        $this->assertEquals(300, $d['total_em_maos']);
        $this->assertSame([$aberto->id], collect($d['entregas_abertas'])->pluck('id')->all());
        $this->assertSame(1000, $d['jornada']['km_inicial']);
    }

    public function test_encerrar_com_entrega_aberta_exige_confirmacao(): void
    {
        app(JornadaService::class)->iniciar($this->entregador, null, null, 1000);
        $this->pedido($this->dinheiro);

        $this->actingAs($this->entregador, 'sanctum')
            ->postJson('/api/app/v1/entregador/jornada/encerrar', ['km_final' => 1050])
            ->assertStatus(422);
        $this->assertNotNull(app(JornadaService::class)->jornadaAtiva($this->entregador->id), 'sem confirmação a jornada segue aberta');

        $this->actingAs($this->entregador, 'sanctum')
            ->postJson('/api/app/v1/entregador/jornada/encerrar', ['km_final' => 1050, 'confirmar_pendencias' => true])
            ->assertOk()->assertJsonPath('data.km_final', 1050);
    }

    public function test_condicao_ganha_os_dois_campos_no_cadastro_do_painel(): void
    {
        $user = User::factory()->create(['empresa_id' => $this->empresa->id, 'grupo_id' => $this->empresa->grupo_id]);

        $this->actingAs($user, 'sanctum')
            ->putJson("/api/admin/cadastros/condicoes-pagamento/{$this->prazo3x->id}", [
                'descricao' => $this->prazo3x->descricao, 'aceita_na_entrega' => true, 'disponivel_app' => true,
            ])->assertOk();

        $this->prazo3x->refresh();
        $this->assertTrue($this->prazo3x->aceita_na_entrega);
        $this->assertTrue($this->prazo3x->disponivel_app);
    }

    public function test_classificacao_inicial_liga_a_porta_para_a_vista_e_formas_de_porta_e_desliga_o_app_para_a_prazo(): void
    {
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => true, 'disponivel_app' => true], CondicaoPagamento::classificacaoInicial('À vista', true));
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => true, 'disponivel_app' => false], CondicaoPagamento::classificacaoInicial('Cartão de crédito 3x', false));
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => false, 'disponivel_app' => false], CondicaoPagamento::classificacaoInicial('A prazo 30 dias', false));
        $this->assertSame(['pix_online' => false, 'aceita_na_entrega' => false, 'disponivel_app' => false], CondicaoPagamento::classificacaoInicial('Fiado', false));
        $this->assertSame(['pix_online' => true, 'aceita_na_entrega' => true, 'disponivel_app' => true], CondicaoPagamento::classificacaoInicial('PIX', true));
    }
}
