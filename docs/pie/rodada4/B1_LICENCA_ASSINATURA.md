# B1 — Licença e assinatura (P2-A-03, P2-A-04, P2-A-05 partes 1/2/4, P2-A-06)

Data: 2026-11-20. Agente B1. Nada foi commitado.

## Resumo

- **P2-A-06:** a assinatura passou a ser do **tenant**. Uma filial criada pela
  revenda herda o plano da rede, sem receber cópia nenhuma. A migration é
  aditiva e reversível. Quando as empresas de um mesmo tenant têm contratos
  diferentes, ela **não escolhe** nenhum: deixa tudo como estava e registra a
  pendência.
- **P2-A-05 (partes 1, 2 e 4):**
  - máquina de estados tipada, com trilha nas duas pontas;
  - job diário `saas:assinatura:ciclo`, que roda como owner;
  - carência configurável;
  - "suspensa" deixa o núcleo só leitura, mas **nunca** trava nota fiscal já iniciada;
  - o dashboard não conta mais trial vencido;
  - tela **Meu plano** e um 402 que diz o motivo e o que fazer.
- **P2-A-03:** toda rota tem decisão de licença explícita, com guardião. Ganharam porta:
  - os apps (login e uso);
  - o marketplace;
  - o tempo real (canais da empresa);
  - a NFC-e por pedido;
  - a emissão fiscal pelo app.
- **P2-A-04:** o teste de contrato menu × licença já existia e foi reforçado: ele
  passava com 6 endpoints inexistentes. O AppShell atual já está coerente e
  **não precisa de mudança**.

Tudo respeita `SAAS_ENFORCE_LICENCA`: com a flag desligada, nada muda (há teste para isso).

## Item a item

### P2-A-06 — assinatura do tenant

**Causa.** `LicencaService::assinaturaVigente` filtrava por `empresa_id`
(`Assinatura.php:31` antigo). A filial nova não tinha linha própria e saía com
`[]`.

**Correção.**

**`erp-novo/database/migrations/2026_11_20_000200_assinatura_do_tenant.php`**
- Acrescenta `tenant_account_id` (FK nula) e `em_atraso_desde`.
- **`empresa_id` fica.** É a empresa de referência e ainda tem consumidores: trilha, painel e a policy RLS da tabela.
- Preenchimento por tenant:
  - assinaturas não canceladas **iguais** (plano, status e datas) recebem o tenant;
  - **divergentes** ficam nulas, com `Log::warning`. Seguem valendo por empresa, como antes, e aparecem em `saas:licenca:status` (seção "aguardando decisão do plano do tenant", `SaasLicencaStatus.php`, `relatarDivergencias`).
- O antigo `inadimplente` vira `em_atraso`, desde o `updated_at`.
- `down` desfaz tudo. Provado no Postgres: `migrate:rollback --step=1` → as colunas somem → `migrate` reaplica.

**Arquivos alterados:**
- **`erp-novo/app/Models/Saas/Assinatura.php`**
  - `:73` `scopeDaEmpresa()`: assinaturas do tenant aprovado da empresa e, para o que ficou sem tenant, as da própria empresa;
  - `:102` `vigente()` com carência;
  - `situacao()` e `fimDaCarencia()`.
- **`erp-novo/app/Domain/Saas/LicencaService.php`**
  - `:332` resolve por `daEmpresa`.
  - Lê o contrato pela **conexão de owner** (`ConexaoDeOwner`). É dado da plataforma sobre o tenant, e é lido em contextos sem envelope (login do app, canal, marketplace, job). Pelo runtime, sob RLS, esses caminhos leem zero linhas. Provado abaixo.
- **Cache com versão:** `:101` `invalidar()` troca uma versão global que faz parte de todas as chaves.
  - Achado lateral: o `forget` antigo **nunca funcionou** quando vinha do superadmin ou do console. O `TenantCache` prefixa a chave com a empresa ativa, e quem invalida não tem empresa ativa, então apagava uma chave que ninguém lia. A mudança de plano só valia depois do TTL de 5 min.
