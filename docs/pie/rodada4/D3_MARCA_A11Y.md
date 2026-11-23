# D3 — Cor da marca por revenda e acessibilidade (rodada 4, onda 4, 22/11)

Escopo em `docs/01-vigente/implementacao-saas/PLANO_AGENTES_RESTANTE.md` (onda 4, D3). Nada foi commitado.

## 1. Cor da marca por revenda (C5, pendência 3)

### Decisões

| Decisão | Onde |
|---|---|
| A cor mora na **configuração do grupo** (`config_globais.cor_marca`), não na empresa. A rede de filiais é uma marca só, e é ali que já ficam as outras configurações do grupo (RT, SMTP, Maps). A filial herda sem nenhuma regra de herança: ela tem o mesmo `grupo_id` | `erp-novo/database/migrations/2026_11_22_0d3100_cor_da_marca_no_grupo.php` |
| Migration **aditiva**: uma coluna `varchar(7)` nula. Nulo = cor padrão da plataforma. A tabela já tinha RLS (`2026_08_29_002000`) e os grants padrão, e uma coluna nova não muda nenhum dos dois | idem |
| `$fillable` | `erp-novo/app/Models/ConfigGlobal.php:27` |
| Validação: só `#rrggbb` (regex), gravado em minúsculas. Nome de cor, `#rgb`, 8 dígitos e `url(...)` dão 422. O cálculo de contraste da SPA só aceita esse formato | `erp-novo/app/Http/Controllers/Api/Admin/ConfigGlobalController.php:57-64`, payload `:103` |
| Edição pelo `PUT /config-global` que já existe, sob `grupo.edit` | idem |
| Entrega no **`/me`** (`tenant.cor_marca`), que toda tela autenticada já carrega. **Nenhuma rota nova**, então nada para o D1 nem para o `api:manifest` | `erp-novo/app/Http/Controllers/Api/AuthController.php:170-174` |
| SPA: `normalizarMe` lê `tenant.cor_marca`. Um `useEffect` no `AuthProvider` chama `aplicarCorDaMarca(cor)` sempre que ela muda. Sem sessão (logout), volta à cor da plataforma, e o login fica neutro (P2-A-08) | `erp-novo/frontend/src/lib/auth.tsx:20, 65, 166-179` |
| A resposta do login não traz o tenant. Depois do login o `/me` é invalidado, senão a cor só chegaria no próximo foco da janela | `auth.tsx:166-171` |
| `aplicarCorDaMarca`: converte o hex para o triplo HSL dos tokens, grava `--primary`, `--ring` e `--sidebar-accent` inline na raiz e **depois** chama `aplicarContrasteDaMarca()`, que lê o `--primary` em vigor. Nulo ou formato inválido remove o inline e volta a valer o CSS. Inline na raiz vale para os dois temas: a revenda tem uma cor só | `erp-novo/frontend/src/lib/contraste.ts:113-130` |
| Tela: cartão "Marca da revenda" na aba **Configurações → Sistema** (a aba da config do grupo), com `Input type="color"`, `Field` com dica (o hex ou "Padrão da plataforma") e botão "Usar a cor padrão". Componentes de `@/components/ui` | `erp-novo/frontend/src/features/configuracoes/ConfigGlobalTab.tsx:30, 88-101` |
| Salvar invalida também `['me']`: a cor nova aparece na hora | `erp-novo/frontend/src/features/configuracoes/api.ts:36-41` |

### Correção que a cor da revenda revelou

Com uma marca roxa (`#7c3aed`), o axe no tema escuro acusou o badge padrão (`bg-primary/10 text-marcaTexto`) dentro de um cartão, com 4,46:1. O `--primary-texto` era medido contra a faixa da marca sobre o `--background`. No escuro o `--card` (11%) é mais claro que o fundo (8%), e o caso pior ficava de fora. Agora a medição é feita contra o fundo **e** contra o cartão. O segundo passo parte do resultado do primeiro e anda no mesmo sentido, então o texto passa nas duas superfícies (`contraste.ts:97-111`). Com o laranja padrão nada muda.

### Testes

**Backend.** `erp-novo/tests/Feature/CorDaMarcaTest.php` tem 5 casos:
- sem cor, o `/me` devolve `tenant.cor_marca = null`;
- salva `#7C3AED`, devolve `#7c3aed`, e o `/me` do usuário **e o da filial** (outra empresa do mesmo grupo) trazem a cor. Mandar `null` volta ao padrão;
- seis valores inválidos dão 422 e nada é gravado;
- **outra revenda não altera**: A grava azul e B grava vermelho, e cada grupo fica com a sua;
- usuário sem `grupo.edit` toma 403 e a cor fica como estava.

