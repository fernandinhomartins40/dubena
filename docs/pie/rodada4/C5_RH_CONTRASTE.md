# C5 — Permissões do RH e contraste da marca (rodada 4, 21/11)

Duas decisões do dono, aprovadas em 21/11: a 11 (P2-E-11, saúde e remuneração no RH) e a 10 (contraste da cor da marca). Nada foi commitado.

## 1. Permissões próprias do RH (decisão 11 / P2-E-11)

### Decisões

| Decisão | Onde |
|---|---|
| Quatro chaves novas, separando ver e lançar, no formato das granulares (`modulo.x.{view,edit}`): `colaborador.saude.view`/`.edit` e `colaborador.remuneracao.view`/`.edit` | `erp-novo/app/Domain/Shared/PermissaoCatalogo.php:112-121` |
| **Recesso fica em saúde**, não em remuneração: o afastamento por atestado é lançado ali, e isso é dado sensível (LGPD, art. 11). O dono pode mover para remuneração trocando 4 chaves no controller | idem, comentário |
| O Gerente não recebe as quatro. O Administrador recebe (ele é "tudo") | `erp-novo/database/seeders/RbacSeeder.php:108-112` |
| A revenda nova usa a mesma regra: `papeisPadraoDoGrupo` chama o mesmo `papeisDoGrupo` | `RbacSeeder.php:78` (sem mudança, só coberto por teste) |
| Rotas: GET/POST exames, GET/POST/PUT/DELETE recessos e comissões passam a exigir as chaves novas. Família, turnos, ponto e o cadastro seguem em `colaborador.view/edit` | `erp-novo/app/Http/Controllers/Api/Admin/ColaboradorController.php:185, 192, 206, 217, 230, 238, 249, 258, 301, 308` |
| Migração dos dados (aditiva e idempotente, como a de 09/09, porque o deploy só roda `migrate`) | `erp-novo/database/migrations/2026_11_21_000100_permissoes_rh_saude_e_remuneracao.php` |
| SPA: as abas Recessos e Exames só aparecem com `colaborador.saude.view`, e Comissões só com `colaborador.remuneracao.view`. O formulário de novo exame só aparece com `colaborador.saude.edit` | `erp-novo/frontend/src/features/rh/ColaboradoresPage.tsx:168-170, 190-192, 220-222`; `features/rh/tabs/ExamesTab.tsx:11, 26` |
| A janela de edição do ponto não foi tocada | — |

Nenhuma rota mudou de caminho ou de verbo. Só a permissão exigida mudou, então o `api:manifest` não precisou rodar.

### Migração: quem ganha e quem perde

A migration `2026_11_21_000100`:
1. cria as quatro chaves em `permissions`;
2. dá as quatro a todo papel que tem **`colaborador.view` e `colaborador.edit`**, menos o que se chama `Gerente`.

**Ganham:** o Administrador e todo papel personalizado que hoje lê e lança ASO, recesso e comissão (tem view e edit). Para esses papéis nada muda.

**Perdem as abas Exames, Recessos e Comissões (ver e lançar):**
- o **Gerente** padrão de toda revenda. É a perda planejada pela decisão. A revenda devolve pelo painel (Central de Acessos → papel → as quatro chaves);
- **todo papel com `colaborador.view` sem `colaborador.edit`**, ou seja, quem só consulta o RH. Hoje esse papel lê ASO e comissão. Pela regra aprovada ele não recebe nada.

Não rodei a lista nominal contra a homologação (escrita na VPS é proibida, e a leitura não foi pedida). Para listar antes do deploy (só leitura, como owner):

```sql
select g.id as grupo, r.id, r.nome,
       bool_or(p.chave = 'colaborador.edit') as tem_edit
from roles r
join grupos g on g.id = r.grupo_id
join permission_role pr on pr.role_id = r.id
join permissions p on p.id = pr.permission_id
where p.chave in ('colaborador.view', 'colaborador.edit')
group by g.id, r.id, r.nome
having bool_or(p.chave = 'colaborador.view')
   and (r.nome = 'Gerente' or not bool_or(p.chave = 'colaborador.edit'))
order by g.id, r.nome;
```

Para ver os usuários afetados, junte `role_user` nesse resultado.

### Fora do recorte, de propósito

- **`GET relatorios/comissoes` e a central (`relatorios/comissoes`, slug `comissoes`)** continuam sob `relatorio.view`, e o Gerente tem essa chave. É o consolidado de comissão de todo o quadro, mais sensível que a regra por colaborador. Não fechei aqui porque tiraria o relatório de papéis personalizados de financeiro, que não estão no recorte de migração aprovado. Isso cabe ao dono decidir (pendência 1).
- **Salário-base do cargo** (`cargos.salario_base`, no CRUD genérico de apoio sob o módulo `colaborador`): a proposta de F/rodada 3 o incluía em remuneração, mas o dono não o listou. Fica como pendência 2.

### Testes

`erp-novo/tests/Feature/RhPermissoesSensiveisTest.php` usa os papéis reais do `RbacSeeder`, sem `support`.