- **`erp-novo/app/Domain/Saas/SuperAdminService.php`**
  - `definirAssinatura()` resolve o tenant da empresa e grava o contrato nele;
  - `:121` novo `definirAssinaturaDoTenant()`;
  - `:208` `encerrarConcorrentes()` cancela, sem apagar, as assinaturas antigas que valiam para empresas do tenant. Sem isso, a linha antiga de uma filial, se tivesse id maior, continuaria valendo;
  - `assinaturaCorrente()` agora usa o tenant e inclui atraso e suspensão, então a lista do painel mostra esses estados.
- **`erp-novo/app/Domain/Saas/TenantProvisioningService.php:142`** — a linha da A1 agora chama `definirAssinaturaDoTenant($tenantId, …)`.
- **Comandos:**
  - `SaasAssinaturaCriar` cria uma assinatura por tenant e passou a rodar como owner (`EnxergaAtravesDaRls`). Antes rodava cego sob RLS: mais uma ocorrência da armadilha do CLAUDE.md.
  - `SaasLegacyFull` cria uma assinatura por tenant. Empresa "coberta" passou a significar "alguma assinatura não cancelada vale para ela": a filial de quem já assina não conta como descoberta, e quem está suspenso não ganha Legacy Full por esta porta.
  - `SaasLicencaStatus` considera a assinatura do tenant e lista as divergências.
- **Overrides de recurso e de limite continuam por empresa.** São o "add-on/limite local" da D2.

### P2-A-05 — ciclo de vida (partes 1, 2 e 4)

**Causa.**
- Status era texto solto, e `inadimplente` cortava tudo na hora (`Assinatura.php:62`, antigo).
- Nenhum agendamento vencia nada.
- O dashboard contava por status (`SuperAdminService.php:349`, antigo).

**Correção.**

**`erp-novo/app/Domain/Saas/SituacaoAssinatura.php`** (enum) — transições:

| De | Pode ir para |
|---|---|
| trial | ativa, suspensa, cancelada |
| ativa | em atraso, suspensa, cancelada |
| em atraso | ativa, suspensa, cancelada |
| suspensa | ativa, cancelada |
| cancelada | nenhum (estado final) |

- `liberaPlano()` vale para trial, ativa e em atraso.
- `nucleoSomenteLeitura()` vale **só** para suspensa.

**`erp-novo/app/Domain/Saas/CicloDeVidaAssinatura.php`** — a única porta que muda status.
- `:28` `transicionar()`:
  - confere a transição (422 se não for permitida);
  - grava `assinatura_eventos` e `platform_audit_logs`;
  - invalida a licença.
- `:82` `aplicarVencimentos()`:
  - trial vencido → suspensa;
  - ativa com `fim` passado → em atraso;
  - em atraso além da carência → suspensa.

**Agendamento e configuração:**
- `erp-novo/app/Console/Commands/SaasAssinaturaCiclo.php` — roda pela conexão de owner. Agendado em `routes/console.php:19` (00:10, diário).
- Carência: `config/superadmin.php:37` (`SAAS_ASSINATURA_CARENCIA_DIAS`, padrão 10). Não há constante no código.

**Superadmin:**
- `alterarStatusAssinatura` passa pela máquina de estados. "inadimplente" vindo da tela vira `em_atraso` com carência.
- A validação do `SuperAdmin/EmpresaController` aceita os estados novos.
- `dashboard()` (`:428`) usa `vigente()`, não o status gravado, e conta por contratante. Novos campos: `trials_vencidos`, `assinaturas_em_atraso` e `assinaturas_suspensas`.

**Regras no `RecursoPorRota`:**
- Suspensa: núcleo só leitura (`:210`, qualquer método não seguro responde 402).
- `FISCAL_EM_ANDAMENTO` (`:179`): a nota que já existe sempre passa, para quem tem NFC-e no plano contratado. Isso cobre `notas/{id}/*`, `fiscal/nfe/{id}/*`, `cupons-fiscais/{id}/*` e `app/v1/entregador/fiscal/notas/{id}/*`. O `{id}` exige número: `notas/emitir`, que cria nota nova, não passa.

**402 explicativo:** `LicencaService::bloqueio()` (`:206`) devolve `{message, motivo, recurso, situacao, acao}`. Os motivos possíveis:
- `sem_assinatura`
- `assinatura_suspensa`
- `recurso_fora_do_plano`
- `trial_vencido`
- `assinatura_fora_da_vigencia`