Sem a correção (validação trocada por `nullable|string` e `/me` devolvendo `null` fixo, pela ferramenta Edit), **3 de 5 falham**. Restaurado, 5/5 passam, e `ConfigGlobalTest` segue com 5/5.

**Postgres sob RLS** (API como `erp_app`, banco `pie_d3_e2e`): `PUT /api/admin/config-global {"cor_marca":"#7C3AED"}` devolve `#7c3aed`, `"roxo"` devolve 422, e o `/api/me` traz `"tenant":{"empresa_id":1,"grupo_id":1,"cor_marca":"#7c3aed"}`.

**SPA (vitest)**:
- `lib/contraste.test.ts`, caso `aplicarCorDaMarca grava a cor da revenda e recalcula o texto sobre ela`: um amarelo (`#FFD400`) vira `--primary`/`--ring` `50 100% 50%`, o texto sobre ele deixa de ser branco e passa de 4,5:1, e a marca como texto passa sobre a faixa. Com um azul-escuro, o texto volta a ser branco. Com cor inválida ou nula, o inline sai. Sem o `setProperty` da cor, **falha**;
- `lib/contraste.test.ts`, caso `no escuro, a marca como texto passa também dentro do cartão`: sem a medição contra o cartão, **falha**;
- `lib/rbac.test.ts`: o `normalizarMe` carrega `cor_marca`, e é `null` quando ausente.

## 2. Fixture `acessibilidade` reprova em `critical`/`serious` (A3, pendência 4)

`erp-novo/e2e/support/fixtures.ts:69-96`. A fixture continua anexando o resultado completo, agora um anexo por tema (`axe-<nome>-light.json` e `axe-<nome>-dark.json`). Depois dos dois temas ela faz `expect(graves).toEqual([])`. A mensagem traz regra, gravidade, seletor e, no contraste, as cores e a razão (`#1a1a1a sobre #444924, 1.84:1`), então dá para corrigir sem abrir o anexo. `moderate` e `minor` só ficam no anexo.

## 3. axe no tema escuro (A3, pendência 6)

### Como

A fixture troca o tema com `page.emulateMedia({ colorScheme })`, **sem recarregar**: o diálogo aberto continua aberto, e os mesmos estados das jornadas (recebimento, malote, 2FA) são medidos no escuro. Para isso a SPA passou a acompanhar a troca de `prefers-color-scheme` com a tela aberta quando não há escolha salva. Isso também vale para o usuário: o celular troca de tema sozinho ao anoitecer. A escolha feita no botão continua mandando (`erp-novo/frontend/src/lib/theme.ts`). O `toggleDark` passou a ler a classe em vez do estado do React, porque o sistema pode ter trocado o tema depois do render.

`reducedMotion: 'reduce'` vai junto. Sem ele o axe mediu o badge **no meio** do `transition-colors` da troca de tema (`#5a622a`, uma cor que não existe em tema nenhum). Foi um falso positivo, visto no celular.

A varredura que o A3 fez à mão nas 10 rotas do painel virou jornada, em `erp-novo/e2e/acessibilidade/painel.spec.ts`: início, pedidos, clientes, lançamentos, caixa, acessos, produtos, estoque, central e configurações, mais a aba "Sistema", onde está o cartão novo. Ela roda nos dois projetos e nos dois temas.

### Violações encontradas e destino

| Tela | Tema | Gravidade | Regra | Detalhe | Ação |
|---|---|---|---|---|---|
| pedidos, lançamentos, caixa, acessos | escuro | séria | `color-contrast` | badge `warning` (`bg-destaque/20 text-destaque-foreground`): texto quase preto sobre a faixa lime escurecida, **1,84:1** | **Corrigido** em `components/ui/badge.tsx:13-17`: `dark:text-destaque`. O lime sobre a faixa dá ~8:1 |
| lançamentos, central | escuro | séria | `color-contrast` | badge `destructive`: `#da2e2e` sobre `#2f1e1e`, **3,32:1** | **Corrigido** em `badge.tsx:16`: `dark:text-red-400` (~5,7:1 sobre o cartão, ~6,2:1 sobre o fundo). O vermelho dos botões (`--destructive`) não muda |
| acessos | escuro | séria | `color-contrast` | badge padrão com marca roxa, 4,46:1 (ver §1) | **Corrigido** em `lib/contraste.ts:97-111` |
| configurações → Sistema | **claro e escuro** | **crítica** | `button-name` | o `Switch` "TLS" não tinha nome: o `Switch` não consumia o rótulo do `Field`, como o `Input` faz | **Corrigido** em `components/ui/switch.tsx:9-24`: usa o `useFieldControl` (rótulo e descrição do `Field`). `aria-required` fica de fora, por ser decisão de quem chama. Vale para os 7 usos de `<Switch>` |

