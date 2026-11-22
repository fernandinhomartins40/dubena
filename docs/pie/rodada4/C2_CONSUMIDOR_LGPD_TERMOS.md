# C2 — Consumidor: LGPD, pagamento e termos (onda 3, 21/11)

Decisões do dono aplicadas: modelo **marketplace** (app único da plataforma), P2-B-05, P2-B-06, P2-B-07,
"cancelar com entregador a caminho" e P2-B-09/10. Nada commitado.

## 1. Formas de pagamento no app (P2-B-06)

A migration do C1 (`2026_11_21_000100_condicao_pagamento_entrega_e_app.php`) e o `$fillable` do model já
estavam na árvore. Consumo dela:

- `CatalogoMobileService::condicoes` (`app/Domain/Mobile/CatalogoMobileService.php:51`) — o `init` só manda
  `ativo && disponivel_app`. Mesma regra exposta em `condicaoDisponivelNoApp`.
- `PedidoMobileService::criarDoApp` (`app/Domain/Mobile/PedidoMobileService.php:124`) — a condição fora do app
  recebe **422** (`condicaopagamento_id`) antes de qualquer outra coisa. Fica no domínio, não no controller:
  qualquer caminho que crie pedido do app passa por aqui.
- App: `condicaoVigente` (`app-gas-em-casa/src/helpers/pedidoApp.ts`) — a condição escolhida que saiu do `init`
  cai para a primeira liberada (evita 422 quando a revenda desliga a condição com o app aberto). Usada em
  `home/index.tsx` e `carrinho.tsx`.

## 2. Termos e política por revenda (P2-B-07, marketplace)

| Peça | Onde |
|---|---|
| Termo da **plataforma** e texto **padrão** da revenda (config, com versão) | `erp-novo/config/termos_app.php` |
| Serviço (texto vigente, gravação, conferência e registro do aceite) | `app/Domain/Mobile/TermosAppService.php` (`daRevenda` :48, `registrarAceite` :112, `conferir` :136) |
| `GET /api/app/v1/termos?empresa_id=` (público, `throttle:marketplace`) | `app/Http/Controllers/Api/Mobile/AppTermosController.php` |
| `GET/PUT /api/admin/empresas/{id}/termos-app` (`empresa.view`/`empresa.edit`) | `EmpresaConfigController.php:466,475` |
| Aceite no login/cadastro (`termos.plataforma`, `termos.revenda`) | `AppAuthController.php:49,80,91,392,400` |
| Tabela `termos_aceites` (RLS canônica + GRANT na migration) e colunas LGPD em `clientes` | `database/migrations/2026_11_21_0c2100_termos_aceites_e_exclusao_lgpd.php` |
| Model | `app/Models/Cliente/TermoAceite.php` |
| Tela do painel (aba "Termos do app") | `frontend/src/features/empresas/TermosAppSection.tsx`, `EmpresaFormPage.tsx`, `api.ts` |
| App: tela de termos, Perfil → "Privacidade e termos", envio no login | `policies.tsx`, `helpers/termos.ts`, `login.tsx`, `sms.tsx`, `newuser.tsx`, `perfil/index.tsx`, `appStore.ts`, `user.service.ts` |

Decisões:

- **Dois termos.** Plataforma (opera o app) e revenda (vende, entrega, emite nota). A tela mostra os dois. O
  aparelho guarda a versão aceita da plataforma e a versão aceita **por revenda**; trocar de revenda ou a
  revenda mudar o texto traz a tela de volta (`termosPendentes`).
- **Versão da revenda = hash do texto.** Mesmo texto, mesma versão; qualquer mudança obriga a aceitar de novo.
  Sem texto gravado, vai o padrão da config com o nome da revenda e versão `padrao-<data>` — nunca o texto de
  outra revenda.
- **Aceite registrado no servidor** (`termos_aceites`: empresa, cliente, user, tipo, versão, `aceito_em`,
  `app_versao`) no login/cadastro, porque a escolha da revenda acontece antes do login e não há usuário para
  registrar antes. Versão diferente da vigente → 422 `termos.*`, conferido **antes** de criar o cliente no
  cadastro; o app reconhece e volta aos termos (`erroDeTermosVencidos`).
- **"Aceitar" bloqueado** enquanto os textos não chegam (`disabled={!termos}`); falha de rede mostra aviso e
  "Tentar novamente". A busca em `gasemcasa.com.br/termos.php` saiu.
- O bloco `termos` é **opcional** no servidor enquanto houver build antigo do app (ver pendências).
- A rota pública lê a revenda dentro de `AutomacaoPorEmpresa::naEmpresa` — sem isso, sob RLS, a configuração
  leria vazia e o app mostraria o padrão. Provado no Postgres.
- `/privacidade` (env `PUBLICO_*`) passa a ser a política **da plataforma**, linkada pela tela de termos
  (`url_privacidade`) e pelo Perfil.

## 3. Cancelar com entregador a caminho

