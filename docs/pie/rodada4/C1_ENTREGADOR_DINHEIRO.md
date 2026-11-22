# C1 — Entregador: dinheiro na rua (PIE rodada 4, onda 3)

Decisões do dono de 21/11: **1. pagamento na entrega** (P2-C-03, fecha P2-C-02)
e **2. "Fechar o dia"** (P2-C-13). Sem commit (o coordenador faz).

## 0. Campos novos da condição de pagamento — PRONTO para a C2

`aceita_na_entrega` e `disponivel_app` existem, estão no `$fillable`/casts, no
CRUD genérico e na tela do painel. A C2 já pode consumir `disponivel_app`.

| O quê | Onde |
|---|---|
| Migration (aditiva, default da coluna `false`, classificação inicial no `up`) | `database/migrations/2026_11_21_000100_condicao_pagamento_entrega_e_app.php` |
| `$fillable`, casts e a regra de classificação inicial | `app/Models/Financeiro/CondicaoPagamento.php:21-38`, casts `:66-67` |
| CRUD genérico (`/api/admin/cadastros/condicoes-pagamento`) | `app/Domain/Apoio/CadastroApoioRegistry.php:59-62` |
| Painel: Configurações › Financeiro › Condições de Pagamento ("Aceita na entrega", "Disponível no app") | `frontend/src/features/configuracoes/ConfiguracoesPage.tsx:108-109` |
| Revenda nova (catálogo inicial): "À vista" liga os dois, "A prazo 30 dias" desliga os dois | `app/Domain/Saas/CatalogoInicialRevenda.php:72-75` |
| ETL: a carga roda DEPOIS da migration, com a tabela vazia — sem isto entraria tudo desligado e nenhum entregador concluiria entrega | `app/Etl/Migrators/PedidosMigrator.php:359`, `app/Etl/Migrators/ComplementosMigrator.php:400` |

**Regra da classificação inicial** (`CondicaoPagamento::classificacaoInicial`,
uma só, usada pela migration, pelo ETL e pelo catálogo):
- `aceita_na_entrega` = à vista **ou** nome com dinheiro/PIX/cartão/débito/crédito;
- `disponivel_app` = à vista (desligado para a prazo).

Depois dela quem manda é o cadastro do tenant. Nenhuma constante de revenda.

## 1. Pagamento na entrega (P2-C-03 + P2-C-02)

### Contrato da conclusão
`POST /api/app/v1/entregador/pedidos/{id}/concluir` (multipart, mesmo formulário
da fila offline, mesma `Idempotency-Key`) ganha:

| Campo | Regra |
|---|---|
| `condicaopagamento_id` | obrigatório; do grupo do pedido, ativo e `aceita_na_entrega` |
| `valor_recebido` | obrigatório; ≥ devido |
| `troco` | opcional; se vier, tem de ser `recebido − devido` ao centavo |
| `vale_gas_codigo` | opcional; resgatado na mesma transação |

`devido = valor_venda − valor do vale` (mínimo 0) para condição à vista; **0** para
pedido já pago pelo app e para condição a prazo (o título parcela o valor
inteiro; a prazo com `valor_recebido ≠ 0` → 422, pagamento parcial/"entrada" não
foi aprovado).

### Decisões, arquivo:linha
- **Campos opcionais no controller, exigência no serviço** —
  `AppEntregadorController.php:400-408`. O reenvio de uma conclusão que já valeu
  (inclusive fila de app antigo, sem os campos) continua devolvendo a
  comprovação existente com 200, em vez de 422.
- **Ordem dentro da transação** — `EntregaService.php:121-200`: lock do pedido →
  "já concluído por mim" devolve o existente (P2-C-05) → pedido fora de aberto →
  422 explícito (`:152-157`) → `registrarPagamento` (`:160`) **antes** de gravar
  foto/assinatura → comprovação → `mudarSituacao`. Qualquer 422 desfaz tudo,
  inclusive o resgate do vale e o arquivo no disco.
- **Troca de condição antes do título** — `EntregaService.php:208-292`
  (`registrarPagamento`). Grava `condicaopagamento_id` no pedido antes do
  `mudarSituacao`, que gera o título pela condição: o título já nasce na forma
  efetiva e o `MaloteService` (que agrupa pela condição do pedido) soma pela
  forma real sem mudança nenhuma nele. A combinada fica em
  `pedido_comprovacoes.condicao_combinada_id` (trilha). **O preço não é
  recalculado** pela condição nova.