`features/superadmin`: o cadastro do 2FA (`sa-cadastro-2fa`, em `plataforma/acessos.spec.ts`) também passou pela fixture nos dois temas e nos dois projetos, **sem violação grave**. Não há nada a registrar para o D1. As jornadas de login, contas do caixa, recebimento e malote também passaram limpas nos dois temas.

### Provas

- Badge: retirei os dois `dark:` com a ferramenta Edit e rodei `axe — lancamentos` no desktop. **Falhou** com `[dark] serious color-contrast (#1a1a1a sobre #444924, 1.84:1)` e `(#da2f2f sobre #2f1e1e, 3.34:1)`. Restaurado, passou.
- Switch: `components/ui/accessibility.test.tsx`, caso `o switch dentro de Field recebe o rótulo do campo como nome`. Sem o `{...acessivel}`, **falha**.
- Tema que acompanha o sistema: `lib/theme.test.ts` (2 casos). Sem o `addEventListener`, o primeiro **falha**.
- Varredura com a marca roxa (`#7c3aed` gravado pelo PUT): desktop, 11 telas × 2 temas, **11 passed**, depois das correções.

## 4. Alvo de toque ≥ 24 px no celular (A3, pendência 5)

| Alvo | Antes | Depois | Onde |
|---|---|---|---|
| "Abrir" das tabelas (`DataTable`) | 16 px | 24 px | `components/ui/data-table.tsx:90-91` |
| "#N" do Kanban de pedidos (`Abrir pedido #N`) | 20 px | 24 px | `features/pedidos/KanbanView.tsx:185` |
| "Início" e o link da seção na trilha | 16 px | 24 px | `layouts/ModuleFinder.tsx:54-57` |

Uso `max-md:min-h-6`: só abaixo de 768 px. No desktop a linha da tabela não cresce.

Prova: `acessibilidade/painel.spec.ts`, teste `alvos de toque do "Abrir" e da trilha têm 24 px no celular`. Ele mede o `boundingBox` de todo botão "Abrir …" e de todo link da trilha em `/clientes` e `/produtos`, anexa as medidas e tem guardião (mais de 2 alvos medidos, e o "Início" entre eles). Sem a classe na trilha, **falha** com `clientes: Início — Received: 16`. Sem a classe no `DataTable`, **falha** com `clientes: Abrir — Received: 16`. Restaurado, passa.

Fora do recorte: "Resolver: …" no Início (53×20). O A3 o listou, e a tarefa pedia só os "Abrir" e a trilha.

## 5. README do harness (A3, pendência 3)

`erp-novo/e2e/README.md`:
- migrations como owner depois de clonar o banco;
- a API sobe com `php -d zend_extension=opcache … -S … server.php` e não com `artisan serve`, com o porquê (sem opcache, de 1 a 2,5 s por requisição);
- aquecimento com dois logins por `curl`;
- `PIE_CHROMIUM`, os dois projetos e a recriação do banco antes de cada execução completa;
- o que a fixture `acessibilidade` faz agora, e onde fica a varredura do painel.

## 6. Execuções completas do E2E

Ambiente: banco `pie_d3_e2e` **recriado do `pie_r3_base` antes de cada projeto**, com migrations como owner (inclusive a `2026_11_22_0d2100` do D2, que estava na árvore, e a minha `0d3100`). API como `erp_app` na 8013, com opcache, `SAAS_ENFORCE_LICENCA` e `SAAS_ENFORCE_TENANT_ENVELOPE` ligados, e dois logins de aquecimento. SPA no Vite na 5183. Chromium 1248. Marca padrão (sem cor gravada). Roteiro: `scratchpad/d3/rodar.sh`, fora do repositório.

