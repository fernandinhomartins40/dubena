# E1 — Vale Gás × título e relatório de comissões (onda 5, 22/11)

Duas decisões do dono de 22/11. Nada commitado; nenhuma rota nova, nenhuma
migration, `routes/api.php` e `api:manifest` intocados.

## 1. Vale Gás: baixa parcial do título na conclusão

### O que estava errado

Na conclusão da entrega o vale é resgatado e o `valor_devido` em mãos já
desconta o vale, mas o título do pedido nascia pelo valor cheio. O malote
(`MaloteService::conferir`, que soma as parcelas em aberto) cobrava do
entregador também a parte paga com o vale.

### O que foi feito

| Decisão | Onde |
|---|---|
| Caminho de baixa parcial **existente** reaproveitado: a divisão de parcela do recebimento parcial (`separarRecebimentoParcial`, PIE P2-D-16) e a porta única `BaixaService::baixar`. Novo método público só junta os dois **sem** `movimentar()`: o dinheiro do vale já entrou quando o título do próprio vale foi baixado, e lançar de novo no caixa contaria a mesma receita duas vezes | `erp-novo/app/Domain/Caixa/CaixaService.php:216` (`quitarSemMovimento`) |
| Distribui o valor do vale pelas parcelas abertas do título do pedido, em ordem de número, em centavos. Vale maior que o pedido quita o título e o excedente não vira crédito. Origem registrada como `vale_gas:{id}` | `erp-novo/app/Domain/Satelite/ValeGasService.php:134` (`abaterNoTitulo`) |
| Chamado em `concluir()` **depois** de `mudarSituacao` (é ele que cria o título) e dentro da mesma transação do resgate: se a baixa falhar, o vale volta a PAGO | `erp-novo/app/Domain/Mobile/EntregaService.php:186` |
| Idempotência: o reenvio da conclusão devolve a comprovação existente antes de chegar ao resgate (P2-C-05), então não baixa duas vezes. Coberto por teste com e sem `Idempotency-Key` | idem, linha ~140 (sem alteração) |
| **Regressão evitada:** o cancelamento de pedido concluído recusaria ("Título com parcela baixada") porque agora há parcela baixada. Antes de estornar o título, reabre as parcelas baixadas **sem** movimento de caixa de pedido que tem vale resgatado (mesma regra do `PagamentoOnlineDoPedido::aoCancelar`). A parte recebida em dinheiro e já baixada no malote segue a regra normal (estornar o caixa antes) | `ValeGasService.php:165` (`aoCancelarPedido`), `erp-novo/app/Domain/Pedido/PedidoService.php:250` |

"Fechar o dia" do app já usava `valor_devido` e não mudou.

### Provas

| Teste | Com | Sem a mudança |
|---|---|---|
| `PieEntregadorPagamentoNaEntregaTest::test_vale_parcial_baixa_o_titulo_na_parte_do_vale_e_o_malote_cobra_so_o_em_maos` — vale 60 em pedido 100: título com 40 aberto / 60 baixado, 2 parcelas depois de dois reenvios, malote `valor_a_baixar` = `valor_devido` (40), zero `ContaMovimento`, `ReconciliacaoFinanceira::divergencias` vazio | passa | **falha** (arrays diferentes: título 100 aberto) — chamada em `EntregaService` desativada com Edit |
| `…::test_vale_que_cobre_o_pedido_inteiro_quita_o_titulo` — vale 150 em pedido 100: título quitado, malote 0 | passa | **falha** |
| `…::test_pedido_com_vale_ainda_pode_ser_cancelado` | passa | **falha** com `aoCancelarPedido` desativado (`ValidationException` "parcela baixada") |
| `PagamentoNaEntregaSobRlsTest::test_vale_baixa_o_titulo_na_parte_coberta_e_o_malote_cobra_o_resto` — **Postgres + RLS real** (`erp_app`, banco limpo `pie_e1_rls`): revenda nova pelo superadmin, vale 50 em pedido 120, a parcela nova da divisão é aceita pela policy, o malote lido pelo painel dá 70 e o "Fechar o dia" dá 70 | passa | **falha** ("Failed asserting that 120 matches expected 70") |

