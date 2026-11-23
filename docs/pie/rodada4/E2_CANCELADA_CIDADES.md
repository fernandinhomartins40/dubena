# E2 — Assinatura cancelada só leitura; cidades só pela plataforma (onda 5)

Data: 2026-11-22. Agente E2. Nada foi commitado. Construído em cima do trabalho do D1, que estava no working tree, sem reverter nada.

## Resumo

1. **Cancelada = só leitura.**
   - A revenda com a assinatura do tenant `cancelada` consulta e exporta.
   - Não cria nem altera nada, nem no painel nem pelos apps: responde 402 com `motivo: assinatura_cancelada`.
   - A regra vale **pelo método HTTP**, no ponto central (`RecursoPorRota`), e não rota a rota: escrita nova já nasce barrada.
   - Continuam liberados:
     - nota fiscal já iniciada;
     - login, logout e `/me`;
     - troca de senha;
     - "Meu plano" e "Minhas faturas";
     - webhooks.
   - "Sem assinatura nenhuma" não muda: continua só sem os módulos opcionais.
2. **Cidades: só a plataforma edita.**
   - Saíram do painel da revenda as rotas `POST/PUT/DELETE admin/cidades` e as permissões `cidade.create/edit/delete`.
   - Uma migration aditiva tira essas chaves da tabela e dos papéis.
   - A revenda continua lendo o catálogo (`GET admin/cidades`) e escolhendo as cidades que atende (`GET/PUT admin/empresas/{id}/cidades`).
   - A conferência do código IBGE (F3-08), que só existia na porta da revenda, foi para o CRUD do superadmin. Sem isso, a única porta de escrita que sobrou ficaria sem ela.

## Item 1 — cancelada só leitura

### Backend

| O quê | Onde |
|---|---|
| Cancelada entra em `nucleoSomenteLeitura()` | `erp-novo/app/Domain/Saas/SituacaoAssinatura.php:70` |
| 402 próprio da cancelada: "somente leitura: consulte e exporte" e "contrate um plano". O texto da suspensa ("regularize") não serve para contrato encerrado | `erp-novo/app/Domain/Saas/LicencaService.php:219` |
| Escritas que só leem, liberadas no só-leitura (vale também para a suspensa) | `erp-novo/app/Http/Middleware/RecursoPorRota.php:201` (`ESCRITA_QUE_SO_LE`), `:231` (porta), `:282` (`soLe`) |
| "Meu plano" devolve `somente_leitura: true` para a cancelada | sem mudança: `AssinaturaController` já lia o enum |

A porta fica depois de `exigir()`. Por isso, um módulo liberado por cortesia (override) para uma cancelada também lê e não grava.

**Varredura de método × efeito colateral.**

POSTs que só leem:
- `admin/clientes/exportacao`: os campos vão no corpo; grava só a trilha da extração;
- `admin/empresas/{id}/ativar`: troca a empresa consultada.

Os dois entraram na lista de exceções. Antes eles também quebravam a promessa da B1 de que a revenda suspensa "consulta e exporta".

GETs que gravam: rodei um script que lê o corpo do método de controller de cada GET de `admin`, `app` e `me` (`scratchpad/e2/gets.php`). Ele encontrou:
- `config-global`, `fiscal/config` e `central/config`: `firstOrCreate` da linha de configuração padrão. Decidi **deixar passar**: é a inicialização de um padrão vazio, não altera dado de negócio. Barrar transformaria a leitura em 402;
- `crm/mala-direta`: grava trilha. É módulo opcional e a trilha é da leitura.

Os PDFs (comanda, recibo, vale, duplicata, contrato de comodato) foram conferidos à mão e não gravam nada.

Limite: o script lê só o corpo do controller, não os serviços chamados por ele.

**Apps.**
- O login dos apps já exige `app_entregador`/`app_consumidor` (B1), que a cancelada não tem. Sem cortesia, ela já não entra.
- Com cortesia, o só-leitura segura a escrita: `GET jornada` responde 200 e `POST jornada/iniciar` responde 402.
- `app/v1/logout`, `token` e `devices` seguem `livre`.

**Webhooks.**
- `pix/webhook`, `pabx/chamada` e `superadmin/faturas/retorno` ficam fora do grupo `licenca.rota`. Não mudaram.
- A ponte `legado/*` também não passa por `licenca.rota`. Já era assim antes; ver pendências.