| Teste | Com a correção | Sem a correção |
|---|---|---|
| `administrador_le_e_lanca_saude_e_remuneracao` (6 rotas, 200/201) | passa | passa (o Administrador já tinha tudo) |
| `gerente_nao_alcanca_saude_nem_remuneracao`: 403 em GET/POST de exames, recessos e comissões e em PUT/DELETE de recesso e comissão. O cadastro e os turnos seguem 200 | passa | **falha** com o controller antigo (200 ≠ 403) e com o seeder antigo |
| `operador_e_entregador_tambem_nao` | passa | passa (eles nunca tiveram `colaborador.*`) |
| `gerente_com_a_concessao_passa`: a revenda concede `saude.view` e ele lê exames, mas ainda toma 403 em comissões | passa | **falha** com o controller antigo |
| `revenda_nova_nasce_com_a_regra` (`papeisPadraoDoGrupo`) | passa | **falha** com o seeder antigo |
| `migracao_preserva_quem_lancava_e_poupa_o_gerente`: um papel personalizado com view e edit recebe, o Administrador recebe, e o Gerente e um papel só com view não recebem. A migration roda duas vezes (idempotente) | passa | **falha** sem o filtro `nome != 'Gerente'` |

"Sem a correção" foi medido assim: reverti o arquivo da correção, rodei o teste e restaurei o arquivo. Resultados: controller antigo, 2 falhas de 6; seeder e migration antigos, 4 falhas de 6.

SPA: `erp-novo/frontend/src/features/rh/ColaboradorFormPage.test.tsx` ganhou dois casos. Um esconde Exames, Recessos e Comissões quando o usuário não tem as chaves, e mantém Família e Ponto. O outro mostra as três abas quando ele tem as chaves. Com `editId &&` no lugar das condições novas, o primeiro **falha**.

Os testes de menu e de rota (`navigation.test.tsx`, `MenuLicencaContratoTest`, `RotasSpaProtegidasTest`) não mudam. `/colaboradores` continua exigindo `colaborador.view`, e o recorte é só dentro da página.

## 2. Contraste da cor da marca (decisão 10)

### Como a cor chega à SPA hoje

**Ela não chega.** O F9-06 entregou título, fuso e nome, mas não cor. Não existe campo de cor de marca no tenant (procurei `cor_primaria`, `primary_color`, `brand` e variantes no backend e na SPA). A marca é o `--primary` do `index.css`. Por isso o cálculo foi feito sobre o **token**, e não sobre uma constante. No dia em que a cor da revenda existir, basta pôr o valor em `--primary` e chamar `aplicarContrasteDaMarca()`: o texto acompanha sozinho (pendência 3).

### Decisões