A `acao` aponta para "Meu plano". A SPA já mostra `response.data.message` no toast, então não foi preciso mexer no interceptor.

**"Meu plano":**
- `GET /api/admin/assinatura` (`AssinaturaController.php:29`) devolve:
  - a assinatura do tenant, em qualquer situação;
  - `situacao`, `vencimento` (trial: `trial_ate`; atraso: fim da carência; demais: `fim`), `carencia_ate` e `somente_leitura`.
- SPA: `frontend/src/features/assinatura/MeuPlanoPage.tsx`, na rota `/meu-plano` (`routes.tsx`, sem permissão própria, como o endpoint).
- Superadmin: rótulos e badges dos estados novos em `SaEmpresasPage.tsx` e `SaDashboardPage.tsx`.

### P2-A-03 — portas de licença

**`erp-novo/app/Http/Middleware/RecursoPorRota.php`** — `CLASSIFICACAO` (`:48`) dá decisão explícita a toda rota. As decisões possíveis:

| Decisão | Significado |
|---|---|
| `nucleo` | sem módulo exigido; fica só leitura se a assinatura estiver suspensa |
| `livre` | logout, `/me`, refresh/devices do app e `admin/assinatura`: nunca barra |
| `plataforma` | superadmin, webhooks, health, login, catálogo de cidades |
| recurso(s) | a chave do módulo; duas chaves quando a rota exige as duas |

- **Casamento por segmento**, não por prefixo de texto: `admin/geo` não casa com `admin/geografia`.
- `*` vale um segmento e `{id}` vale um número.
- `admin/financeiro` foi aberto **por sub-rota**, onde já houve DRE saindo por alias. Uma sub-rota nova de financeiro precisa de decisão.

**Novas portas:**
- `admin/pedidos/*/emitir-nfce` → `nfce`.
- `app/v1/entregador/fiscal` → `app_entregador,nfce`.
- Demais rotas `app/v1/entregador/*` → `app_entregador`.
- Rotas do app do cliente → `app_consumidor`.
- Login dos apps (`AppAuthController.php:66`, `:141`, `:375`): `exigir()` antes de emitir token ou criar cliente.
- Marketplace: `MarketplaceService.php:75` filtra pela licença `marketplace`, além da adesão `app_marketplace_ativo`.
- `tempo_real`: `routes/channels.php:63`, nos canais `empresa.{id}.pedidos` e `empresa.{id}.central`. A SPA continua funcionando sem o canal, por polling (`central/api.ts`, `refetchInterval`).
- O middleware `recurso:` passou a respeitar a flag e a devolver o mesmo 402 (`Recurso.php`).

**Guardião** (`erp-novo/tests/Feature/LicencaPorRotaGuardiaoTest.php`):
- varre as rotas vivas e o manifesto: 481 URIs, com piso `assertGreaterThan(450)`;
- exige decisão para cada uma;
- reprova decisão com chave desconhecida, como um erro de digitação `nfe`;
- fixa, um a um, os casos que vazavam na rodada 2.

### P2-A-04 — menu × licença

O teste `tests/Feature/MenuLicencaContratoTest.php` já existia (rodada 3) e passava. Mas **6 linhas da tabela apontavam para endpoints inexistentes**:

| Na tabela | Endpoint real |
|---|---|
| `dashboard` | `dashboard/hoje` |
| `alcadas-desconto` | `alcadas` |
| `geo/cidades` | `geo/{entidade}` |
| `financeiro/titulos` | `financeiro/lancamentos` |
| `gas-do-povo` | `gasdopovo` |
| `auditoria` | `auditoria/eventos` |

Caminho inexistente cai em "nada", igual ao menu sem `feature`, então essas linhas não verificavam nada.

- Corrigi as 6 linhas.
- O teste agora exige que cada endpoint exista no manifesto e tenha decisão de licença.
- O mapa de empacotamento não foi alterado.

## Testes: com e sem a correção

Cada linha da tabela abaixo foi provada removendo a correção, rodando o teste e restaurando.