### SPA

- **Faixa no topo do painel** quando `somente_leitura` é verdadeiro: "Assinatura cancelada — somente leitura… Ver Meu plano" (o texto da suspensa é equivalente).
  - Componente: `erp-novo/frontend/src/features/assinatura/AvisoSomenteLeitura.tsx`.
  - Fica em `erp-novo/frontend/src/layouts/AppShell.tsx:356`.
  - Lê o mesmo "Meu plano" da B1 (chave `['meu-plano']`), pelo hook novo `features/assinatura/useMeuPlano.ts`. O hook ficou num arquivo separado porque a lazy route da página só aceita componentes exportados (o `tsc` acusou).
- **Texto da cancelada** no aviso do "Meu plano": `MeuPlanoPage.tsx:29`.
- **Toast do 402:** sem mudança. Ele já exibe a `message` do backend.

## Item 2 — cidades só pela plataforma

| O quê | Onde |
|---|---|
| Rotas `POST admin/cidades`, `PUT/DELETE admin/cidades/{id}` removidas. Ficam `GET admin/cidades` e `GET/PUT admin/empresas/{id}/cidades` | `erp-novo/routes/api.php:206` |
| `store`/`update`/`destroy`/`validar`/`conferirIbge` saíram do controller da revenda | `erp-novo/app/Http/Controllers/Api/Admin/CidadeController.php` |
| Conferência IBGE (código inexistente → 422; UF divergente → 422) no CRUD da plataforma | `erp-novo/app/Http/Controllers/Api/SuperAdmin/PainelController.php:99`, `:114` |
| Catálogo de permissões: `'cidade' => ['view']` | `erp-novo/app/Domain/Shared/PermissaoCatalogo.php:67` |
| Migration aditiva: apaga `cidade.create/edit/delete` de `permissions` e de `permission_role`. O `down` devolve as chaves, sem as concessões | `erp-novo/database/migrations/2026_11_22_0e2100_cidade_editada_so_pela_plataforma.php` |
| Manifesto | `php artisan api:manifest`: **634 endpoints** (eram 637) |

**Por que a migration apaga as chaves em vez de deixá-las inertes:** o `RbacSeeder::papeisPadraoDoGrupo` (usado no provisionamento) dá ao Administrador **todas** as linhas de `permissions`. Uma chave morta continuaria sendo concedida a toda revenda nova.

**O CRUD do superadmin cobre o que a revenda fazia:**
- os mesmos campos (`nome`, `uf`, `cod_ibge`, `centro_lat/lng`, `ativo`);
- a mesma conferência IBGE, agora movida para lá;
- trilha `cidade.salva/atualizada/excluida`, já coberta pelo `MigracaoFerramentaTest`.

**SPA:** nenhuma tela da revenda chamava as rotas removidas. `geo/cidades` é o cadastro geográfico do grupo, outra tabela, e não foi tocado. O `pie-costura` dá 0 chamadas sem rota.

## Provas: sem a correção, falha; com ela, passa

Cada correção foi removida com Edit, o teste foi rodado e a correção foi restaurada com Edit.

| Correção removida | Teste que falhou |
|---|---|
| `CANCELADA` fora de `nucleoSomenteLeitura()` | `AssinaturaCanceladaSomenteLeituraTest`: painel (422 em vez de 402), meu plano (`somente_leitura` false), app (201 em vez de 402) |
| Ramo da cancelada no `bloqueio()` | painel: a mensagem não diz "somente leitura… exporte" |
| `soLe()` fora da porta | "exporta e troca de empresa": 402 na exportação |
| Só `empresas/{id}/ativar` fora da lista | mesmo teste: 402 na troca de empresa |
| Exceção de nota iniciada desligada | "conclui nota iniciada": 402 no cancelamento da nota |
| `admin/seguranca/senha` sem `livre` | "mantém sessão, senha e meu plano": 402 em vez de 200 |
| (Postgres) `assinaturaCorrente` sem `ConexaoDeOwner` | `AssinaturaDoTenantSobRlsTest::cancelada deixa a filial só leitura sob rls`: `false is true` |
| Rota `POST admin/cidades` de volta | `CidadePlataformaTest::revenda lê o catálogo mas não cria…`: 200 |
| `conferirIbge` fora do superadmin | `CidadeMunicipioIbgeTest::cidade de plataforma também confere`: 201 em vez de 422 |
| `cidade.create` de volta no catálogo | `CidadePlataformaTest::catálogo de permissões só tem leitura` |
| Migration sem os deletes | `CidadePlataformaTest::migration tira a escrita de cidade dos papéis` |
| (SPA) texto antigo da cancelada | `MeuPlanoPage.test.tsx`: "cancelada diz somente leitura…" |
| (SPA) faixa nunca renderiza | `MeuPlanoPage.test.tsx`: "faixa do painel avisa a cancelada e some na ativa" |

