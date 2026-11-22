<?php

namespace Tests\Feature;

use App\Domain\Saas\RecursoCatalogo;
use App\Http\Middleware\RecursoPorRota;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * PIE P2-A-03 — toda rota tem decisão de licença EXPLÍCITA.
 *
 * O vazamento da rodada 2 (DRE por `financeiro/dre`, NFC-e por pedido, os apps
 * inteiros) não era um erro no mapa: era rota fora dele, e "fora do mapa" queria
 * dizer "núcleo" por omissão. Aqui a omissão reprova: rota nova sem linha em
 * `RecursoPorRota::CLASSIFICACAO` derruba a suíte, e quem a escreveu tem de
 * decidir se ela é núcleo, plataforma ou módulo do plano.
 *
 * Varre as rotas registradas E o manifesto (`database/api-manifest.json`): a
 * rota que entrou sem `api:manifest` não escapa por isso.
 */
class LicencaPorRotaGuardiaoTest extends TestCase
{
    /** @return list<string> URIs sem o método, das rotas vivas e do manifesto. */
    private function uris(): array
    {
        $vivas = collect(Route::getRoutes())->map(fn ($r) => $r->uri())
            ->filter(fn (string $u) => str_starts_with($u, 'api/'));

        $manifesto = collect(json_decode(file_get_contents(base_path('database/api-manifest.json')), true))
            ->map(fn (string $linha) => explode(' ', $linha, 2)[1]);

        return $vivas->merge($manifesto)->unique()->values()->all();
    }

    public function test_toda_rota_tem_decisao_de_licenca(): void
    {
        $uris = $this->uris();
        // Piso: se a leitura das rotas quebrar, o guardião não pode passar vazio.
        $this->assertGreaterThan(450, count($uris));

        $sem = array_values(array_filter($uris, fn (string $u) => RecursoPorRota::decisao($u) === null));

        $this->assertSame([], $sem,
            "Rota sem decisão de licença — classifique em RecursoPorRota::CLASSIFICACAO (nucleo, livre, plataforma ou recurso):\n"
            .implode("\n", $sem));
    }

    /** Decisão com erro de digitação ('nfe') seria uma porta que não barra nada. */
    public function test_toda_decisao_e_conhecida(): void
    {
        $validas = [...RecursoCatalogo::chaves(), 'nucleo', 'livre', 'plataforma'];
        $desconhecidas = [];

        foreach ($this->uris() as $uri) {
            foreach (explode(',', (string) RecursoPorRota::decisao($uri)) as $parte) {
                if ($parte !== '' && ! in_array($parte, $validas, true)) {
                    $desconhecidas[] = "{$uri} => {$parte}";
                }
            }
        }

        $this->assertSame([], $desconhecidas);
    }

    /** Os casos que vazavam na rodada 2, um a um. */
    public function test_portas_que_vazavam_agora_exigem_recurso(): void
    {
        $this->assertSame('relatorios_avancados', RecursoPorRota::decisao('api/admin/financeiro/dre'));
        $this->assertSame('crm', RecursoPorRota::decisao('api/admin/crm/mala-direta'));
        $this->assertSame('nfce', RecursoPorRota::decisao('api/admin/pedidos/{id}/emitir-nfce'));
        $this->assertSame('app_entregador,nfce', RecursoPorRota::decisao('api/app/v1/entregador/fiscal/emitir'));
        $this->assertSame('app_consumidor', RecursoPorRota::decisao('api/app/v1/pedidos/{id}/pagar'));
        $this->assertSame('marketplace', RecursoPorRota::decisao('api/app/v1/marketplace/empresas'));
        // Casa por segmento: um prefixo parecido não herda a decisão de outro.
        $this->assertNull(RecursoPorRota::decisao('api/admin/geografia'));
        $this->assertNull(RecursoPorRota::decisao('api/admin/financeiro/dre-novo'));
    }

    /**
     * PIE P2-A-05 parte 3 — a revenda suspensa precisa ver o que pagar, então
     * "Minhas faturas" nunca barra; as rotas de fatura da plataforma são da
     * plataforma (o retorno do PSP não tem tenant nenhum).
     */
    public function test_rotas_de_fatura_tem_decisao_explicita(): void
    {
        $this->assertSame('livre', RecursoPorRota::decisao('api/admin/assinatura/faturas'));
        $this->assertSame('plataforma', RecursoPorRota::decisao('api/superadmin/faturas'));
        $this->assertSame('plataforma', RecursoPorRota::decisao('api/superadmin/faturas/retorno'));
    }
}
