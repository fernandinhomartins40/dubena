# C3 — Plataforma comercial: papéis e faturamento (decisão 9, P2-A-05 parte 3)

Data: 2026-11-21. Agente C3. Nada foi commitado.

## Resumo

- **Papéis da plataforma (decisão 9).** O `platform_admin` agora tem `papel`:
  `dono` ou `suporte`. A autorização vale **por rota** do `/api/superadmin`, no
  backend, pelo middleware `plataforma.papel`. Os 20 admins que existiam no banco
  de teste viraram `dono` na migration. O 2FA não mudou: continua obrigatório
  antes do token de operação.
  - O **suporte** vê revendas, recursos, limites, planos, cidades, o dashboard e
    a auditoria. Ele também suspende e reativa, **com motivo obrigatório**.
  - O **dono** faz tudo isso e mais: cria revenda, mexe em assinatura, status,
    override, limite e plano, cuida do faturamento e da migração, e escreve no
    catálogo de cidades.
  - Um guardião varre as rotas vivas. Uma rota sem papel declarado reprova.
- **Faturamento da plataforma (P2-A-05, parte 3).** Há uma fatura mensal da revenda
  ao SaaS, na tabela nova `plataforma_faturas`:
  - é emitida pelo `PixDriver` do domínio `Cobranca`, com a credencial **da
    plataforma**;
  - o valor vem de `planos.preco_mensal`;
  - o banco garante a unicidade de (assinatura, competência);
  - a baixa vem pelo retorno do PSP e é idempotente;
  - a fatura vencida alimenta o ciclo da B1, e o pagamento reativa pela
    `CicloDeVidaAssinatura`;
  - em produção, sem a credencial da plataforma, a fatura **não é emitida**.
- **Telas.**
  - Superadmin: menu **Faturas**, só para o dono.
  - "Meu plano": novo cartão **Minhas faturas**, com o PIX copia-e-cola da fatura em aberto.
  - SPA do superadmin: esconde do suporte o que o backend barraria, e pede motivo para suspender e reativar.

## Decisões, com arquivo:linha

### Papéis

1. **Coluna `papel` em `platform_admins`.**
   - Migration: `erp-novo/database/migrations/2026_11_21_000300_papel_do_admin_da_plataforma.php:25,29`.
   - A coluna nasce com default `dono`. O Postgres aplica esse default às linhas existentes, e é assim que os admins atuais viram dono. Conferido em `pie_c3_rls`: `dono|20`.
   - Depois disso, o default passa a ser `suporte`. Admin criado sem papel declarado (por insert cru ou por seeder esquecido) nasce com o **menor** acesso.
   - Os seeders `SuperAdminSeeder` e `AcessoMigracaoSeeder` atribuem `dono` só ao admin **novo**. Rodar de novo não rebaixa ninguém.
   - `papel` fica fora do `$fillable` (`erp-novo/app/Models/Saas/PlatformAdmin.php:24-31`). É privilégio, como o `support` dos users.
2. **Middleware `PapelDaPlataforma`.**
   - Código: `erp-novo/app/Http/Middleware/PapelDaPlataforma.php:27`. Alias `plataforma.papel` em `bootstrap/app.php:74`.
   - Papel desconhecido ou ausente recebe 403. Nunca vira dono por omissão.
3. **Rotas** (`erp-novo/routes/api.php:1044-1121`, só o grupo superadmin).
   - `$todos` = `plataforma.papel:dono,suporte` (`:1063`). `$dono` = `plataforma.papel:dono` (`:1083`).
   - O cadastro do 2FA recebe `$todos`.
   - Ficam sem papel, por desenho, só duas rotas: `login` e `faturas/retorno` (o webhook do PSP). As duas estão na lista pública do guardião.
