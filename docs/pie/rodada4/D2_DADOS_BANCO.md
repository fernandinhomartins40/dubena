# D2 — Dados e banco (PIE rodada 4, onda 4)

Escopo: pendências de A2, C1/C2, C5 e C3 registradas em `docs/pie/rodada4/`.
Sem commit (o coordenador faz). Sem rota nova, sem `api:manifest`.

## 1. RLS em `condicaopagamento_parcelas` (pendência da A2)

**Quem grava, conferido lendo o fluxo:** só o ETL —
`ComplementosMigrator::parcelasCondicaoPagamento` (`app/Etl/Migrators/ComplementosMigrator.php:434`),
pela conexão `pgsql_owner` (`MigrationContext::novo()`, padrão `pgsql_owner`). Não
há model, rota, tela da SPA nem seeder que leia ou escreva a tabela. Os outros
lugares que a citam (`TenantLegacyGroupConfigurationProtector:132,167`,
`PreservaIdsDoLegado:178`, `config/saas_table_classification.php`) são o pós-carga
e o mapa de FKs, não escritores do runtime.

**Correção:** migration nova
`erp-novo/database/migrations/2026_11_22_0d2100_rls_em_condicaopagamento_parcelas.php`,
a mesma regra da `2026_11_20_000100_rls_nas_filhas_de_configuracao_por_grupo`
(filha visível se o pai for visível; `WITH CHECK` com `tenant_account_id IS NOT
DISTINCT FROM` o do pai). `ENABLE` + `FORCE`, `GRANT`, idempotente (não toca a
`tenant_isolation` do pós-carga) e `down()` que só remove a policy marcada por
ela. Migration separada, não a constante da de 20/11, porque aquela já rodou na
homologação e editá-la não alcançaria banco nenhum.

O escritor continua funcionando: o teste grava as parcelas como o ETL grava
(owner, sem chave de tenant) e o pós-carga continua podendo trocar a policy
(`DROP POLICY IF EXISTS` + a dele, mais estrita).

## 2. ETL preenche `pix_online` (C1 item 5)

`aceita_na_entrega` e `disponivel_app` **já** eram preenchidos pelo ETL desde a C1
(`PedidosMigrator.php:359`, `ComplementosMigrator.php:400`, via
`CondicaoPagamento::classificacaoInicial`). Faltava só `pix_online`.

- `app/Models/Financeiro/CondicaoPagamento.php:39-48`: a regra única passou a devolver
  também `pix_online` (nome contém "pix", o mesmo critério da migration de 29/10).
  Os dois migrators e o catálogo de revenda nova (`CatalogoInicialRevenda:73-75`)
  pegam o campo sem alteração própria. "À vista" do catálogo segue com PIX
  desligado (o nome não tem "pix"), como o comentário de lá exige.
- `database/migrations/2026_11_21_000100_condicao_pagamento_entrega_e_app.php:42`:
  `Arr::only(..., ['aceita_na_entrega','disponivel_app'])`. Sem isto, num banco
  onde essa migration ainda não rodou, ela passaria a reclassificar `pix_online`
  e desfaria o que o dono marcou no painel. Comportamento dela fica idêntico ao
  da C1 (confirmado no Postgres: PIX desmarcado à mão continuou desmarcado
  depois do `up`).
- `disponivel_app` desligado para a prazo: já era a regra (`disponivel_app = a_vista`).
  O teste de migrator agora prova isso também.

## 3. Salário-base do cargo sob `colaborador.remuneracao.*` (C5 item 2)

- `app/Domain/Apoio/CadastroApoioRegistry.php:82-84`: `cargos` ganha
  `'restritos' => ['salario_base' => 'colaborador.remuneracao']`.
- `app/Http/Controllers/Api/Admin/CadastroApoioController.php:77-106`:
  - sem `colaborador.remuneracao.view`, `salario_base` sai da resposta do
    `index`, do `store` e do `update` (`makeHidden`);
  - enviar `salario_base` sem `colaborador.remuneracao.edit` dá **403** (não
    descarta em silêncio: campo engolido parece salvo e não está).
  - O resto do cadastro de cargos continua com `colaborador.*`.
- Lookup `/lookups/cargos` e o `with('cargo:id,descricao')` do colaborador já não
  expunham o salário (conferido). A SPA não tem campo de salário na aba de cargos,
  então nada muda na tela.

## 4. Migrations exercitadas no Postgres (C5 item 4, pendência da C3)

| Banco | O que rodou | Resultado |
|---|---|---|
| `pie_d2_rls` (limpo, `erp_app` no runtime) | `migrate` até o fim → `migrate:rollback --step=10` (todas as `2026_11_2x`) → `migrate` | 10/10 `down()` DONE; depois do rollback nenhuma das colunas/policies da onda (`aceita_na_entrega`, `disponivel_app`, RLS das três filhas) restou; 10/10 `up()` de novo DONE |
| `pie_d2_c5` (superusuário, `migrate:fresh --seed` com o demo: 2 empresas, 4 papéis, 500 pedidos) | + 3 assinaturas (`em_atraso`, `suspensa`, `ativa`), 4 condições e 1 parcela; rollback `--step=10` → migrate | DONE nos dois sentidos. Assinaturas: `inadimplente,inadimplente,ativa` após o down e `em_atraso,em_atraso,ativa` após o up. Condições classificadas: PIX/Dinheiro porta+app, "30 dias" nada, "Cartão 3x" só porta. A parcela sobreviveu ao ciclo |
| `pie_d2_c5` | `RhPermissoesSensiveisTest` inteiro em Postgres (inclui `test_migracao_preserva_quem_lancava_e_poupa_o_gerente`, que roda o `up()` da migration de permissões do C5 duas vezes com papéis reais) | 7/7 passed, 59 asserções. O `group by`/`having count(distinct …)` roda no Postgres |