O botão continua (o servidor aceita enquanto o efeito é PENDENTE). `textoConfirmaCancelamento`
(`app-gas-em-casa/src/helpers/pedidoApp.ts`) agora diz "O entregador já saiu com o seu pedido e está a caminho",
somado ao aviso de estorno quando pago. A tela do PIX não mudou (pedido recém-criado, não está em rota).

## 4. Exclusão de conta LGPD (P2-B-05)

`app/Domain/Cliente/ExclusaoDeContaService.php` (`excluirPeloTitular` :58), chamado por
`AppPerfilController::excluirConta`. `ClienteService::encerrarPeloTitular` foi removido (único chamador era este).

- Uma transação; idempotente por `clientes.lgpd_excluido_em`.
- Escritas pelo **query builder**: pelo Eloquent, o `Auditavel` copiaria o valor antigo de cada campo apagado
  numa linha nova de `audit_logs`.
- O `users` só é apagado se for **o usuário do app daquele cliente** (`cliente.user_id === token`) e não tiver
  colaborador, vínculo `empresa_user`, papel em `role_user` nem `support` — conferido pela conexão de owner,
  porque o vínculo de equipe pode estar em outra empresa que a RLS da requisição esconderia. Senão, **403** e
  nada é tocado. Nunca por e-mail.
- **Achado só no Postgres:** apagar o `users` leva em cascata a `tenant_memberships` que abre a fronteira da
  própria requisição; depois disso a RLS não deixa ler mais nada (o registro da trilha dava 404). O usuário é
  apagado por último (`:124`).
- `ClienteService::reativar` recusa (422) cliente com `lgpd_excluido_em` (`ClienteService.php:113`).
- Prazo em `config/lgpd.php` (`LGPD_RETENCAO_FISCAL_ANOS`, padrão 5). Fim da guarda:
  `php artisan lgpd:expirar-retencao-fiscal` (`app/Console/Commands/LgpdExpirarRetencaoFiscal.php`), diário
  03:45 em `routes/console.php`, empresa a empresa pela identidade de automação.
- Textos alinhados ao que o código faz: diálogo do app (`perfil/index.tsx`) e
  `resources/views/publico/excluir-conta.blade.php` (o prazo vem da config; a página prometia guardar o
  endereço, e ele não é guardado).

### Para o jurídico

**Apagado na hora, sempre:**
- Em `clientes`: e-mail, data de nascimento, RG, sexo, observações, nome fantasia, endereço do cadastro (rua,
  número, complemento, referência, CEP, rua/bairro, latitude/longitude).
- Tabelas: todos os telefones (`clientetelefones`), endereços de entrega (`cliente_enderecos`), traços de
  identidade (`cliente_identidades`: telefone, CPF, nome fonético, endereço), sugestões de cadastro duplicado
  (`cliente_revisoes`), aparelhos de push (`app_devices`), tokens de acesso e a linha de `users` do titular.
- `pedidos.entrega_telefone` de todos os pedidos dele.
- Cópias desses mesmos valores em `audit_logs` (cliente, usuário e o telefone nos pedidos). As linhas da trilha
  ficam (quem/quando/o quê); só os valores apagados saem delas.

**Guardado:**
- **Nome e CPF/CNPJ/IE**, só se houver nota fiscal do titular nas situações EMITIDA, AUTORIZADA, DENEGADA ou
  CANCELADA (rascunho e rejeitada não contam). Até `lgpd_reter_fiscal_ate` = 1º de janeiro do ano seguinte ao da
  última nota + N anos (N = 5 por padrão, CTN art. 173, I). Sem nota, o nome vira "Titular excluído" e o CPF
  some na hora. Vencido o prazo, o comando diário apaga.
- A **linha de `clientes`**, anonimizada e inativa: `pedidos.cliente_id` é restrictOnDelete, e os pedidos são
  registro da revenda (valores, datas, produtos — sem contato do titular).
- `termos_aceites`: o registro do consentimento (ids, versão, data). Sem IP.
- A trilha do ato (`audit_logs`, ação `encerrou_conta`): contagens e campos apagados, sem nenhum valor.

**Precisa de decisão do jurídico:**
1. **O prazo e o marco inicial** da guarda fiscal (config `LGPD_RETENCAO_FISCAL_ANOS`).
2. **Títulos em aberto.** A exclusão não depende de pendência financeira: o título fica, mas sem nome/CPF se
   não houver nota. A revenda pode ter base para guardar nome/CPF para cobrar (art. 7º, VI / art. 16).
3. **Não tocados:** interações de CRM (`clienteinteracoes.descricao`, texto livre), dependentes
   (`clientedependentes`, dados de terceiros), mensagem da avaliação (`pedido_avaliacoes.mensagem`), IPs em
   `audit_logs`/`login_logs` (o Marco Civil, art. 15, exige guardar registro de acesso por 6 meses).
4. **XML da NF-e autorizada não é guardado localmente** (não achei gravação no driver). Se a obrigação de
   guarda do XML for do emitente, isso é pendência fiscal, não LGPD.