4. **O suporte lê planos e cidades.** A escrita nos dois é do dono. Ler não expõe nada que a tela de empresas já não mostre.
5. **O motivo é obrigatório ao suspender e ao reativar.**
   - `SuperAdmin/EmpresaController.php:35,44`: `required|min:3|max:500`.
   - O motivo vai para `platform_audit_logs.motivo` (`SuperAdminService::suspenderEmpresa/reativarEmpresa`).
   - O E2E `e2e/plataforma/acessos.spec.ts:173` já mandava `motivo`.
6. **`/me` devolve `papel`** (`SuperAdmin/AuthController.php:191`). A SPA usa esse campo para esconder ações. Quem decide continua sendo o backend.

### Faturamento

7. **Tabela `plataforma_faturas`** (`erp-novo/database/migrations/2026_11_21_000400_plataforma_faturas.php`).
   - `unique(assinatura_id, competencia)` (`:47`) e `txid` único.
   - Tem RLS canônica (`:60`), porque a tabela tem `empresa_id`.
   - **O runtime só tem SELECT** (`:67`, `REVOKE INSERT, UPDATE, DELETE`). Sem esse REVOKE, o `ALTER DEFAULT PRIVILEGES` daria escrita a uma tabela nova, e uma revenda poderia marcar a própria fatura como paga.
   - A tabela está classificada como TENANT em `config/saas_table_classification.php` e incluída no `GrantsSomenteLeituraTest`.
8. **Model sem `BelongsToTenant`** (`app/Models/Saas/FaturaPlataforma.php`).
   - Quem escreve é a plataforma, sem envelope, pela conexão de owner. O trait gravaria um tenant que não existe ali.
   - A revenda lê por `FaturamentoPlataforma::daEmpresa()`, que filtra pela assinatura do tenant da empresa (`Assinatura::daEmpresa`, da B1).
9. **`FaturamentoPlataforma`** (`erp-novo/app/Domain/Saas/FaturamentoPlataforma.php`).
   - `faturar()` (`:48`) cobre assinaturas `ativa` e `em_atraso`. Trial, suspensa e cancelada não são faturadas.
   - **Ordem dentro de `emitir()`** (`:242`):
     1. A linha é inserida **antes** da chamada ao PSP. Uma execução concorrente esbarra no índice único (`UniqueConstraintViolationException` → "já existente", `:85`) e não registra uma segunda cobrança no PSP.
     2. Se o PSP falha, a transação desfaz a linha, e o próximo run tenta de novo.
   - **Plano sem preço** (`preco_mensal <= 0`, `:70`):
     - não fatura;
     - deixa `Log::warning` e uma linha `fatura.sem_preco` na trilha;
     - aparece na saída do comando.
     - Não existe valor default.
   - **Emissor fail-closed** (`emissor()`, `:218`). São três travas:
     1. Em produção, sem `client_id`, `client_secret` e `chave` da plataforma, a emissão é recusada qualquer que seja o driver (`:223`).
     2. O container já recusa `PIX_DRIVER=fake` em produção e recusa driver não implementado (F5-05, `AppServiceProvider` binding `PixDriver`). Além disso, o `FakePixDriver` se recusa de novo se for instanciado direto.
     3. Driver real sem a credencial completa é recusado em qualquer ambiente (`:228`).
   - A exceção nova `CredencialNaoConfiguradaException::plataforma()` (`app/Domain/Integracao/CredencialNaoConfiguradaException.php:41`) **nunca** cai na credencial de uma revenda nem no `PIX_*` global.
   - O driver é o **mesmo** `PixDriver` das revendas. O contrato recebe a credencial por chamada, e aqui a credencial é a da plataforma.
   - **Validade da cobrança:** vai até o fim da carência. Pagar no último dia ainda evita a suspensão.
   - **`baixar()`** (`:104`):
     - `lockForUpdate` na fatura (`:109`);
     - fatura já paga devolve sem efeito (idempotência do retorno reentregue);
     - fatura que não está aberta dá 422;
     - o valor pago é conferido contra o faturado, como no `PixService`;
     - a trilha recebe `fatura.paga`;
     - por fim, `reativarSeQuitada()` (`:306`).
   - **`reativarSeQuitada()`:**
     - trava a assinatura (`:308`);
     - **só reativa se não restar outra fatura vencida em aberto** (`:318`);
     - reativa por `CicloDeVidaAssinatura::transicionar(ATIVA, 'retorno:fatura', …)`.
     - O status nunca é escrito direto.