O controle `test_ativa_em_atraso_e_sem_assinatura_continuam_gravando` mostra que ativa, em atraso e "sem assinatura" seguem gravando.

## Resultados

- **Arquivos de teste:**
  - `tests/Feature/AssinaturaCanceladaSomenteLeituraTest.php` (novo, 6 testes);
  - `AssinaturaDoTenantSobRlsTest` (+1 teste Pg). O arquivo já estava no filtro `test:pgsql-rls`, então o `composer.json` **não** mudou;
  - `CidadePlataformaTest` (+3 testes, 1 reescrito);
  - `CidadeMunicipioIbgeTest` (1 teste reescrito para o superadmin).
- **Lote sqlite** (cidades, IBGE, drift, guardião, RBAC, menu × licença, migração): verde.
- **Portão Postgres** (banco limpo `pie_e2_rls`, `migrate` do zero, filtro inteiro com `--fail-on-skipped`): **51 passed, 0 skipped, 0 falhas**, 690 asserções.
- **SPA:**
  - `npx tsc --noEmit`: limpo;
  - vitest inteiro, depois de o hook ir para `useMeuPlano.ts`: 58 arquivos, 228 testes, todos verdes.
- **`node scripts/pie-costura.mjs`:** 634 rotas, 0 chamadas sem rota e 0 métodos divergentes.
- **Suíte PHP inteira (sqlite):** ver "Execução final".

## Decisões

- **Configuração padrão criada no GET** (`firstOrCreate`) passa no só-leitura. Não é dado de negócio.
- **A exceção de exportação e troca de empresa vale também para a suspensa.** A B1 prometia que a suspensa "consulta e exporta", mas a exportação de clientes é POST e levava 402.
- **Módulo opcional continua seguindo o plano:** a cancelada não tem plano vigente, então não lê `admin/relatorios`, a lista de `admin/notas` etc., como a suspensa. A nota que já existe (`notas/{id}/*`) segue acessível.

## Pendências

- **Leitura dos módulos opcionais pela cancelada.** Relatórios avançados, a lista de notas fiscais e o DRE dão 402, porque a cancelada não tem plano vigente. Se "consulta e exporta os próprios dados" deve incluir o que foi produzido em módulo opcional (os XMLs fiscais têm guarda legal de 5 anos), a porta precisa liberar os métodos seguros dos recursos do último plano contratado. Isso vale também para a suspensa. Decisão do dono.
- **2FA e revogação de sessões** (`admin/seguranca/2fa/*`, `admin/seguranca/sessoes*`) são núcleo e ficam barrados no só-leitura. A troca de senha passa. O mesmo argumento do D1 (tirar da conta quem entrou com senha vazada) vale para revogar sessão. Não mudei, porque não estava na decisão.
- **Ponte `legado/*`** não passa por `licenca.rota`: os APKs legados de uma revenda cancelada ainda gravam. Isso já valia para a suspensa e morre com os APKs (F9).
- **Jobs agendados** de uma revenda cancelada (cobrança, rotinas) não são HTTP e não foram tocados.
- **Banco `pie_e2_rls`:** pode ser descartado.

## Execução final

- **Suíte PHP inteira (sqlite), com todas as correções e com o trabalho em paralelo da onda na árvore:**
  - **2236 passed, 51 skipped** (os Pg/RLS), **0 failed**, 8791 asserções, 910 s.
  - A suíte rodou em paralelo com a prova Postgres, que tirou o `ConexaoDeOwner` do `LicencaService` por cerca de 1 min e o devolveu em seguida. No sqlite esse trecho não muda nada, e o resultado saiu verde mesmo assim.
- **Portão Postgres:** 51/51, 0 skipped. Ver "Resultados".