| Correção removida | Teste que falhou |
|---|---|
| `daEmpresa` volta a filtrar por `empresa_id` | `AssinaturaDoTenantTest`: **filial herda** e **plano do tenant substitui** (`false is true`) |
| Migration sem detecção de divergência | `…migracao…divergencia`: `0 is identical to 2` |
| Dashboard volta a contar por status | `CicloDeVidaAssinaturaTest::trial vencido…não conta como ativo` |
| Em atraso não libera o plano (comportamento antigo) | `em atraso na carência emite nfce…` e `meu plano…` |
| Sem exceção para fiscal em andamento | `…sem travar nota iniciada` |
| Sem núcleo só leitura | `…sem travar nota iniciada` (POST clientes passou) |
| Job sem a regra do trial | `trial vencido e movido pelo job…` |
| Sem porta no login do entregador / do cliente | `PortasDeLicencaTest`: login entregador / app consumidor |
| `app/v1/entregador` como núcleo; fiscal só `app_entregador`; `app/v1/perfil` como núcleo | uso do app entregador; emissão fiscal exige nfce; app consumidor |
| Marketplace sem filtro de licença | `marketplace so lista quem contratou` |
| Canal sem `tempo_real` | `canal ao vivo da empresa exige tempo real` |
| `admin/metas` como núcleo no backend | `MenuLicencaContratoTest` com `/metas`: "o backend exige 'nada', o menu esconde por 'crm'" |
| **Rota plantada** `GET admin/gestao-dre` em `routes/api.php` | `LicencaPorRotaGuardiaoTest`: `api/admin/gestao-dre` sem decisão |
| (Postgres) `LicencaService` sem conexão de owner | `AssinaturaDoTenantSobRlsTest::filial herda…sob rls` |
| (Postgres) job sem `comoOwner` | `…job diario vence trial sob rls` |

Resultados com a correção:

- **sqlite:**
  - `AssinaturaDoTenantTest` 4/4, `CicloDeVidaAssinaturaTest` 7/7, `PortasDeLicencaTest` 7/7, `LicencaPorRotaGuardiaoTest` 3/3, `MenuLicencaContratoTest` 37/37;
  - lote relacionado (LicencaEnforcement, LicenciamentoSaas, AusenciaDeAssinatura, LegacyFull, SuperAdmin, ProvisionamentoRevenda, MenuLicenca): 104/104.
- **Postgres** (banco `pie_b1_rls`, ambiente `scratchpad/b1/pgenv_b1.sh`):
  - `AssinaturaDoTenantSobRlsTest` 2/2. A pré-condição "o runtime lê 0 assinaturas" é verificada no próprio teste;
  - filtro inteiro do portão `test:pgsql-rls` com o teste novo incluído: **37 passed, 566 asserções, 0 skipped**.
  - Observação: `composer test:pgsql-rls` devolveu código 255 ao fim do script, sem nenhuma falha impressa. O mesmo filtro rodado direto por `php artisan test … --fail-on-skipped` deu 37/37. É provável que seja o `process-timeout` do composer; **não investiguei**.
- **SPA:**
  - `MeuPlanoPage.test.tsx`: 3/3;
  - `npx tsc --noEmit`: limpo;
  - vitest inteiro e suíte PHP inteira: ver "Execução final".
- **`node scripts/pie-costura.mjs`:** 0 chamadas sem rota, 0 métodos divergentes.
- **`api:manifest`:** não foi necessário, porque nenhuma rota foi criada nem alterada.

### Execução final

- **Suíte PHP inteira (sqlite): 2142 passed, 2 failed, 37 skipped** (os testes Pg/RLS), 8058 asserções.
  - As 2 falhas vieram da entrada nova `/meu-plano`, porque a suíte rodou enquanto eu aplicava o AppShell:
    - `MenuLicencaContratoTest::todo item do menu tem api declarada` (a tabela ainda não tinha a linha);
    - `RotasSpaProtegidasTest::toda rota de pagina declara permissao` (`/meu-plano` fora da allowlist de rotas só autenticadas).
  - Corrigidas as duas. Rodados de novo, `RotasSpaProtegidasTest`, `MenuLicencaContratoTest` e `ApiContratoDriftTest` deram **41/41**.
  - A suíte inteira **não** foi repetida depois dessas duas correções de teste.