10. **Atraso pelo job diário da B1.**
    - Nova regra em `CicloDeVidaAssinatura::aplicarVencimentos()` (`app/Domain/Saas/CicloDeVidaAssinatura.php:92-95`): uma assinatura ativa com fatura aberta e vencimento passado vai para em atraso.
    - Daí em diante vale a regra que já existia: carência esgotada leva a suspensa.
    - O dia do vencimento ainda não conta como atraso.
11. **Comando `saas:fatura:emitir {--competencia=}`** (`app/Console/Commands/SaasFaturaEmitir.php`).
    - Roda como owner (`EnxergaAtravesDaRls`).
    - Sem credencial, sai com **FAILURE** e a mensagem do motivo. Não sai com um "0 emitidas" verde.
    - Agendado no dia 1 às 01:00 (`routes/console.php:24`), depois do ciclo das 00:10.
    - Rodar de novo à mão emite só o que faltou.
12. **Retorno do PSP** (`POST /api/superadmin/faturas/retorno`, `app/Http/Controllers/Api/SuperAdmin/FaturaController.php`).
    - Público, como o webhook PIX das revendas, e com `plataforma.owner`. Sem throttle, pela regra do CLAUDE.md.
    - Autenticação, com os segredos **da plataforma**:
      - token no header `X-Webhook-Token`;
      - HMAC-SHA256 do corpo cru;
      - **sem nenhum dos dois configurado, recusa com 401** (`:45`).
    - Recusa por valor ou por situação deixa log com o txid.
13. **Config** (`config/superadmin.php:48`, bloco `faturamento`):
    - `vencimento_dias` (padrão 10);
    - `pix.{psp, client_id, client_secret, chave, ambiente, webhook_secret, webhook_hmac_secret, webhook_signature_header}`, todos do env `PLATAFORMA_PIX_*`.
    - O preço **não** está na config: vem do plano.
14. **Rotas da revenda e do superadmin.**
    - `GET /api/admin/assinatura/faturas` (`AssinaturaController.php:81`). Está liberada em `ApiManifestGerar::ADMIN_SEM_PERMISSAO_APROVADAS` com a mesma justificativa do `GET assinatura`.
    - Na licença, a rota é `livre`, por casar com `admin/assinatura`. A revenda suspensa consegue ver o que pagar.
    - `GET /api/superadmin/faturas`, só para o dono.
    - `php artisan api:manifest` gerou 630 endpoints.

### SPA

- **`frontend/src/features/superadmin/api.ts`:**
  - `SaAdmin.papel`, `ehDono()`, o tipo `SaFatura` e o hook `useSaFaturas`;
  - `suspender` e `reativar` passaram a enviar `{ motivo }`.
- **`SaLayout.tsx:34-44`:** `soDono` em Planos, Faturas, Cidades e Migração; o menu filtra pelo papel.
- **`SaRoutes.tsx`:**
  - nova rota `/superadmin/faturas`;
  - as rotas só do dono redirecionam o suporte ao Início, em vez de abrir uma tela vazia de 403.
- **`SaEmpresasPage.tsx`:**
  - `:32`: "Nova revenda", "Assinatura" e "Recursos" só aparecem para o dono;
  - `:110`: `AcessoDialog` substitui o `ConfirmDialog` e pede motivo para suspender e reativar. O botão fica desabilitado com menos de 3 caracteres.
- **`SaFaturasPage.tsx` (novo):** lista com filtro por competência e situação.
- **`features/assinatura/MinhasFaturas.tsx` (novo):** montado no `MeuPlanoPage`. Mostra a situação (aberta, vencida, paga) e o botão "Copiar PIX".