- **Pedido pago pelo app** — não troca de forma (422) e não exige
  `aceita_na_entrega` na combinada: o dinheiro já está no banco e o título nasce
  baixado pelo `PagamentoOnlineDoPedido`.
- **Dinheiro em centavos** (`round(x*100)`), comparação inteira.
- **Vale Gás** — `ValeGasService::motivoRecusa` (`ValeGasService.php:80`) é a
  regra única (só PAGO e na validade), usada pela consulta
  `vale-gas/verificar` (`AppSolicitacaoController.php:274-278`) e pelo resgate;
  `ValeGasService::resgatar` (`:97`) faz `lockForUpdate` e marca `UTILIZADO` +
  `pedido_id` + `utilizado_em` na transação da conclusão.
- **Onde fica o registro** — colunas novas em `pedido_comprovacoes`
  (`2026_11_21_000200_pedido_comprovacao_pagamento_na_entrega.php`):
  `condicaopagamento_id`, `condicao_combinada_id`, `valor_devido`,
  `valor_recebido`, `troco`, `vale_gas_id`. A tabela já tinha RLS por linha.
  Model: `app/Models/Pedido/PedidoComprovacao.php`.
- **Lista de pedidos do app** passa a trazer `condicaopagamento_id`, `condicao`
  e `pago_online` (este só consultado para pedido em aberto) —
  `AppEntregadorController.php:268-276`.
- **Formas da porta** — `GET /api/app/v1/entregador/condicoes-pagamento`
  (`AppEntregadorController.php:149`, rota `routes/api.php:909`).