| # | Projeto | Passed | Failed | Skipped | Observação |
|---|---|---|---|---|---|
| 1 | desktop, só `acessibilidade/`, marca roxa | 5 | 6 | 1 | primeira passada: as violações do §3 |
| 2 | desktop, só `acessibilidade/`, marca roxa | **11** | 0 | 1 | depois das correções do §3 |
| 3 | celular, só `acessibilidade/`, marca roxa | 10 | 2 | 0 | o falso positivo do `transition-colors` (§3). O alvo de toque passa |
| 4 | **desktop, completo**, banco limpo | **44** | 1 | 3 | 11,3 min. A falha foi `matriz do menu — admin`: **429 do limitador de login** (10/min por IP), logo depois das 6 jornadas de acessos. O `entrarDevagar` esperava 90 s sem clicar de novo |
| 5 | desktop, `produto/menu-permissao-licenca.spec.ts` | **3** | 0 | 0 | depois do ajuste no `entrarDevagar`, que espera o prazo do 429 e clica de novo (`e2e/produto/apoio.ts:19-25`) |
| 6 | **celular, completo**, banco limpo | **37** | 4 | 7 | 11,2 min. Ver abaixo |
| 7 | celular, `--last-failed` (as 4) | **4** | 0 | 0 | 1,1 min |

**Total por projeto, juntando as execuções:** desktop 47 passed, 0 failed, 3 skipped (os 48 testes). Celular 41 passed, 0 failed, 7 skipped (os 48 testes). Os skips são os do A3 mais um: o teste de alvo de toque, que é só do celular, é pulado no desktop. No celular, os 7 skips são os mesmos do A3.

**As 4 falhas da execução 6, e por que não são da SPA:**
- `admin cria usuário…`: `500 GET /api/admin/assinatura` com `LicencaService::assinaturaCorrente(): Return value must be of type ?Assinatura, Closure returned` (`storage/logs/laravel.log`, 22:08). É trabalho em andamento de outro agente no backend de assinatura (`LicencaService.php` e `features/assinatura`, sem commit). Na reexecução, minutos depois, passou;
- `caixa — duas abas…` e `caixa — rede caindo…`: estouraram os 60 s esperando o diálogo e a busca de lançamentos. No mesmo horário outra sessão rodava a suíte PHP nesta máquina (`testing.ERROR` às 22:07 no log), e a tela de financeiro consulta a assinatura. Na reexecução passaram em 12 s e 6 s;
- `axe — inicio`: era a primeira jornada da execução, com o Vite frio. Login mais dois axe passaram dos 60 s padrão. Na reexecução levou 30 s. A varredura agora declara `test.slow()` (`acessibilidade/painel.spec.ts:24-27`).

Como na rodada do A3 (§6 de lá), o E2E desta onda mede o backend do momento, inclusive mudança não commitada de outro agente.

## 7. Verificação

- SPA (PowerShell, `C:\FuseDev\Dubena\erp-novo\frontend`): `npx vitest run` dá **58 arquivos, 228 testes, 0 falhas**. `npx tsc --noEmit` sai com código 0. Numa primeira passada o tsc acusou `routes.tsx:79` (o `MeuPlanoPage` passou a exportar um hook). Era trabalho em andamento de outro agente em `features/assinatura`, e na repetição já estava limpo.
- PHP inteira em sqlite (`php artisan test`, 751 s): **2236 passed, 0 failed, 51 skipped**.
- `CorDaMarcaTest` 5/5 e `ConfigGlobalTest` 5/5.
- Servidores encerrados ao final: a API na 8013 e o Vite na 5183. O banco `pie_d3_e2e` fica, para o coordenador conferir.

## 8. Pendências

1. **`--accent`/`--accent-foreground`** (realce de hover e seleção) seguem no matiz laranja quando a revenda tem outra cor. São acessíveis (o texto `--accent-foreground` passa sobre o `--accent`), mas destoam da marca. Derivar os dois da cor da revenda é o próximo passo.
2. **Apps** (entregador e consumidor): o `/me` dos apps já recebe `tenant.cor_marca` (é a mesma rota), mas os apps não o leem. O C5 §2 descreve o que falta (portar o `contraste.ts` para o `mobile-shared`).
3. **"Resolver: …" no Início** (53×20 no celular): fora do recorte desta tarefa.
4. **Varredura além das 16 telas**: as outras ~25 rotas do menu não passaram pelo axe. Para cobrir, basta acrescentá-las a `TELAS` em `acessibilidade/painel.spec.ts`.