## Testes — com e sem cada correção

Cada linha da tabela foi provada assim: tirar a correção, rodar o teste e restaurar. Os scripts estão em
`C:\Users\fusea\AppData\Local\Temp\claude\6b5b268b2a5b4d25\80f4869b-be49-4f17-bc09-aab1411b63c8\scratchpad\c3\sab.mjs`
(com `casos.json` e `casos2.json`) e em `sab-spa.ps1`.

| Correção removida | Resultado sem ela |
|---|---|
| **Rota plantada** `GET superadmin/plantada-c3` sem papel em `routes/api.php` | `PapelDaPlataformaTest`: "toda rota declara o papel" e "dono está em toda rota" reprovam (2 failed) |
| Grupo do dono sem `plataforma.papel` | 4 failed: guardião, matriz 403 do suporte, "suporte… não cria revenda" |
| Middleware sem conferir o papel | 3 failed: matriz 403, suporte, "papel desconhecido é barrado" |
| Suspender sem `motivo` obrigatório | "suporte vê revendas e suspende com motivo" (esperava 422) |
| Default do banco `dono` em vez de `suporte` | "default do banco é o menor acesso" |
| Sem `unique(assinatura_id, competencia)` | "índice único impede segunda fatura" |
| Sem a trava própria de produção | "produção sem credencial recusa" reprova. A F5-05 ainda barrava a emissão, mas por outra exceção, que não é tratada: as duas travas valem |
| Sem a trava "driver real sem credencial" | "driver real sem credencial da plataforma recusa" (o PSP de teste chegou a ser chamado) |
| Baixa sem idempotência | "atraso suspende e pagamento reativa…" (o retorno reentregue deu 422) |
| Baixa sem conferir o valor | "retorno com valor diferente não baixa" |
| Pagamento sem `reativarSeQuitada` | 2 failed (ciclo completo; outra vencida) |
| Reativa mesmo com outra fatura vencida | "pagamento não reativa com outra fatura vencida em aberto" |
| Job sem a regra "fatura vencida → em atraso" | 2 failed (ciclo completo; outra vencida) |
| Retorno aceita sem nenhum segredo configurado | "retorno sem segredo da plataforma recusa" |
| "Minhas faturas" sem o filtro do tenant | "minhas faturas só do próprio tenant" (viu a da outra revenda) |
| Plano sem preço deixa faturar (valor 0) | "plano sem preço não fatura e fica registrado" |
| (Postgres) `daEmpresa` sem `ConexaoDeOwner` | `FaturamentoPlataformaSobRlsTest::minhas faturas enxerga pela conexão de owner` |
| (Postgres) comando sem `comoOwner` | `…job emite como owner e rerun não duplica` |
| (Postgres) retorno sem `plataforma.owner` | `…retorno baixa uma vez e reativa…` |
| (Postgres) escrita concedida ao `erp_app` (`GRANT INSERT, UPDATE, DELETE`, ou seja, migration sem o REVOKE) | `…runtime não escreve em fatura` e `GrantsSomenteLeituraTest` "fatura da plataforma" (2 failed). Depois do REVOKE: 11/11 |
| (SPA) Faturas sem `soDono` no menu | `PapelDaPlataforma.test.tsx` "suporte não vê ações nem menus do dono" |
| (SPA) "Nova revenda" para todos | idem |
| (SPA) suspender sem enviar `motivo` | "suspender exige motivo e o envia ao backend" |

**Resultados com as correções:**

- **sqlite:**
  - `PapelDaPlataformaTest` 6/6 e `FaturamentoPlataformaTest` 14/14;
  - lote relacionado (SuperAdmin, PieSegurancaRegressao, CicloDeVidaAssinatura, ApiContratoDrift, LicencaPorRotaGuardiao, TenantBoundarySchema, GatesTransversais, ProvisionamentoRevenda, MigracaoFerramenta, BreakGlass, AssinaturaDoTenant): 97/97 depois da liberação no `ApiManifestGerar`. Na primeira rodada, `ApiContratoDriftTest` acusou a rota nova sem permissão, como deve.
