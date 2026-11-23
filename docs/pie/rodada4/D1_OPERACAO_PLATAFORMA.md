# D1 — Operação da plataforma (onda 4)

Data: 2026-11-22. Agente D1. Nada foi commitado.

## Resumo

As sete pendências da onda foram entregues, cada uma com teste que falha sem a correção:

1. **Convite novo do dono** (A1): `POST /superadmin/revendas/{id}/convite`. Só o dono da plataforma usa a rota, e o token vai só para o OWNER ativo do tenant. A trilha registra o ato, sem o token. O link anterior deixa de valer, porque o broker apaga o token antigo.
2. **Tela de operadores** (C3): listar, criar (o papel padrão é suporte), trocar o papel, desativar e reativar. A plataforma nunca fica sem um dono ativo. O operador novo cadastra o 2FA no primeiro login, pelo fluxo de sempre.
3. **Fatura: cancelar e 2ª via** (C3). Fatura paga não pode ser cancelada. A 2ª via reaproveita a cobrança enquanto ela ainda vale no PSP. Se ela venceu, emite outra pelo mesmo emissor fail-closed.
4. **`AssinaturaDialog`** (B1): o select mostra só a situação atual e os destinos que o enum `SituacaoAssinatura::destinos()` aceita. O backend manda essa lista em `destinos_assinatura`, e o TS não repete a tabela.
5. **Assinaturas divergentes da B1 no painel.** A regra virou `SuperAdminService::assinaturasDivergentes()`, usada pelo painel (badge "Aguardando plano da rede") e por `saas:licenca:status`.
6. **Migração** (A2): `conectar`, `diagnosticar` e `simular` respondem com uma mensagem genérica e chamam `report($e)`. O `diagnosticar` também grava a mensagem genérica em `migracoes.erro`, porque o `show` devolve esse campo e a mensagem crua chegaria ao cliente por ali. A tela agora exibe `message` e passou a avisar quando a simulação falha (antes ficava muda).
7. **Troca de senha pelo próprio usuário** (A1): `PUT /api/admin/seguranca/senha`.
   - Exige a senha atual e aplica a política de senha que já existe (`PasswordPolicyService::regra()`, a mais rígida entre as empresas que o usuário alcança).
   - Revoga os outros tokens do usuário e mantém o atual.
   - Token de app recebe 403 pelo middleware `painel`.
   - Na licença a rota é `livre`: uma revenda suspensa ainda consegue tirar da conta quem entrou com uma senha vazada.
   - A tela é o cartão "Trocar senha" em **Segurança**, que já estava no menu do usuário (`AppShell`, item Segurança). O `AppShell` não foi tocado.

## Arquivos e linhas

### Backend

| O quê | Onde |
|---|---|
| Rotas | `erp-novo/routes/api.php`: `:162` (seguranca/senha, com `throttle:login`), `:1091` (convite), `:1094-1096` (operadores), `:1111-1112` (cancelar e segunda-via). Todas as rotas da plataforma ficam no grupo `$dono`, dentro do grupo que já tem `plataforma.owner` |
| Licença | `app/Http/Middleware/RecursoPorRota.php:75`: `admin/seguranca/senha` é `livre`. As rotas `superadmin/*` já caíam em `plataforma` pelo prefixo |
| Manifesto | `app/Console/Commands/ApiManifestGerar.php:123`: `PUT api/admin/seguranca/senha` em `ADMIN_SEM_PERMISSAO_APROVADAS` (a pessoa cuida da própria credencial, como no 2FA). `php artisan api:manifest` gerou **637 endpoints** |
| Convite | `app/Domain/Saas/TenantProvisioningService.php:180` (`reemitirConvite`) e `app/Http/Controllers/Api/SuperAdmin/RevendaController.php:23` |
| Operadores | `app/Domain/Saas/OperadoresDaPlataforma.php` (novo). Invariante em `:56`, com `lockForUpdate` sobre os donos ativos. Ao desativar, apaga os tokens. `app/Http/Controllers/Api/SuperAdmin/OperadorController.php` (novo): senha inicial com mínimo de 12 caracteres, letras maiúsculas e minúsculas e números. `papel` continua fora do `$fillable` e é gravado por `forceFill` |
| Fatura | `app/Domain/Saas/FaturamentoPlataforma.php`: `:160` `cancelar`, `:189` `segundaVia`, `:225` `validadeDaCobranca`. A emissão (`:350`) passou a usar a mesma conta de validade. `app/Http/Controllers/Api/SuperAdmin/FaturaController.php:39,48` |
| Destinos e divergência | `app/Domain/Saas/SuperAdminService.php:73-74` (campos em `empresas()`) e `:90` (`assinaturasDivergentes`). `app/Console/Commands/SaasLicencaStatus.php:128` passou a chamar o serviço |
| Migração | `app/Http/Controllers/Api/SuperAdmin/MigracaoController.php:111,138,221` |
| Senha | `app/Http/Controllers/Api/SegurancaController.php:107` (`trocarSenha`). Trilha `senha.trocada` em `security_events` |