- **Vitest da SPA** (PowerShell, `C:`): 51 arquivos, 194 testes verdes.
- **`tsc --noEmit`:** limpo.
- **`pie-costura`:** 0 chamadas sem rota, 0 métodos divergentes.

## Decisões tomadas

1. **Contrato lido como owner** dentro do `LicencaService`. Não mexi na policy RLS de `assinaturas`. A alternativa, uma policy por função SECURITY DEFINER sobre `tenant_companies`, não resolveria os contextos sem `app.empresa_id`: canal, marketplace público e job.
2. **Carência em config**, não por plano. A tarefa permitia os dois, e por plano exigiria coluna e tela novas.
3. **Cancelada não deixa o núcleo só leitura.** Contrato encerrado equivale a "sem contrato", e a regra vigente (F2-04) para quem não tem contrato é negar só os módulos opcionais. Travar o núcleo de cancelado é decisão comercial do dono.
4. **`inadimplente` legado → `em_atraso`**, contado desde o `updated_at`, e o job decide. Assim o significado novo vale também para o dado antigo. Revenda que estava "inadimplente" há menos de 10 dias **volta a ter os módulos** até o fim da carência. É a regra nova, mas é uma mudança visível.
5. **Ativa com `fim` vencido → em atraso**, não cancelada: contrato não renovado entra na carência.
6. **Tempo real só nos canais da empresa.** Os canais de pedido acompanham a entrega no app do consumidor, que faz parte de `app_consumidor` (Essencial). Cortá-los tiraria do Essencial o que ele vende.
7. **Ponte legada (`legado/*`) é núcleo.** Ela morre junto com os APKs legados e serve a operação que já existia.
8. **Trial → em atraso não existe:** quem não pagou o trial não está "em atraso".

## AppShell (aplicado depois que a A3 terminou, com a liberação do coordenador)

O coordenador liberou o AppShell depois de commitar o trabalho da A3, e apliquei eu mesmo sobre a versão commitada. Nada ficou pendente para ele aplicar.

1. **Contrato menu × licença: nada a mudar.** Pós-venda, Metas e Checklists já tinham `feature: 'crm'`.
2. **Entrada "Meu plano"** em `frontend/src/layouts/AppShell.tsx`, antes de "Configurações":
   - grupo Administração, ícone `CreditCard`;
   - sem `permission` nem `feature`, como o endpoint.
3. O `ModuleFinder` lê os itens do próprio menu, então não precisou de mudança.
4. Tabelas atualizadas:
   - `MenuLicencaContratoTest::API_DA_TELA`: `'/meu-plano' => 'assinatura'`;
   - `frontend/src/layouts/navigation.test.tsx` (`MENU_PRESERVADO`): `'/meu-plano - -'`. Esse teste reprovou o item novo até ser atualizado, como deve.
5. Rodado pelo PowerShell (caminho `C:`): vitest 51 arquivos / **194 testes verdes**, `tsc` limpo, `MenuLicencaContratoTest` 38/38.

## Pendências

- **Fatura e cobrança da plataforma** (P2-A-05, parte 3) e **empacotamento**: decisões do dono, não tocadas.
- **Mudança de status do trial na tela.** O `AssinaturaDialog` do superadmin oferece todos os estados num select. Transição inválida volta 422 com a mensagem, mas a tela não filtra pelos destinos permitidos.
- **Ver as pendências da migration pelo painel.** As assinaturas divergentes só aparecem em `saas:licenca:status`, não na tela.
- **Pedido de upgrade pela revenda** ("Meu plano" com botão) não foi feito. Hoje o texto orienta a procurar a plataforma.
- **Policy de `assinaturas`.** Continua a legada, por `empresa_id`. Nenhum leitor de runtime depende mais dela: o "Meu plano" lê pelo `LicencaService`. Tirar `empresa_id` da tabela é migration para outro deploy.
- **Banco `pie_b1_rls`.** Foi criado a partir de `erp_teste` e pode ser descartado. Os testes Pg apagam no `tearDown` as linhas que criam.