- **Postgres** (`pie_c3_rls`; ambiente em `scratchpad\c3\pgenv_c3.sh`):
  - `FaturamentoPlataformaSobRlsTest` 5/5;
  - o filtro inteiro de `test:pgsql-rls`, já com o teste novo, rodado direto com `php artisan test --filter=… --fail-on-skipped`: **46 passed, 644 asserções, 0 skipped**;
  - o `SuperAdminSobRlsTest` agora roda com um admin criado por insert cru, que nasce `suporte`. Isso prova sob RLS que o suporte suspende e reativa.
- **Dinheiro:**
  - rerun do job não duplica: provado no sqlite e no Postgres;
  - o índice único é do banco: o insert duplicado direto é recusado no Postgres;
  - retorno reentregue gera **uma** transição e **uma** linha `fatura.paga`: provado no sqlite e no Postgres;
  - produção sem credencial recusa, sem nenhuma linha criada.
- **Concorrência real** (dois processos ao mesmo tempo) **não** foi exercitada. Não há `pcntl` no Windows. A garantia é estrutural:
  - na emissão, o insert vem antes do PSP e o índice único decide;
  - na baixa, o `lockForUpdate` na linha da fatura e na assinatura faz o segundo processo esperar o primeiro e depois cair na idempotência ("já paga").
- **SPA** (PowerShell, `C:\FuseDev\Dubena\erp-novo\frontend`):
  - `npx vitest run`: 53 arquivos, **210 testes verdes**. Os novos são `PapelDaPlataforma.test.tsx` (3) e o teste de faturas no `MeuPlanoPage.test.tsx`;
  - `npx tsc --noEmit`: limpo.
- **`node scripts/pie-costura.mjs`:** 0 chamadas sem rota e 0 métodos divergentes. `faturas/retorno` aparece como "sem consumidor", o que é esperado: quem chama é o PSP.
- **Suíte PHP inteira:** ver "Execução final".

### Execução final

- **1ª rodada da suíte PHP inteira (sqlite): 6 failed, 2198 passed, 41 skipped.**
  - `TableClassificationManifestTest`: `plataforma_faturas` estava na config, mas faltava na lista de tabelas pós-snapshot do próprio teste.
  - 5 falhas em `FaturamentoPlataformaSobRlsTest`: no sqlite, o `DatabaseTransactions` abria `pgsql_owner` antes do skip. O teste passou a transacionar só a conexão default fora do Postgres.
  - Também acrescentei `test_rotas_de_fatura_tem_decisao_explicita` ao `LicencaPorRotaGuardiaoTest`: `admin/assinatura/faturas` = `livre`, `superadmin/faturas*` = `plataforma`.
- **2ª rodada (final), depois de regenerar o `api:manifest` (630 endpoints): 2200 passed, 47 skipped (os Pg/RLS), 0 failed, 8555 asserções.**
- **Portão Postgres depois disso:** 46/46.
- **`tsc`:** limpo.
- **Default `suporte` e testes que criam admin por insert cru:**
  - `ProvisionamentoRevendaSobRlsTest` recebeu `papel='dono'`; o C1 fez o mesmo no `PagamentoNaEntregaSobRlsTest`.
  - `SuperAdminSobRlsTest` e `PlataformaAcessosSobRlsTest` seguem sem papel de propósito: só usam login, `me` e suspender/reativar, que o suporte alcança. Passam no portão.

## O que o dono configura quando escolher o PSP

1. **Implementar o driver real do PSP** no `match` do binding `PixDriver` (`app/Providers/AppServiceProvider.php`, comentário "PSPs reais entram aqui"). Configurar `PIX_DRIVER=<psp>`.
   - O mesmo driver atende as revendas e a plataforma, porque cada chamada recebe a sua credencial.
   - Se a plataforma usar um PSP **diferente** do das revendas, o binding precisa de uma segunda chave. Hoje existe uma só (ver Pendências).