### SPA

| O quê | Onde |
|---|---|
| API | `frontend/src/features/superadmin/api.ts`: tipos `SaOperador`, `destinos_assinatura` e `assinatura_divergente`; hooks `useSaFaturaAcoes`, `useSaOperadores`, `useSaOperadorAcoes` e `useSaReemitirConvite` |
| Empresas | `SaEmpresasPage.tsx`: botão "Novo convite do dono" com confirmação (`ConviteDialog`); `ConviteLink` extraído e compartilhado com a "Nova revenda"; badge de divergência; select de status vindo do backend |
| Faturas | `SaFaturasPage.tsx`: ações "2ª via" e "Cancelar fatura", só para fatura aberta. O cancelamento exige motivo com 3 caracteres ou mais |
| Operadores | `SaOperadoresPage.tsx` (novo), rota `/superadmin/operadores` (`SaRoutes.tsx`, só para o dono) e menu "Operadores" no grupo Segurança (`SaLayout.tsx`, `soDono`) |
| Migração | `SaMigracaoPage.tsx` passou a exibir `message` |
| Senha | `frontend/src/features/seguranca/SegurancaPage.tsx` (`TrocarSenhaCard`) e `api.ts` (`useTrocarSenha`) |

### Testes

- **`tests/Feature/OperacaoDaPlataformaTest.php`** (novo, 10 testes): convite, operadores, cancelar e 2ª via, destinos e divergência, migração.
- **`tests/Feature/TrocaDeSenhaTest.php`** (novo, 4 testes).
- **`tests/Feature/OperacaoDaPlataformaSobRlsTest.php`** (novo, Postgres). Acrescentado ao filtro `test:pgsql-rls` do `composer.json`.
- **`tests/Feature/MigracaoFerramentaTest.php`:** o teste de `conectar` agora exige a ausência de `erro`, em vez da presença.
- **SPA:**
  - `features/superadmin/OperacaoDaPlataforma.test.tsx` (novo, 5 testes);
  - `features/seguranca/TrocarSenha.test.tsx` (novo, 2 testes).

## Provas: sem a correção, falha; com ela, passa

Cada correção foi removida com Edit, o teste foi rodado e a correção foi restaurada com Edit.

| Correção removida | Resultado sem ela |
|---|---|
| Trilha `revenda.convite_reemitido` | "convite novo do dono…": `null is not null` |
| Convite no grupo `$todos` em vez de `$dono` | "convite so para revenda com dono e so pelo dono": o suporte recebeu 404 em vez de 403, porque passou do papel |
| Checagem do último dono | "a plataforma nunca fica sem dono ativo": 200 em vez de 422 |
| `where('ativo', true)` na contagem de donos (um dono inativo passa a contar) | mesmo teste: 200 em vez de 422 |
| Apagar os tokens do operador desativado | mesmo teste: `1 is identical to 0` |
| Recusa de cancelar fatura paga | "cancela so fatura aberta…": 200 em vez de 422 |
| Reaproveitar a cobrança válida (`$reusada = false`) | "segunda via reusa…": `false is identical to true` |
| 2ª via sem o `emissor()` fail-closed (driver direto, sem credencial) | "segunda via nova em producao sem credencial": 500 em vez de 503. O `FakePixDriver` ainda barra em produção, mas por outra exceção, sem tratamento: as duas travas valem |
| `destinos_assinatura` com todos os estados | "empresas trazem destinos…": arrays diferentes |
| `assinatura_divergente` sempre falso | mesmo teste: `false is true` |
| `erro => $e->getMessage()` de volta no `diagnosticar` | "diagnosticar e simular nao devolvem…": a resposta continha `10.0.0.9` |
| Conferência da senha atual | "troca com a senha atual…": 200 em vez de 422 |
| Revogação dos outros tokens | mesmo teste: `[id atual]` diferente de `[ambos]` |
| Regra da política de senha | "segue a politica de senha": 200 em vez de 422 |
| `admin/seguranca/senha => livre` | "revenda suspensa ainda troca a senha": 402. O controle do teste (PUT `politica-senha` = 402) mostra que a suspensão estava valendo |
| (Postgres) `plataforma.owner` tirado do grupo autenticado da plataforma | `OperacaoDaPlataformaSobRlsTest`: a lista de empresas não enxerga a revenda (`null is not null`, `:91`). O convite segue funcionando porque o próprio serviço usa `ConexaoDeOwner`: a proteção é dupla de propósito, como no provisionamento |
| (SPA) select com todos os estados | "assinatura só oferece os destinos…" reprova |
| (SPA) cancelar sem exigir motivo | "cancelar fatura exige motivo…" reprova |
| (SPA) ações também em fatura paga | "fatura paga não oferece cancelar nem 2ª via" reprova |
| (SPA) troca de senha sem enviar a atual | "envia a senha atual e a nova" reprova |