5. **Controlador no marketplace:** os textos em `config/termos_app.php` tratam a plataforma como operadora do
   app e a revenda como quem vende. São rascunho operacional e precisam da revisão antes da publicação.

## 5. Ficha da loja (P2-B-09/10)

- `store-assets/gasemcasa/textos.md` reescrito: saiu "PIX ou cartão no app" e o nome de uma revenda e cidade;
  "Escolha a revenda" ficou, porque existe no marketplace.
- `store-assets/README.md`: seção "Revisão antes do envio" sinaliza `play/phone-02.png` e `raw/02-login-telefone.png`
  (nome e celular plausíveis), `raw/11-perfil.png` (idem), `raw/03` e `raw/04` (não conferidas), e a marca
  "Dubena" nas capturas. Nenhuma imagem foi gerada.

## Testes (com e sem a correção)

| Teste | Sem a correção | Com |
|---|---|---|
| `PieAppConsumidorContratoTest::test_p2_b_06_…` (payload literal do contrato) | sem a trava do pedido: `201 ≠ 422`; sem o filtro do init: arrays diferentes | passa |
| `ExclusaoDeContaLgpdTest` (4 testes, linha a linha, DELETE do app) | controller e service de HEAD: 4 falham; sem limpar a trilha: "a trilha ainda guarda …" | 4/4 |
| `TermosAppTest` (4) | sem `conferir` antes do cadastro: o cliente nasce com versão vencida (falha) | 4/4 |
| `ConsumidorLgpdTermosSobRlsTest` (Postgres, `DatabaseTransactions`) | sem o envelope na rota pública: 404; sem registrar o aceite: arrays diferentes; exclusão de HEAD: nome mantido; usuário apagado antes da trilha: 404 | 2/2 |
| `PaginasPublicasTest` | (a página prometia guardar o endereço) | passa |
| vitest app: `pedidoApp.test.ts` (cancelar em rota, `condicaoVigente`), `termos.test.ts` | cancelar em rota: falha sem a correção | 52/52 |
| vitest SPA: `TermosAppSection.test.tsx` | — | passa |

Ajustados porque a regra mudou: fixtures com `disponivel_app => true` em `MobileTest` e
`PieAppConsumidorContratoTest`; `MobileTest::test_perfil_get_update_delete` agora espera **403** (o usuário do
setUp é colaborador); `TrilhaAuditoriaTest` usa o serviço novo.

Execuções:
- Portão Pg/RLS (filtro completo do `composer test:pgsql-rls`, banco `pie_c2_rls`): **46 passed, 0 pulados**.
  `ConsumidorLgpdTermosSobRlsTest` entrou no filtro do `composer.json`.
- App: `npx vitest run` 52/52; `npx tsc --noEmit` limpo.
- SPA: vitest de `features/empresas` 6/6; `npx tsc --noEmit` limpo.
- `php artisan api:manifest`: 630 endpoints. `ApiContratoDriftTest` e `LicencaPorRotaGuardiaoTest` passam
  (`app/v1/termos` → `plataforma` em `RecursoPorRota`).
- Suíte PHP inteira (sqlite, 21/11): **2198 passed, 6 failed, 41 skipped**. As 6 falhas são do C3, nenhuma
  deste trabalho: 5 em `FaturamentoPlataformaSobRlsTest` (PDOException em sqlite: o teste não pula fora do
  Postgres) e 1 em `TableClassificationManifestTest` (`plataforma_faturas` fora da lista do teste).
- `LicencaPorRotaGuardiaoTest`: 3/3. `app/v1/termos` está classificada como `plataforma` em `RecursoPorRota`
  (rota pública lida antes do login, sem licença de tenant); `admin/empresas/{id}/termos-app` herda
  `admin/empresas` → `nucleo`.
- `pie-costura`: 0 chamadas sem rota, 0 métodos divergentes. As rotas novas têm consumidor.
  `POST pedidos/{id}/pagar` e `GET/PUT perfil/endereco` continuam sem consumidor: este trabalho não as usa nem
  as torna inúteis.

## Pendências

1. **`TableClassificationManifestTest`** falha por `plataforma_faturas` (tabela do C3, ainda fora da lista do
   teste). `termos_aceites` já está classificada em `config/saas_table_classification.php` e na lista.
2. Tornar `termos` **obrigatório** no login/cadastro quando o build antigo do app sair de circulação.
3. Capturas da loja com dado fictício e marca da plataforma (precisa de build; fora do escopo).
4. Validação jurídica (seção acima) antes de publicar.
5. ETL: um `etl:run` novo a partir do legado sobrescreveria por id os cadastros anonimizados (o legado ainda
   tem os dados). Depois do cutover isso deixa de existir; antes dele, não rode carga sobre titulares excluídos.
6. `termos_aceites` ficou com os grants padrão (inclui UPDATE/DELETE para `erp_app`); tornar a tabela somente
   inserção exige um REVOKE e atualizar o `GrantsSomenteLeituraTest`.