2. **Credencial da plataforma no `.env` de produção:**
   - `PLATAFORMA_PIX_PSP`, `PLATAFORMA_PIX_CLIENT_ID`, `PLATAFORMA_PIX_CLIENT_SECRET`, `PLATAFORMA_PIX_CHAVE` (a chave PIX da conta do SaaS) e `PLATAFORMA_PIX_AMBIENTE=producao`.
   - Sem os três primeiros e a chave, o `saas:fatura:emitir` sai com FAILURE e não emite nada.
3. **Retorno:**
   - cadastrar no PSP a URL `https://<api>/api/superadmin/faturas/retorno`;
   - configurar `PLATAFORMA_PIX_WEBHOOK_HMAC_SECRET` (e, se o PSP mandar, `PLATAFORMA_PIX_WEBHOOK_SIGNATURE_HEADER`) e/ou `PLATAFORMA_PIX_WEBHOOK_SECRET` (header `X-Webhook-Token`);
   - sem nenhum dos dois, todo retorno é recusado com 401.
   - O payload esperado é `{txid, valor, e2eid?}`, o mesmo formato do webhook das revendas. Se o PSP mandar outro formato, o driver ou um adaptador traduz.
4. **Preço em cada plano vendável:** `planos.preco_mensal` pela tela Planos. Plano com preço 0 (o Legacy Full, por exemplo) não fatura e aparece na trilha como `fatura.sem_preco`.
5. **Opcional:** `SAAS_FATURA_VENCIMENTO_DIAS` (padrão 10, contado do dia 1) e `SAAS_ASSINATURA_CARENCIA_DIAS` (B1, padrão 10).
6. **Papéis:**
   - quem não deve ser dono precisa ser rebaixado à mão: `update platform_admins set papel='suporte' where email=…`. Não há tela de gestão de operadores;
   - admin novo criado por insert cru já nasce `suporte`.

## Pendências

- **Contrato com `fim` passado.** A B1 move a assinatura ativa com `fim` vencido para em atraso. Pagar a fatura reativa, mas, se o `fim` continuar no passado, o job de amanhã a devolve para em atraso. Renovar o `fim` (ou deixá-lo nulo para contrato mensal aberto) é decisão comercial que não tomei.
- **Pró-rata e mudança de plano no meio do mês:** não feito. O job fatura a competência cheia pelo preço vigente no dia da emissão, só no dia 1. Assinatura ativada depois do dia 1 só fatura na competência seguinte, a menos que se rode o comando à mão.
- **Cancelar fatura e emitir 2ª via:** a situação `cancelada` existe na tabela, mas não há tela nem endpoint para ela.
- **Um driver só para revendas e plataforma** (`PIX_DRIVER`). Basta enquanto o PSP for o mesmo.
- **Tela de gestão de operadores da plataforma** (criar suporte, trocar papel): não existe. Hoje é por seeder ou SQL.
- **`AssinaturaDialog`** (pendência da B1) continua oferecendo todos os estados no select. Agora ele aparece só para o dono.
- **`down()` das migrations novas** não foi exercitado no Postgres: outras migrations da onda rodaram depois das minhas no mesmo banco, e um rollback por passo desfaria as delas.
- **Incidente durante as provas:** o script de sabotagem tinha uma falha na restauração (troca por texto vazio). Por alguns minutos, ela deixou `PapelDaPlataforma.php` com lixo antes do `<?php` e moveu o `->middleware('plataforma.owner')` do `faturas/retorno` para o `boletos/retorno`. As duas coisas foram detectadas e corrigidas à mão, e o `boletos/retorno` foi conferido contra o `HEAD`. Se outro agente rodou a suíte nesse intervalo, pode ter visto falhas que não eram dele.
- **Banco `pie_c3_rls`:** foi clonado de `pie_b1_rls` e pode ser descartado.