Nada quebrou; nenhuma correção foi necessária nos `down()`.

Observação (não é defeito, é o desenho): o `down()` da
`2026_11_20_000200_assinatura_do_tenant` leva `suspensa` para `inadimplente`, e o
`up()` seguinte a traz como `em_atraso`. O ciclo de ida e volta perde a
distinção "suspensa"; o job diário a recalcula pela carência.

O `down()` da migration de permissões do C5 é vazio de propósito (como a de
09/09): as chaves ficam inertes depois do rollback do código.

## 5. Provas (cada teste falha sem a correção)

| Correção | Teste | Sem a correção |
|---|---|---|
| RLS em `condicaopagamento_parcelas` | `RlsCoberturaTest::test_parcelas_da_condicao_de_pagamento_tem_rls_pela_migration` (Pg, já no filtro do `test:pgsql-rls`) | migration revertida no banco: `Failed asserting that 0 is identical to 1` (sem RLS forçada). Reaplicada: passa |
| ETL preenche `pix_online` | `tests/Migration/CondicaoPagamentoClassificacaoEtlTest.php` (os dois migrators, por data provider) | linha `pix_online` removida da regra: 2 falhas "PIX migrado sem pix_online: o app não gera a cobrança". Restaurada: passa |
| Regra única | `PieEntregadorPagamentoNaEntregaTest::test_classificacao_inicial_…` (atualizado para os três campos + caso "PIX") | — |
| Salário só com remuneração (leitura) | `RhPermissoesSensiveisTest::test_salario_base_do_cargo_exige_remuneracao` | `restritos` removido do registry: "array does not have the key 'salario_base'" falha. Restaurado: passa |
| Salário só com remuneração (escrita) | mesmo teste | guarda de escrita desligada: `Failed asserting that 200 is identical to 403` no PUT do Gerente. Restaurada: passa |

Portões finais:

- Pg/RLS (filtro do `composer test:pgsql-rls` + meus testes, que estão dentro de
  `RlsCoberturaTest`), banco `pie_d2_rls` recriado do zero: **48 passed, 0 falhas,
  0 pulados** (`--fail-on-skipped`).
- Suíte PHP inteira em sqlite: ver §7.

## 6. Pendências

- **Homologação não consultada.** Se o pós-carga já rodou lá, a migration nova é
  no-op (a `tenant_isolation` dele existe). `pix_online` das condições já
  carregadas não muda: o ETL só preenche numa carga nova.
- A policy nova, como a das outras filhas, supõe que o ETL rode com um owner que
  não sofre o `FORCE` (superusuário nos composes). Se algum dia `pgsql_owner`
  deixar de ser superusuário, o ETL já pararia antes, em `condicaopagamentos`,
  cuja policy legada também exige `app.grupo_id`.
- A migration de 29/10 continua com seu próprio `LIKE '%pix%'`: já rodou e tem o
  mesmo critério; não foi reescrita.
- O `composer.json` foi alterado por outro agente durante a onda (filtro do
  portão). Meu teste Pg novo está em `RlsCoberturaTest`, que já faz parte do filtro.

## 7. Suíte sqlite

`php artisan test` (sqlite, 1135 s): **2221 passed, 3 failed, 49 skipped**. As três
falhas são de arquivos que outros agentes alteravam durante a execução
(`ValeGasService`, `PieEntregadorPagamentoNaEntregaTest`, faturas da plataforma).
Nenhuma toca o que mudei:

- `OperacaoDaPlataformaTest::segunda_via_nova_em_producao_sem_credencial_recusa` (D1)
- `PieEntregadorConclusaoReenvioTest::reenvio_com_a_mesma_chave_devolve_a_primeira_resposta…` (`UnableToListContents`, disco de teste)
- `PieEntregadorPagamentoNaEntregaTest::pedido_com_vale_ainda_pode_ser_cancelado` (teste novo de outro agente)

Rodadas de novo depois, as três classes inteiras: **36 passed, 0 falhas**.

## Arquivos

Criados:
- `erp-novo/database/migrations/2026_11_22_0d2100_rls_em_condicaopagamento_parcelas.php`
- `erp-novo/tests/Migration/CondicaoPagamentoClassificacaoEtlTest.php`
- `docs/pie/rodada4/D2_DADOS_BANCO.md`

Alterados:
- `erp-novo/app/Models/Financeiro/CondicaoPagamento.php`
- `erp-novo/database/migrations/2026_11_21_000100_condicao_pagamento_entrega_e_app.php`
- `erp-novo/app/Domain/Apoio/CadastroApoioRegistry.php`
- `erp-novo/app/Http/Controllers/Api/Admin/CadastroApoioController.php`
- `erp-novo/tests/Feature/RlsCoberturaTest.php`
- `erp-novo/tests/Feature/RhPermissoesSensiveisTest.php`
- `erp-novo/tests/Feature/PieEntregadorPagamentoNaEntregaTest.php` (só o teste da regra)

Bancos locais criados: `pie_d2_rls`, `pie_d2_c5` (só `pie_d2_*`).