### App do entregador
- Tela de conclusão: escolha da forma (só as da revenda; travada em "pago pelo
  app"), Vale Gás com "Conferir vale", valor recebido com o devido no rótulo e o
  troco calculado — `src/app/(app)/pedido/[id]/concluir.tsx`.
- Lógica pura e testada: `src/helpers/pagamentoNaEntrega.ts` (centavos, devido,
  troco, erros espelhando o servidor; pendências do fechamento).
- `EntregaService.Concluir` manda os campos no MESMO formulário da fila
  (`src/services/entrega.service.ts`), e `filaMultipart.test.ts` agora prova que
  o reenvio leva forma/recebido/troco/vale iguais.
- **Defeito achado de passagem (corrigido):** `VendaService.VerificarValeGas`
  estava tipado como `{ data }`, mas o núcleo HTTP já desembrulha; a tela
  `vale-gas.tsx` fazia `setVale(r.data)` → `undefined`, e o vale **bom nunca
  aparecia** na tela de verificação. `src/services/venda.service.ts:125-131`,
  `src/app/(app)/vale-gas.tsx:33`.

## 2. "Fechar o dia" (P2-C-13)

- `GET /api/app/v1/entregador/fechamento` — `AppEntregadorController.php:170`,
  rota `routes/api.php:907`. Devolve entregas abertas, dinheiro em mãos por
  forma (`Σ recebido − troco` das conclusões **da jornada ativa**, ou do dia sem
  jornada; conclusão de pedido depois cancelado não entra), total e a jornada
  (km inicial).
- `POST jornada/encerrar` com entrega em aberto só passa com
  `confirmar_pendencias: true` — `AppEntregadorController.php:116-134`. Sem isso,
  422 com a contagem.
- App: tela nova `src/app/(app)/fechar-dia.tsx` (registrada em
  `src/app/(app)/_layout.tsx`): dinheiro por forma, abertas, ações paradas na
  fila (`quantidadePendente()` do aparelho), km final (validado ≥ inicial).
  Com pendência, confirmação explícita ("Encerrar mesmo assim"). "Encerrar" do
  Início e do Perfil agora abre essa tela (`inicio.tsx:45-46`, `perfil.tsx:27-28`).
- **Encerramento automático de jornada esquecida: NÃO entrou** (era opcional).
  Ver pendências.
- Carga/vasilhame por veículo: fora, por decisão.

## 3. Provas

### Backend (sqlite) — `tests/Feature/PieEntregadorPagamentoNaEntregaTest.php`, 19 testes
Payload literal do app (texto, multipart, `Idempotency-Key`). Cobre: troca de
forma antes do título (Boleto 3x → Dinheiro = 1 parcela), troco calculado e
troco que não fecha, forma não aceita (pedida e combinada), sem forma, sem
recebido, recebido menor, condição de outro grupo/inativa, **reenvio com a mesma
chave e sem chave sem duplicar título nem resgate de vale**, vale já resgatado
noutro pedido (422 e conclusão desfeita), vale parcial (422 desfaz o resgate),
vale não pago, pago pelo app, lista de formas, lista de pedidos, "Fechar o
dia", encerrar exige confirmação, cadastro do painel grava os dois campos,
classificação inicial.

Testes antigos ajustados para mandar a forma (antes concluíam sem pagamento):
`PieEntregadorConclusaoReenvioTest`, `EntregaP7Test`, `PieEntregadorCampoTest`.

**Com e sem a correção** (script `scratchpad/c1/sabotar.sh`: sabota a linha,
roda o filtro, restaura do backup):

| Correção removida | Resultado |
|---|---|
| troca da condição antes do título (`EntregaService.php:276`) | 1 falha |
| checagem `aceita_na_entrega` (`:237`) | 2 falhas |
| resgate do vale (`:249`) | 4 falhas |
| recebido ≥ devido (`:262`) | 2 falhas |
| troco confere (`:269`) | 1 falha |
| confirmação ao encerrar (`AppEntregadorController.php:126`) | 1 falha |
| campos no `$fillable` (`CondicaoPagamento.php:22`) | 1 falha |
| restaurado | **19/19** |

### Postgres real (RLS) — `tests/Feature/PagamentoNaEntregaSobRlsTest.php`
`DatabaseTransactions`, runtime `erp_app`, envelope ligado. Revenda criada pelo
superadmin → entregador com fronteira SaaS entra pelo app → lista de formas traz
só "À vista" (condição por grupo legível pelo token do app) → "A prazo" 422 →
"À vista" recebido 150 / troco 30 → 201 → "Fechar o dia" relê a comprovação pela
policy (total 120, sem abertas) → o dono vê o pedido concretizado.
- Adicionado ao filtro `test:pgsql-rls` em `erp-novo/composer.json`.
- Banco `pie_c1_rls`: filtro inteiro **39/39**, 0 pulados (`--fail-on-skipped`).
- Sem a classificação no catálogo inicial (`CatalogoInicialRevenda.php:73,75`)
  → **falha** em "a condição de grupo é legível pelo token do app"; restaurado → passa.
- Nota: o teste cria o platform admin com `papel = 'dono'` porque a migration da
  C3 (`2026_11_21_000300_papel_do_admin_da_plataforma`) faz o default ser
  `suporte`, que não cria revenda.

### Apps e SPA
- App do entregador: `npx vitest run` **49/49** (era 44; +5 de
  `pagamentoNaEntrega.test.ts`, e `filaMultipart.test.ts` reforçado);
  `npx tsc --noEmit` limpo.
- SPA: `npx vitest run` **206/206**. `npx tsc --noEmit` acusa 3 erros, **todos em
  `src/features/superadmin/SaEmpresasPage.tsx`** (trabalho em curso da C3); nada
  meu.
- `php artisan api:manifest` regenerado (627 endpoints).
- `node scripts/pie-costura.mjs`: 0 chamadas sem rota, 0 métodos divergentes;
  as duas rotas novas têm consumidor.

### Suíte PHP inteira (sqlite, árvore compartilhada com C2/C3 em andamento)
**2189 passed, 11 failed, 39 skipped** (943 s). As 11 falhas não são da C1:
- `ApiContratoDriftTest` (2): rotas `termos-app`/`app/v1/termos` (C2) fora do
  manifesto e `GET admin/assinatura/faturas` (C3) sem permissão declarada;
- `TableClassificationManifestTest`: `plataforma_faturas` (C3);
- `FaturamentoPlataformaSobRlsTest` (5) e `FaturamentoPlataformaTest` (2),
  `SuperAdmin… suporte ve revendas` (1): faturamento/papéis da C3.

Todos os testes da C1 e os que tocam o que mudei passaram
(`PieEntregadorPagamentoNaEntregaTest`, `PieEntregadorConclusaoReenvioTest`,
`EntregaP7Test`, `PieEntregadorCampoTest`, `MigradoresModulosTest`, testes de
ETL, `ProvisionamentoRevendaTest`). `PagamentoNaEntregaSobRlsTest` é pulado em
sqlite e passa no Postgres (acima).

## 4. Pendências

1. **Vale Gás × título do pedido.** O vale é resgatado e o `valor_devido` em
   mãos desconta o vale, mas o título do pedido continua nascendo pelo valor
   cheio na condição escolhida. Quem baixa a parte coberta pelo vale (que já foi
   paga pelo título do próprio vale) é decisão contábil — hoje o malote mostraria
   o valor cheio para aquele pedido. Recomendação: condição "Vale Gás" própria
   por tenant, ou baixa parcial do título contra o vale na conclusão.
2. **App antigo instalado.** Sem os campos, a conclusão de pedido EM ABERTO dá
   422 ("Informe como o cliente pagou") — fail-closed, como decidido. O reenvio
   de conclusão que já valeu continua 200. O APK precisa ir junto do deploy.
3. **Revenda sem nenhuma forma marcada** não conclui entrega (a tela avisa e
   manda pedir ao escritório). Para a Dubena a migration/ETL classifica pelo
   nome; vale conferir a lista em homologação depois da carga.
4. **Encerramento automático de jornada esquecida** não implementado (opcional).
   Exige limiar por tenant, comando agendado e o trait `EnxergaAtravesDaRls`.
5. **`pix_online` não é preenchido pelo ETL** (só pela migration de 29/10, que
   roda com a tabela vazia) — mesma armadilha que resolvi para os dois campos
   novos; fora do meu escopo, registro para quem for dono.
6. O preço não é recalculado quando a forma muda (preço por condição de
   `produto_condicao_precos` e alçada de desconto ficam com o valor vendido).
7. Pagamento parcial / "entrada" na porta e vasilhame recolhido: não aprovados.

## 5. Arquivos

Criados:
- `erp-novo/database/migrations/2026_11_21_000100_condicao_pagamento_entrega_e_app.php`
- `erp-novo/database/migrations/2026_11_21_000200_pedido_comprovacao_pagamento_na_entrega.php`
- `erp-novo/tests/Feature/PieEntregadorPagamentoNaEntregaTest.php`
- `erp-novo/tests/Feature/PagamentoNaEntregaSobRlsTest.php`
- `app-entregador/src/helpers/pagamentoNaEntrega.ts`
- `app-entregador/src/helpers/pagamentoNaEntrega.test.ts`
- `app-entregador/src/app/(app)/fechar-dia.tsx`
- `docs/pie/rodada4/C1_ENTREGADOR_DINHEIRO.md`

Alterados:
- `erp-novo/app/Models/Financeiro/CondicaoPagamento.php`
- `erp-novo/app/Models/Pedido/PedidoComprovacao.php`
- `erp-novo/app/Domain/Apoio/CadastroApoioRegistry.php`
- `erp-novo/app/Domain/Saas/CatalogoInicialRevenda.php`
- `erp-novo/app/Domain/Mobile/EntregaService.php`
- `erp-novo/app/Domain/Satelite/ValeGasService.php`
- `erp-novo/app/Etl/Migrators/PedidosMigrator.php`
- `erp-novo/app/Etl/Migrators/ComplementosMigrator.php`
- `erp-novo/app/Http/Controllers/Api/Mobile/AppEntregadorController.php`
- `erp-novo/app/Http/Controllers/Api/Mobile/AppSolicitacaoController.php`
- `erp-novo/routes/api.php` (só o grupo `entregador`)
- `erp-novo/database/api-manifest.json` (regenerado)
- `erp-novo/composer.json` (filtro `test:pgsql-rls`)
- `erp-novo/frontend/src/features/configuracoes/ConfiguracoesPage.tsx`
- `erp-novo/tests/Feature/PieEntregadorConclusaoReenvioTest.php`
- `erp-novo/tests/Feature/EntregaP7Test.php`
- `erp-novo/tests/Feature/PieEntregadorCampoTest.php`
- `app-entregador/src/types/types.ts`
- `app-entregador/src/services/entrega.service.ts`
- `app-entregador/src/services/jornada.service.ts`
- `app-entregador/src/services/venda.service.ts`
- `app-entregador/src/app/(app)/pedido/[id]/concluir.tsx`
- `app-entregador/src/app/(app)/vale-gas.tsx`
- `app-entregador/src/app/(app)/_layout.tsx`
- `app-entregador/src/app/(app)/(tabs)/inicio.tsx`
- `app-entregador/src/app/(app)/(tabs)/perfil.tsx`
- `app-entregador/src/helpers/filaMultipart.test.ts`

`mobile-shared/**`: não tocado.