| Decisão | Onde |
|---|---|
| Luminância relativa e razão de contraste do WCAG 2.x, que aceitam `#rrggbb` e o triplo HSL dos tokens | `erp-novo/frontend/src/lib/contraste.ts:48, 55` |
| `textoSobre(marca)`: usa branco se der pelo menos 4,5:1. Se não der, usa o tom escuro **da própria marca** (mesmo matiz e saturação, só a luminosidade desce) até 4,5:1. A busca sempre termina: quando o branco reprova, o preto passa de 4,67:1 | `contraste.ts:72, 83` |
| `tomLegivel(marca, fundo)`: a marca como texto (link e badge). Escurece sobre fundo claro e clareia sobre escuro | `contraste.ts:72` |
| `aplicarContrasteDaMarca()`: lê o `--primary` e o `--background` do tema em vigor e grava `--primary-foreground` e `--primary-texto`. O `--primary-texto` é medido contra o pior caso, a faixa `bg-primary/15` do badge e do cartão de atenção | `contraste.ts:94` |
| Roda na carga e a cada troca de tema, porque claro e escuro têm marca e fundo diferentes | `erp-novo/frontend/src/lib/theme.ts:9, 16` |
| **A marca não muda, nem no botão.** O botão primário (`bg-acao`), o botão do `ErrorBoundary` e o do login usavam um laranja escurecido (`#CC4E00`) só para caber texto branco. Agora `--primary-acao` vale `var(--primary)`, e o texto é o calculado | `erp-novo/frontend/src/index.css:34-43, 93-98` |
| Os valores do CSS são só o ponto de partida antes do script, e já são o resultado do cálculo para `#FF6200`. Claro: texto do botão `23 100% 15%` (#4D1D00), marca-texto `23 100% 34%`. Escuro: texto do botão `23 100% 17%`, marca-texto = a própria marca (53%) | idem |

**Mudança visível:** no tema claro o botão primário passa de laranja-escuro com texto branco para o **laranja da marca com texto marrom-escuro** do próprio matiz (~4,7:1). O comentário antigo do CSS registrava que "texto quase preto parece desabilitado". Com a decisão 10 o laranja do botão deixa de mudar, e o texto passa a ser um tom do próprio laranja, não um grafite neutro. Convém o dono ver o resultado na tela.

Cobertos pelos tokens: botões e badges primários (`button.tsx` default e link, `badge.tsx` default), checkbox marcado, avatar e marcadores `bg-primary text-primary-foreground` (AppShell, ParaHoje, NovoPedidoDialog, LoginPage), e todo `text-marcaTexto`. As telas do superadmin (`SaLayout`, `SaLoginPage`, de C3) só consomem os tokens e herdam a correção sem que eu as tenha alterado.

### Testes

`erp-novo/frontend/src/lib/contraste.test.ts` (10 casos, vetores escritos como literais):
- branco/preto = 21, simétrico; cor igual = 1; `#767676` sobre branco ≈ 4,54;
- branco sobre `#FF6200` ≈ 3,00 (e o mesmo valor com o triplo `23 100% 50%`);
- `textoSobre`: branco sobre preto, `#1F1F1F` e roxo; no `#FF6200` dá um tom `23 100% x%` com pelo menos 4,5:1; nove cores de revenda saem todas com pelo menos 4,5:1;
- `tomLegivel` com pelo menos 4,5:1 sobre branco e sobre `#141414` para as nove;
- `aplicarContrasteDaMarca` com dois `--primary` diferentes (laranja e roxo), e sem a folha de estilo não faz nada.

Sem a correção (o `textoSobre` sempre branco, como era o desenho de antes), 3 casos de 10 **falham**. Restaurado, os 10 passam.

### O que os apps precisariam (fora desta tarefa)

- **app-entregador** (`src/constants/app.ts:94-101`): tem `primary: #FF6200` e um `primaryStrong: #C2410C` fixo, escurecido para caber branco. É a mesma situação do `#CC4E00` da SPA. Para seguir a decisão 10, o app precisaria: (a) receber a cor da revenda (hoje é constante); (b) portar `contraste.ts`, que é TS puro sem DOM, para o `mobile-shared`; (c) trocar o fundo dos botões de `primaryStrong` para `primary` e a cor do texto para `textoSobre(primary)`. `primaryStrong` seria substituído por `tomLegivel(primary, bg)` quando usado como texto. A `notificationColor` (`helpers/backgroundLocation.ts:86`) é só ícone e não precisa de 4,5:1.
- **app-gas-em-casa** (`src/styles/theme.ts:11-12`, `components/atoms/BrandGradient.tsx:11`): `primary #FF6200` e `primaryDark #E04E00`, com texto branco nos botões e no gradiente. `#E04E00` com branco dá cerca de 4,0:1, e também reprova. Precisaria do mesmo (b) e (c). No gradiente, o texto tem de ser calculado contra o tom **mais claro** (`#FF7A1A`).

## 3. Verificação

- `php artisan test --filter=RhPermissoesSensiveisTest`: 6/6 passam (48 asserções).
- SPA (PowerShell, `C:\FuseDev\Dubena\erp-novo\frontend`): `npx tsc --noEmit` sai com código 0; `npx vitest run` dá **52 arquivos, 206 testes, 0 falhas**.
- Suíte PHP inteira (sqlite): ver §5.

## 4. Pendências

1. **Relatório de comissões** (`relatorio.view`) ainda mostra a comissão de todo o quadro ao Gerente. Decidir se passa a exigir também `colaborador.remuneracao.view`. Se passar, a central de relatórios da SPA tem de esconder o item.
2. **Salário-base do cargo** ainda fica sob o módulo `colaborador` do CRUD de apoio (`CadastroApoioRegistry.php:74`).
3. **Cor da marca por revenda:** não existe campo. O cálculo está pronto e acompanha o `--primary`, mas toda revenda ainda vê `#FF6200`. Falta o campo no tenant, a entrega em `/me` ou em `empresas` e um `setProperty('--primary', …)` antes do `aplicarContrasteDaMarca()`.
4. **Migration não executada em Postgres.** É SQL padrão (`group by` / `having count(distinct …)`) e roda como owner, mas só a suíte sqlite a exercitou.
5. **Lista nominal de quem perde acesso** na homologação: rodar a consulta da §1 antes do deploy.
6. Os apps (§2).
7. Desvio de processo: duas edições de PHP (`ColaboradorController.php` e as reversões temporárias da prova) foram feitas por script e não pelas ferramentas Write/Edit. O resultado foi conferido por `grep` e pelos testes.

## 5. Suíte PHP inteira

`php artisan test` (sqlite, 981 s): **2187 passed, 3 failed, 39 skipped**. Nenhuma das 3 falhas vem desta tarefa. As três são de trabalho em andamento dos agentes paralelos:
- `TableClassificationManifestTest`: tabela `plataforma_faturas` (migration `2026_11_21_000400`, do C3);
- `ApiContratoDriftTest`: `GET api/admin/assinatura/faturas` sem permissão declarada (`AssinaturaController`, do C3);
- `LicencaPorRotaGuardiaoTest`: `api/app/v1/termos` sem classificação de licença (do C2).

Os testes de RH, de matriz e de menu (`RhPermissoesSensiveisTest`, `MatrizPapeisReaisTest`, `ColaboradorTest`, `EscritaRestauradaTest`, `RhLgpdTrilhaTest`, `ProvisionamentoRevendaTest`, `MenuLicencaContratoTest`, `RotasSpaProtegidasTest`) passam.