O guardião `PapelDaPlataformaTest` também cobre as rotas novas automaticamente:

- toda rota declara um papel;
- o suporte recebe 403 nas rotas só do dono.

`LicencaPorRotaGuardiaoTest` e `ApiContratoDriftTest` passam com o manifesto regenerado.

## Resultados com as correções

- **Lote sqlite** (`OperacaoDaPlataformaTest`, `TrocaDeSenhaTest`, `MigracaoFerramentaTest`, `PapelDaPlataformaTest`, `LicencaPorRotaGuardiaoTest`, `ApiContratoDriftTest`): tudo verde.
- **Portão Postgres** (banco `pie_d1_rls`, filtro inteiro de `test:pgsql-rls` com o teste novo, `--fail-on-skipped`):
  - 1ª rodada: 49/50. A falha foi `RlsCoberturaTest` "parcelas da condição de pagamento", porque a migration nova do D2 (`2026_11_22_0d2100_rls_em_condicaopagamento_parcelas`) chegou ao repositório depois que eu migrei o meu banco.
  - Depois de `migrate`, o `RlsCoberturaTest` deu 8/8. Não é defeito meu.
- **SPA:**
  - `npx vitest run`: **58 arquivos, 226 testes**, todos verdes;
  - `npx tsc --noEmit`: limpo.
- **`node scripts/pie-costura.mjs`:** 0 chamadas sem rota e 0 métodos divergentes.
  - Tirei o genérico `<...>` de um `saApi.post` para o script enxergar a chamada do convite.
- **Suíte PHP inteira (sqlite):** ver "Execução final".

## Decisões

- **O cancelamento não reativa a assinatura.** A suspensão pode ter outro motivo (trial vencido, decisão do dono). O diálogo avisa que é preciso ajustar em Empresas > Assinatura.
- **A cobrança no PSP não é cancelada,** porque o contrato `PixDriver` não tem essa operação. Ela expira sozinha. Um pagamento tardio cai no `baixar()` como "não está aberta", com log do txid.
- **Validade da cobrança:**
  - a regra é `max(vencimento, dia da emissão) + carência`, até o fim do dia;
  - o `updated_at` da fatura aberta marca a última emissão, porque não há coluna `expira_em` e migration nova é do D2.
  - A emissão mensal passou a usar a mesma conta. Ela só muda o caso de emissão depois do vencimento (rodada manual atrasada), que antes recebia uma cobrança já expirando.
- **Senha inicial do operador:** é definida pelo dono, com piso de 12 caracteres e complexidade. Quem vincula o 2FA é o operador, no primeiro login. Não existe broker de convite para `platform_admins`: ver Pendências.
- **E-mail do operador:** o valor é gravado como digitado (só com `trim`), porque o login da plataforma compara o e-mail exatamente.

## Pendências

- **Convite por link para operador da plataforma.** Hoje o dono conhece a senha inicial e poderia, em tese, fazer o primeiro login e cadastrar o 2FA no lugar do operador. Um broker de convite para `platform_admins` resolveria. Isso precisa de tabela, ou seja, de migration.
- **2ª via com txid novo:** um retorno do PSP atrasado, com o txid antigo e chegando depois da reemissão, é recusado com "Fatura não encontrada" e log. Só acontece se o pagamento entrar perto do vencimento da cobrança antiga.
- **Fatura cancelada ocupa a competência:** com `unique(assinatura_id, competencia)`, não há como emitir outra fatura para a mesma competência. Refaturar exige decisão comercial (crédito ou ajuste).
- **`definir-senha`** (fluxo do convite) não revoga os tokens que existiam. Não mexi, porque está fora do escopo.
- **Banco `pie_d1_rls`:** pode ser descartado.

## Execução final

- **Suíte PHP inteira (sqlite), com todas as correções e com o trabalho em paralelo do D2 e do D3 na árvore:**
  - **2227 passed, 50 skipped** (os Pg/RLS), **0 failed**, 8748 asserções, 1164 s.
- **Portão Postgres:**
  - depois do `migrate` com a migration do D2, `RlsCoberturaTest` deu 8/8;
  - os outros 49 do filtro já tinham passado.