O teste Pg entrou na classe existente (`cenario()` extraído do teste original,
que segue passando), já presente no filtro `test:pgsql-rls` do
`composer.json` — por isso a linha do `composer.json` não foi tocada.

## 2. Relatório de comissões exige `colaborador.remuneracao.view`

| Decisão | Onde |
|---|---|
| Mapa `PERMISSAO_EXTRA` (slug → chave além de `relatorio.view`), uma fonte só para as três portas | `erp-novo/app/Http/Controllers/Api/Admin/RelatorioController.php:236` |
| Rota dedicada `GET relatorios/comissoes` (JSON, `?formato=csv`, `?formato=pdf` passam todos por ela) | `RelatorioController.php:148` |
| Central por slug (`relatorios/{slug}`): mesma exigência. Hoje a rota dedicada vem antes no `routes/api.php` e captura `comissoes`, então isto é defesa para quando a ordem mudar | `RelatorioController.php:249` |
| Catálogo (`relatorios/catalogo`) omite o item sem a chave | `RelatorioController.php:285` |
| SPA: `RelatorioDef.permissao` + `relatoriosVisiveis(can)`; a central monta o select só com os visíveis | `erp-novo/frontend/src/features/relatorios/api.ts:16, 26, 47`; `RelatoriosPage.tsx:18` |

Outras saídas do dado procuradas: `RelatorioService::comissoes` só é chamado
pelo controller acima; a aba de comissões do colaborador já exigia a chave
(C5); `/me/...` extrato de remuneração é do próprio usuário (fora do recorte).

### Provas

| Teste | Com | Sem a mudança |
|---|---|---|
| `RelatorioComissoesPermissaoTest::test_gerente_padrao_toma_403_em_todas_as_saidas_e_nao_ve_no_catalogo` (papéis reais do `RbacSeeder`; confere que `vendas` segue no catálogo e acessível) | passa | **falha** sem o `autorizar` da rota (200 ≠ 403) e, à parte, **falha** sem o filtro do catálogo (true ≠ false) |
| `…::test_gerente_com_a_concessao_le` — JSON, CSV e PDF 200 e item no catálogo | passa | passa (Gerente já tinha `relatorio.view`) |
| vitest `frontend/src/features/relatorios/api.test.ts` — some sem a chave, aparece com ela | passa | **falha** com o filtro desativado |

## Execuções

- `php artisan test --filter=PieEntregadorPagamentoNaEntregaTest`: 22 passed.
- Pg (`pie_e1_rls`, migrado do zero como `pgsql_owner`): `PagamentoNaEntregaSobRlsTest` 2 passed.
- `RelatorioComissoesPermissaoTest|RhPermissoesSensiveisTest|Relatorio*`: 53 passed.
- SPA: vitest de `features/relatorios` 6 passed; `tsc --noEmit` limpo.
- Suíte PHP inteira (sqlite, 1062 s): **2227 passed, 0 falhas, 50 skipped** (os de Postgres/RLS).

## Pendências

1. **Vale no cancelamento.** O pedido cancelado reabre a parte do título que o
   vale quitou, mas o vale continua UTILIZADO (já era assim antes). Devolver o
   vale ao cliente (voltar a PAGO) é decisão do dono.
2. **Vale em pedido pago online:** o título nasce baixado pelo PIX/cartão e o
   vale não abate nada (não há parcela aberta). Combinação improvável; não
   tratada.
3. **Papéis personalizados** com `relatorio.view` e sem
   `colaborador.remuneracao.view` deixam de ver comissões. Conferir em
   homologação quem perde o acesso antes do deploy.
4. O teste da central por slug não exercita `mostrar()` para `comissoes`
   porque a rota dedicada a captura antes (ver §2).
