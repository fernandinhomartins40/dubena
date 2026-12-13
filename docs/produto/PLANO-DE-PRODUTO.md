# Gás em Casa (repositório dubena): plano de produto

> Gerado em 13/12/2026 a partir da auditoria FUSE e de pesquisa de mercado. Commit: 9e543ea (clone raso da main). Para implementar com o Claude Code: comece pela seção 9.

## 1. Resumo em uma página

**O que é.** Um ecossistema para revenda de gás de cozinha (GLP, o "disk-gás"), feito para a distribuidora Dubena e preparado para virar SaaS:
- `erp-novo/`: ERP completo em Laravel 12 + React (pedidos, central de vendas, caixa, financeiro, cobrança com boleto e Pix, fiscal com NF-e e DANFE, estoque de vasilhames, comodato, vale-gás, Gás do Povo, frota, rastreamento, RH, CRM), multiempresa com isolamento por RLS do PostgreSQL (README.md).
- `app-gas-em-casa/`: app do consumidor em Expo, que escolhe a revenda que atende o endereço (marketplace) e permite pedir e pagar por Pix (`app-gas-em-casa/src/app/selecionar-revenda.tsx`, `(auth)/pix.tsx`).
- `app-entregador/`: app do entregador com jornada, navegação, missões de venda e visita, vale-gás, clientes novos e ganhos (`app-entregador/src/app/(app)/`).
- `ctrl-web/`: o ERP legado (Laravel 5.8), ainda em produção no cliente, que não deve ser alterado.

**Para quem.** (a) A Dubena, cliente atual, que precisa trocar o sistema de 2014. (b) Depois, outras revendas de GLP e água, que hoje usam planilha, sistemas genéricos ou o app da distribuidora.

**Por que alguém pagaria.** Revenda de gás vive de entrega rápida, controle de vasilhame, fiado e crédito, e agora do programa Gás do Povo. Um sistema que junta pedido por telefone (com bina), app do consumidor, app do entregador, nota fiscal e cobrança resolve o dia inteiro da revenda.

**Estado atual em uma frase.** "Completo em código" e em homologação; a virada (cutover) não foi ensaiada, faltam chaves externas (Firebase, certificado A1, Pix). Há itens de segurança e privacidade a tratar em particular, fora deste documento.

**Nota da matriz.** 72 (operacional, classe C), com um ajuste de -10 por itens de segurança.

**Recomendação.** Duas frentes, nesta ordem: (1) fechar a casa e fazer a virada da Dubena, que paga o projeto e vira o caso de referência; (2) reposicionar o ERP como SaaS para revendas de GLP com marca própria, aproveitando o momento do Gás do Povo, e manter "Gás em Casa" como a marca do app do consumidor (marketplace de revendas).

**Três próximos passos.**
1. Tratar em particular os itens de segurança e privacidade da auditoria FUSE (decisões do Charles).
2. Ensaiar o cutover em homologação com cronômetro e nomear o decisor GO/NO-GO (tarefa 4 e seção 11).
3. Abrir a frente SaaS com uma segunda revenda piloto (a fase F10 do plano SaaS depende de um segundo cliente, `docs/01-vigente/implementacao-saas/ESTADO_ATUAL.md`).

## 2. Nome, marca e domínio

- **Domínio da conta:** gasemcasa.com (`@` e `www` na VPS-A). A marca "Gás em Casa" fica para o app do consumidor e o site.
- **Divergência de domínio:** o código usa gasemcasa.com.br e subdomínios como `adm`, `erp`, `homolog-erp` e `api` (contexto, pendências; busca no código encontrou `https://adm.gasemcasa.com.br`). A conferência no Hostinger em 13/12/2026 mostrou **gasemcasa.com.br ocupado** (não está na conta Hostinger; pode estar com o cliente no Registro.br ou com terceiros, não verificado). Decisão do Charles: confirmar quem é o dono do .com.br; se não for do cliente, trocar tudo para gasemcasa.com.
- **O nome combina?** Para o consumidor, sim: diz exatamente o que entrega. Para vender o ERP a outras revendas, não: "Gás em Casa" soa como app de consumidor e é a marca que a revenda mostraria ao cliente final. Além disso, "Dubena" é o nome do cliente e não deve aparecer no produto genérico.
- **Nome sugerido para o ERP SaaS (conferido no Hostinger em 13/12/2026):**

| Nome | .com.br | .com | Comentário |
|---|---|---|---|
| GLP Gestor | livre | livre | Claro para o setor, sério, bom para SEO ("sistema GLP") |
| Botijão Pro | livre | livre | Fala a língua do revendedor; mais popular |
| GasDesk | livre | ocupado | Curto, moderno; .com ocupado |
| RevendaGás | ocupado | ocupado | Descartado |
| RevGas | ocupado | ocupado | Descartado |

Recomendação: **GLP Gestor** (glpgestor.com.br) para o ERP e "Gás em Casa" para o app do consumidor, com a frase "o app de pedir gás das revendas que usam o GLP Gestor" (inferido). Registrar antes de anunciar; marca no INPI não verificada.

## 3. O que o produto faz hoje

### 3.1 ERP (erp-novo)

Escala declarada no README: 26 domínios de negócio em `app/Domain/`, 49 controllers da API administrativa, 27 features na SPA, 95 migrations, 490 endpoints no manifesto validado por teste (`database/api-manifest.json`, `ApiContratoDriftTest`). A rodada 3 da auditoria registrou 2.103 testes PHP passando, 33 testes de Postgres com RLS e 181 testes da SPA (`docs/pie/rodada3/CONSOLIDADO_RODADA3.md`).

| Módulo | O que faz | Evidência |
|---|---|---|
| Pedidos e central de vendas | Pedido por telefone, balcão e app; central com fila | `erp-novo/app/Domain/Pedido`, `frontend/src/features/pedidos`, `.../central`, `.../central-vendas` |
| Telefonia (bina) | Identifica o cliente pela ligação a partir do PABX | `app/Domain/Telefonia/TelefoniaService.php`; `STATUS_FINAL.md` item 14 |
| Logística | Taxa de entrega por distância, roteirizador, jornada do entregador, distribuidor | `app/Domain/Logistica/` (`CalculadoraTaxaEntrega.php`, `RoteirizadorService.php`, `JornadaService.php`) |
| Rastreamento e cercas | Viagens, cercas inteligentes, grafo viário | `app/Domain/Monitora/` |
| Estoque e vasilhames | Estoque, inventário, custódia de vasilhame | `app/Domain/Estoque`, `app/Domain/Satelite/VinculoVasilhame.php` |
| Comodato | Contrato de comodato em PDF, vigilância e alertas | `app/Domain/Satelite/ComodatoService.php`, `ComodatoPdfService.php` |
| Vale-gás e convênios | Vale-gás com PDF, fechamento de convênio | `app/Domain/Satelite/ValeGasService.php`, `ConvenioFechamentoService.php` |
| Gás do Povo | Modo de venda do programa federal: cliente beneficiário + condição de pagamento + preço próprio, travado depois de criado | `app/Domain/Pagamento/GasDoPovoService.php` |
| Caixa e financeiro | Caixa, contas, movimentos, malote | `app/Domain/Caixa`, `app/Domain/Financeiro`; `STATUS_FINAL.md` (malote) |
| Cobrança | Boleto com CNAB e código de barras, Pix, pagamento online do pedido | `app/Domain/Cobranca/` |
| Fiscal | NF-e (XML), DANFE em PDF, cupom, IBPT, SPED Fiscal e Contribuições, NF de entrada, prontidão fiscal | `app/Domain/Fiscal/` |
| CRM | Sorteio para clientes | `app/Domain/Crm/SorteioService.php` |
| RH e frota | Cadastros de RH e frota | `app/Domain/Rh`, `app/Domain/Frota` |
| Relatórios e alertas | Relatórios e alertas operacionais | `app/Domain/Relatorio`, `app/Domain/Alerta` |
| Segurança e acesso | 2FA, CSRF, rate limit, auditoria, hierarquia de acesso | sinais da ficha (totp_2fa=47, csrf=76, audit_log=215); `docs/01-vigente/PLANO_CONTROLE_ACESSO_HIERARQUIA.md` |
| SaaS | Provisionamento de revenda nova, catálogo inicial, licença e limites por plano, "pronto para vender?", super admin com empresas, cidades, planos, migração e auditoria | `app/Domain/Saas/` (`TenantProvisioningService.php`, `CatalogoInicialRevenda.php`, `LicencaService.php`, `ProntoParaVenderService.php`); `frontend/src/features/superadmin/` |
| Multi-tenant por RLS | 154 policies isolando por empresa e grupo; role de runtime sem bypass | README.md |
| Migração do legado (ETL) | 28 migradores idempotentes com invariantes, trava contra recarga depois da virada | `app/Etl/`, README.md |
| Portões de produção | `cutover:check`, `golive:check --strict`, `banco:producao-check` | README.md |

### 3.2 App do consumidor (app-gas-em-casa)

| Funcionalidade | Evidência |
|---|---|
| Login por SMS, cadastro, políticas, vídeo de abertura e tutorial | `src/app/login.tsx`, `sms.tsx`, `newuser.tsx`, `policies.tsx`, `startupvideo.tsx`, `(tutorial)/` |
| Escolher a revenda que atende o endereço (marketplace por cidade, sem rebuild) | `src/app/selecionar-revenda.tsx` |
| Home, carrinho, endereço, Pix, acompanhar pedido, pedidos, perfil | `src/app/(auth)/` |

### 3.3 App do entregador (app-entregador)

| Funcionalidade | Evidência |
|---|---|
| Iniciar jornada, navegação, solicitações de entrega | `src/app/(app)/iniciar-jornada.tsx`, `navegacao.tsx`, `solicitacoes.tsx` |
| Venda em campo e missões de visita | `missao-venda.tsx`, `missao-visita.tsx`, `solicitar-venda.tsx` |
| Vale-gás, clientes, cliente novo, relatório de vendas, ganhos | `vale-gas.tsx`, `clientes.tsx`, `cliente-novo.tsx`, `relatorio-vendas.tsx`, `ganhos.tsx` |

### 3.4 Infraestrutura e publicação

- Deploy automático pela `main` com runner self-hosted (workflow `erp-novo.yml`), backup na VPS com restauração medida em 169 s.
- Roteiro de virada com 15 passos, 3 portões e 3 níveis de rollback (`deploy/CUTOVER_RUNBOOK.md`), script de virada do nginx que testa antes de aplicar (`deploy/`).
- Drivers fake para Firebase, FCM, fiscal e cobrança que lançam exceção em produção (README.md).
- No ar: gasemcasa.com respondeu em 11/12/2026 (contexto). O ERP novo não está em produção.

## 4. O que falta ou está quebrado

| # | Problema | Evidência | Impacto |
|---|---|---|---|
| F1 | Itens de segurança e privacidade apontados na auditoria FUSE | tratados em particular, fora deste documento | Alto |
| F3 | Cutover escrito e não ensaiado; coluna "tempo medido" vazia; decisor GO/NO-GO não nomeado | `STATUS_FINAL.md` §2 (T6.1, T6.3, T6.5, T6.7) | Virada sem saber se cabe na janela |
| F4 | Smoke test humano com o legado ao lado não feito | `STATUS_FINAL.md` T6.4 | Virada sem validação do negócio |
| F5 | Chaves externas ausentes: Firebase (login do app), certificado A1 (nota fiscal, nenhuma empresa tem), Pix (dois segredos de webhook), Sentry, backup externo | `STATUS_FINAL.md` §3, itens 8 a 12 | App não loga, não emite nota, não cobra Pix |
| F6 | Verificações físicas: ler boleto e DANFE num leitor real; revisão jurídica do contrato de comodato | `STATUS_FINAL.md` itens 5 a 7 | Risco de boleto ilegível |
| F7 | Decisão sobre saldos de contas herdados do legado (saldo não bate com a soma de movimentos na origem) | `STATUS_FINAL.md` item 4; `docs/gauntlet/T5.1_ACHADOS.md` §4 | Financeiro com número errado |
| F8 | Domínios do código (gasemcasa.com.br e subdomínios) fora da conta Hostinger | contexto; seção 2 | Apps apontando para hostnames inexistentes |
| F9 | CI só para o `erp-novo`; o piloto criou `apps-moveis.yml` em commit local (db8f24e8) sem push | contexto | PR sem teste nos apps |
| F10 | Backup no mesmo host que protege | `STATUS_FINAL.md` item 12 | Perda total em falha da VPS |
| F13 | 331 arquivos .md, com histórico e protocolos misturados; um arquivo de prompt de outro projeto na pasta vigente | `docs/01-vigente/PROMPT_PARA_IA_M2CENTERAUTO.md` | Agentes leem contexto errado |
| F14 | Produto SaaS sem segundo cliente; F10 do plano SaaS parado | `ESTADO_ATUAL.md` | Não há prova de que outra revenda consegue entrar |
| F15 | Sem landing comercial para revendas nem página de planos públicos | `deploy/landing/index.html` existe só como landing do Gás em Casa (inferido pelo nome) | Não há como vender o SaaS |
| F16 | Pasta `__pycache__` versionada na raiz | listagem da raiz | Sujeira |

## 5. Pesquisa de mercado

### 5.1 Público e problema

- **Tamanho do parque:** 59.132 revendas de GLP autorizadas em 16/12/2025 (58.547 em 2024) e 19 distribuidoras (Sindigás, "GLP em Movimento", dez/2025). São cerca de 33 milhões de botijões de 13 kg vendidos por mês, 131,4 milhões de botijões em circulação, 91% dos lares e 100% dos municípios atendidos (mesma fonte).
- **Dinheiro:** o setor movimenta cerca de R$ 44 bilhões por ano e cerca de 400 milhões de recargas de 13 kg por ano (Neofeed, 27/10/2025).
- **Problema da revenda:** pedido chega por telefone e WhatsApp, entregador sai sem rota, vasilhame e fiado ficam em caderno, nota fiscal em outro sistema, e agora o Gás do Povo exige maquininha específica e conciliação com a CAIXA (seção 5.3).

### 5.2 Concorrentes

| Nome | País | O que faz | Preço público (visto em 13/12/2026) | Ponto forte | Ponto fraco | Fonte |
|---|---|---|---|---|---|---|
| Nacional Gás "Minha Revenda" | Brasil | App da distribuidora para a revenda gerir estoque de botijões, pagamentos, histórico e agendar entregas e trocas | Não informado (ferramenta da distribuidora) | Mais de 6.000 revendas da marca; 71,6% de adesão no piloto | Serve à relação revenda-distribuidora, não ao consumidor final nem ao fiscal da revenda | neofeed.com.br (27/10/2025) |
| Apps das distribuidoras (Ultragaz, Supergasbras "Pedir Gás") | Brasil | App do consumidor para pedir botijão | Grátis para o consumidor | Marca nacional | A revenda não controla o cliente; só uma bandeira | apps.apple.com (Ultragaz id1492200817, Supergasbras id1185452674) |
| Chama | Brasil | Marketplace de gás e água | Não achei preço atual | Chegou a 1.000 revendedores em 2017 | Informação antiga | mobiletime.com.br (16/10/2017) |
| Appgas, Upgas, Gás Urgente | Brasil | Apps de pedido de gás com app do entregador | Não achei preço público | Foco no pedido | Não são ERP | apps.apple.com (ids 1491812654, 1364093652, 6467675700) |
| Actana (sistema para distribuidoras de gás) | Brasil | Estoque de botijões, vendas, clientes, relatórios | R$ 49,90/mês em oferta (preço cheio R$ 89,90), teste de 10 dias | Barato | Sem fiscal, app ou logística na descrição | actana.com.br/sistema-para-distribuidoras-de-gas |
| Gestor Disk Entrega | Brasil | Vendas, entregas, estoque e financeiro para disk gás e bebidas | R$ 190 por ano | Muito barato | Sem avaliações; escopo pequeno | b2bstack.com.br |
| ERPs genéricos (Bling) | Brasil | ERP com NF-e e estoque | R$ 100/mês | Fiscal completo | Nada específico de GLP (vasilhame, comodato, Gás do Povo) | b2bstack.com.br |

### 5.3 Tamanho e tendências

- **Gás do Povo:** atende cerca de 15 milhões de famílias, com orçamento de R$ 4,72 bilhões previsto para 2026; a revenda credenciada recebe da CAIXA o preço de referência regional e não pode cobrar pela recarga, só vasilhame, instalação e entrega; o número de revendas credenciadas quadruplicou entre nov/2025 e mar/2026; a troca é feita só pela maquininha ou app Azulzinha da CAIXA (FAQ do governo, 23/03/2026). Pode acrescentar cerca de 30 milhões de recargas por ano, perto de 7% da demanda (Neofeed, 27/10/2025).
- **Distribuidoras digitalizando a revenda:** a Nacional Gás investe cerca de R$ 150 milhões por ano em tecnologia (Neofeed, 27/10/2025).
- **Concentração das distribuidoras (ANP 2025):** Nacional Gás 25,06%, Copa Energia 25,05%, Supergasbras 20,8%, Ultragaz 11,8% (Neofeed, 27/10/2025).

### 5.4 O que faz o cliente pagar e o que reclama dos concorrentes

- **Paga** por: não perder ligação (bina), entregar mais rápido, saber onde está cada vasilhame e comodato, emitir nota sem digitar duas vezes, cobrar fiado com boleto e Pix, e operar o Gás do Povo sem erro (venda travada no modo do programa já existe).
- **Reclama** (inferido a partir das ofertas da tabela): sistemas baratos não fazem fiscal nem app; ERPs completos não entendem vasilhame e comodato; apps de distribuidora prendem a revenda a uma marca e ficam com o cliente. Não achei reclamações públicas específicas.
- **Barreira de entrada (inferida):** revenda pequena tem pouca margem e resistência a mensalidade alta; precisa de implantação assistida e migração de dados.

### 5.5 Diferencial possível

1. Único da lista que junta ERP com fiscal, app do consumidor, app do entregador e bina.
2. Entende o negócio de GLP: vasilhame, comodato, vale-gás, convênios, Gás do Povo.
3. Marketplace "Gás em Casa" onde o cliente é da revenda, não da distribuidora.
4. Migração de dados de outro sistema já provada em escala (ETL com invariantes).
5. Segurança acima do padrão do segmento (RLS, 2FA, auditoria).

## 6. Proposta de produto

**Posicionamento.** "GLP Gestor: o sistema completo da revenda de gás, do telefone à nota fiscal, com app para o seu cliente e para o seu entregador."

**Cliente ideal.** Revenda de GLP (e água) com 2 a 20 entregadores, com ou sem filiais, que emite nota e atende Gás do Povo. Depois, distribuidoras regionais com rede de revendas (inferido).

**Proposta de valor.** Mais pedidos atendidos, entrega mais rápida, vasilhame e fiado sob controle, fiscal e Gás do Povo sem dor de cabeça.

**Planos e preços sugeridos (inferido, a validar com 5 revendas; licença por limite já existe em `LicencaService.php`).**

| Plano | Mensal | Inclui | Lógica |
|---|---|---|---|
| Essencial | R$ 199 | 1 empresa, até 3 entregadores, pedidos, central, estoque e vasilhames, caixa, app do entregador, Gás do Povo | Acima dos sistemas de R$ 49,90 a R$ 190/ano, com app e logística |
| Profissional | R$ 449 | Até 10 entregadores, fiscal (NF-e, DANFE, SPED), boleto e Pix, comodato, vale-gás, convênios, roteirização, app do consumidor no Gás em Casa | Fiscal e cobrança justificam o salto |
| Rede | a partir de R$ 990 | Filiais, satélites, bina com PABX, rastreamento e cercas, relatórios consolidados | Para distribuidora regional |
| Implantação e migração | a partir de R$ 1.500 (única) | Migração de dados de outro sistema e treinamento | O ETL é um ativo |
| Marketplace Gás em Casa | R$ 0 de entrada; taxa por pedido pago no app a definir | Revenda aparece no app do consumidor da sua cidade | Receita variável e efeito de rede |

**Canais.** Indicação da Dubena como caso; associações e sindicatos de revendedores; parceria com distribuidoras regionais; Instagram e YouTube com conteúdo sobre Gás do Povo para revendas (procura alta pelo programa); demonstração ao vivo.

**Funil.** Página com planos e calculadora de tempo economizado, demonstração agendada, piloto de 30 dias com migração de cadastro de clientes, e o "pronto para vender?" (`ProntoParaVenderService.php`) guiando a ativação.

## 7. Inventário completo de melhorias

Frente A é a Dubena (cliente atual); frente B é o SaaS e o marketplace.

| ID | Área | Melhoria | Por que importa | Prio | Esforço | Critério de pronto |
|---|---|---|---|---|---|---|
| GC-01 a GC-07 | segurança e LGPD | Fechar os itens de segurança e privacidade da auditoria FUSE | F1 | P0 | M | Lista fechada em particular com o Charles |
| GC-08 | infraestrutura | Ensaiar o cutover com cronômetro e preencher a coluna "tempo medido" (A) | F3 | P0 | M | Ensaio registrado com tempos por passo |
| GC-09 | infraestrutura | Ensaiar rollback níveis 1 e 2 em homologação (A) | F3 | P0 | M | Rollback executado e cronometrado |
| GC-10 | infraestrutura | Comparar `nginx -T` da VPS com o repositório antes da virada (A) | T6.3 passo 1 | P0 | P | Diferenças documentadas e resolvidas |
| GC-11 | produto | Smoke test humano dos 7 itens com o legado ao lado (A) | F4 | P0 | P | Checklist assinado |
| GC-12 | produto | Decidir e aplicar a correção dos saldos herdados (A) | F7 | P0 | P | 2 a 3 contas conferidas com extrato; decisão aplicada |
| GC-13 | infraestrutura | Alinhar domínios: hostnames por variável de ambiente e DNS existente (A, B) | F8 | P0 | M | Nenhum hostname fixo no código; apps e ERP no domínio real |
| GC-14 | infraestrutura | Backup externo (A, B) | F10 | P0 | M | Cópia diária fora da VPS restaurada uma vez |
| GC-15 | infraestrutura | Sentry ou equivalente com alerta (A, B) | F5 | P1 | P | Erro de produção gera alerta |
| GC-16 | qualidade | CI com testes PHP e JS em todo PR, incluindo os apps (A, B) | F9 | P1 | P | PR roda PHP, SPA e apps; o push do piloto incluído |
| GC-18 | produto | Firebase de produção para o login do app (A) | F5 | P0 | P | Login real no app em produção |
| GC-19 | produto | Certificado A1 por empresa e primeira NF-e em produção (A) | F5 | P0 | M | NF-e autorizada pela SEFAZ |
| GC-20 | produto | Pix com PSP contratado e webhooks com HMAC (A, B) | F5 | P0 | M | Pix pago confirma pedido sozinho |
| GC-21 | qualidade | Ler boleto e DANFE em leitor físico (A) | F6 | P1 | P | Foto ou vídeo do teste anexado ao runbook |
| GC-22 | LGPD | Revisão jurídica das cláusulas do comodato (A, B) | F6 | P1 | P | Texto revisado em `ComodatoPdfService::clausulas()` |
| GC-23 | qualidade | Organizar docs: índice de produto, mover histórico, tirar arquivo de outro projeto (B) | F13 | P1 | M | `docs/README.md` com 1 página por módulo; `PROMPT_PARA_IA_M2CENTERAUTO.md` fora da pasta vigente |
| GC-24 | vendas/cobrança | Cobrança da assinatura das revendas (Pix, boleto, cartão) com suspensão por atraso (B) | Receita SaaS | P1 | M | Revenda nova assina e paga; webhook idempotente |
| GC-25 | onboarding | Assistente de revenda nova no super admin com catálogo inicial e "pronto para vender?" de ponta a ponta (B) | F14 | P1 | M | Revenda fictícia criada do zero e vendendo em homologação em menos de 1 hora |
| GC-26 | onboarding | Importação de clientes e produtos por planilha (B) | Revenda vinda de outro sistema | P1 | M | Importa CSV com validação e prévia |
| GC-27 | onboarding | Kit de implantação: vídeos curtos por módulo e roteiro de treinamento (B) | Revenda leiga | P2 | M | 10 vídeos e PDF |
| GC-28 | marketing/SEO | Landing comercial do GLP Gestor com planos e formulário de demonstração (B) | F15 | P1 | M | Página publicada; lead chega ao comercial |
| GC-29 | marketing/SEO | Conteúdo "Gás do Povo para revendas" (guia de credenciamento, regras de cobrança) (B) | Demanda alta | P1 | P | Página com fonte oficial e CTA |
| GC-30 | marketing/SEO | Caso Dubena com números autorizados pelo cliente (B) | Prova social | P2 | P | Página com autorização registrada |
| GC-31 | produto | Relatório de conciliação do Gás do Povo (vendas do programa por período e valor de referência) (A, B) | Conferência com a CAIXA | P1 | M | Relatório por período batendo com as vendas do modo programa |
| GC-32 | produto | Tabela de preço de referência regional do Gás do Povo editável com histórico (A, B) | Preço muda por UF e período | P1 | P | Preço com vigência e auditoria |
| GC-33 | produto | Pedido por WhatsApp integrado à central (robô simples ou link com pedido pré-preenchido) (B) | Canal principal das revendas | P1 | M | Pedido do WhatsApp entra na central com cliente identificado |
| GC-34 | produto | Lembrete de recompra ("seu gás deve estar acabando") por consumo médio (B) | Recorrência | P2 | M | Push ou WhatsApp no dia previsto; opt-in |
| GC-35 | produto | Agendamento de entrega no app do consumidor (B) | Conveniência | P2 | P | Cliente escolhe janela |
| GC-36 | produto | Água mineral (galão 20 L) como categoria com vasilhame próprio (B) | Revendas vendem gás e água | P1 | M | Produto água com vasilhame e comodato |
| GC-37 | produto | Marketplace Gás em Casa: página da revenda, avaliação e cobertura por bairro (B) | Diferencial | P2 | M | Cliente avalia; revenda vê nota |
| GC-38 | vendas/cobrança | Taxa por pedido pago no marketplace (B) | Receita variável | P3 | M | Fatura mensal da revenda com a taxa |
| GC-39 | produto | Painel do dono no celular (vendas do dia, entregadores na rua, caixa) (B) | Dono vive na rua | P2 | M | Tela responsiva em 360 px com 6 indicadores |
| GC-40 | produto | Integração com a distribuidora para pedido de reposição de botijões (B) | Estoque | P3 | G | Pedido de compra gerado pelo estoque mínimo |
| GC-41 | UX | Simplificação do menu por perfil (atendente, caixa, gerente) (B) | 27 features assustam a revenda pequena | P1 | M | Menu mostra só o que o papel usa; teste com 3 usuários |
| GC-42 | UX | Modo "revenda pequena" que esconde módulos avançados (frota, RH, SPED) até ativar (B) | Onboarding | P2 | P | Módulos ocultos por plano e por escolha |
| GC-43 | qualidade | Validação Zod ou equivalente na SPA nos formulários de dinheiro (B) | Sinal zod=0 | P2 | M | Formulários de pedido e caixa validados no cliente |
| GC-44 | segurança | Cabeçalhos de segurança no nginx (CSP, HSTS) (A, B) | Sinal helmet=0 | P1 | P | Cabeçalhos presentes |
| GC-45 | infraestrutura | Ambiente de homologação permanente para revendas piloto (B) | Venda e testes | P2 | M | Ambiente com dados fictícios |
| GC-46 | infraestrutura | Monitorar custo de CPU por revenda (já há plano de otimização) (B) | Margem do SaaS | P2 | M | Painel de uso por tenant |
| GC-47 | suporte | Abertura de chamado dentro do ERP com contexto da tela (B) | Suporte escalável | P2 | M | Chamado chega com usuário, tela e horário |
| GC-48 | suporte | Base de conhecimento por módulo (B) | Reduz suporte | P2 | M | 30 artigos publicados |
| GC-49 | produto | App do entregador com prova de entrega (foto ou assinatura) e baixa de vasilhame (B) | Disputa com cliente | P2 | M | Foto anexada ao pedido |
| GC-50 | produto | Aposentadoria do `ctrl-web` 30 dias após a virada (A) | T6.8 | P1 | P | Legado desligado e arquivado com backup |
| GC-51 | qualidade | Separar o repositório: `ctrl-web` e `legado-*` em repositório próprio arquivado (B) | Clareza e tamanho | P2 | M | Monorepo só com o produto vivo |
| GC-52 | vendas/cobrança | Contrato SaaS padrão (SLA, LGPD, operador de dados) (B) | Venda B2B | P1 | P | Modelo revisado por advogado |
| GC-53 | LGPD | Registro de operações de tratamento e DPA para as revendas (B) | A revenda é controladora | P1 | P | Documento publicado |

## 8. Roteiro em fases

**Fase 0, arrumar a casa (1 a 2 semanas).** Itens: GC-01 a GC-07, GC-13, GC-14, GC-16, GC-44. Saída: itens de segurança fechados, backup externo e CI em PR.

**Fase 1, virada da Dubena (2 a 4 semanas).** Itens: GC-08 a GC-12, GC-15, GC-18 a GC-22, GC-31, GC-32, GC-50. Saída: ERP novo em produção na Dubena, legado congelado e plano de aposentadoria com data.

**Fase 2, SaaS vendável (4 a 6 semanas).** Itens: GC-23 a GC-26, GC-28, GC-29, GC-33, GC-36, GC-41, GC-52, GC-53. Saída: uma segunda revenda piloto operando em produção (fecha a F10 do plano SaaS).

**Fase 3, crescimento.** Itens: GC-27, GC-30, GC-34, GC-35, GC-37 a GC-40, GC-42, GC-43, GC-45 a GC-49, GC-51. Saída: 10 revendas pagantes e marketplace com pedidos em 3 cidades.

## 9. Plano de execução para o Claude Code

Regras do repositório que valem para todas as tarefas (`AGENTS.md`, `CLAUDE.md`, `erp-novo` e apps):
- Nunca alterar `ctrl-web/`.
- O plano vigente é `docs/01-vigente/PLANO_TRANSFORMACAO_SAAS.md`; retomar por `docs/01-vigente/implementacao-saas/ESTADO_ATUAL.md`; trabalhar em microlotes de uma a três tarefas, validando antes do próximo.
- Rota nova exige `php artisan api:manifest` (senão o `ApiContratoDriftTest` quebra).
- A aplicação deve conectar como `erp_app` (sem bypass de RLS); testes de RLS em `composer test:pgsql-rls`.
- Push na `main` faz deploy em produção; durante a janela do cutover a branch fica congelada. Trabalhe em branch e PR.
- Não copie senhas, chaves ou dados de clientes para código, testes ou documentos.

### Tarefas 1 e 2: itens de segurança
Tratados em particular, fora deste documento.

### Tarefa 3: CI em todo PR
- **Fecha:** GC-16. **Arquivos:** `.github/workflows/`. O piloto tem o commit local db8f24e8 (`apps-moveis.yml`); se for enviado, esta tarefa adiciona só o PHP e a SPA.
- **Aceite:** PR roda suíte PHP (sqlite), `tsc` e vitest da SPA, e os testes dos apps; deploy continua só na `main`.

```text
Prompt para o Claude Code:
Crie .github/workflows/pr.yml que roda em pull_request: no erp-novo,
composer install e php artisan test (sqlite), e na SPA npx tsc --noEmit e
vitest; nos apps Expo, npm ci --legacy-peer-deps --ignore-scripts, vitest e
tsc. Use as mesmas versões de ações fixadas por SHA que o erp-novo.yml já
usa. Não dispare deploy. Se houver tempo, adicione um job opcional
composer test:pgsql-rls com Postgres de serviço. Abra PR.
```

### Tarefa 4: ensaio cronometrado do cutover
- **Fecha:** GC-08, GC-09, GC-10 (apoio). **Arquivos:** `deploy/CUTOVER_RUNBOOK.md`, novo comando `erp-novo/app/Console/Commands/CutoverEnsaio.php` ou script em `deploy/`.
- **Passos:** ferramenta que executa os passos automáveis do runbook em homologação, registra início, fim e resultado de cada passo num arquivo de ensaio e preenche a coluna "tempo medido"; inclui `nginx -T` comparado com o repositório.
- **Aceite:** um ensaio gera relatório com tempos; nada roda contra produção (trava por variável de ambiente e por hostname).

```text
Prompt para o Claude Code:
Leia deploy/CUTOVER_RUNBOOK.md e docs/gauntlet/STATUS_FINAL.md §2. Crie uma
ferramenta de ensaio (script em deploy/ensaio-cutover.sh e, se fizer
sentido, comando artisan) que executa em HOMOLOGAÇÃO os passos automáveis
(banco:producao-check, etl:run --check, cutover:check, golive:check
--strict, virar.sh em modo teste), mede o tempo de cada um e grava um
relatório em deploy/ensaios/AAAA-MM-DD.md, além de um diff entre nginx -T
e os vhosts do repositório. Recuse rodar se APP_ENV=production ou se o
hostname for o de produção. Não altere ctrl-web/. Abra PR.
```

### Tarefa 5: hostnames por variável de ambiente
- **Fecha:** GC-13. **Arquivos:** `erp-novo/config/`, apps (`app.config.ts`), `deploy/nginx`.
- **Aceite:** busca por `gasemcasa.com.br` no código sem resultados fora de exemplos; domínios lidos de variáveis documentadas.

```text
Prompt para o Claude Code:
Procure todos os hostnames fixos (gasemcasa.com, gasemcasa.com.br e
subdomínios) no erp-novo, nos dois apps, no mobile-shared e em deploy/.
Troque por configuração: variáveis de ambiente no Laravel (config/app.php
ou config própria), extra do app.config.ts nos apps e templates nos vhosts.
Documente no README de deploy as variáveis e o valor esperado, sem
decidir qual domínio vale (isso é do Charles). Não altere ctrl-web/. Testes
existentes verdes. Abra PR.
```

### Tarefa 6: conciliação e preço do Gás do Povo
- **Fecha:** GC-31, GC-32. **Arquivos:** `erp-novo/app/Domain/Pagamento/GasDoPovoService.php`, `app/Domain/Relatorio/`, `frontend/src/features/relatorios`.
- **Aceite:** preço de referência com vigência e auditoria; relatório por período com quantidade, valor de referência e diferença; exportação CSV.

```text
Prompt para o Claude Code:
Leia app/Domain/Pagamento/GasDoPovoService.php e
docs/02-auditoria-legado/GAS_DO_POVO_NO_LEGADO.md. Acrescente vigência ao
preço de referência do programa (por UF e período, com auditoria de quem
mudou) sem mudar a regra de venda travada. Crie um relatório de conciliação
por período: pedidos do modo programa, quantidade, valor de referência,
valor recebido e diferença, com CSV. Migração aditiva sob RLS, testes de
feature e de RLS, api:manifest. Abra PR.
```

### Tarefa 7: assistente de revenda nova
- **Fecha:** GC-25. **Arquivos:** `frontend/src/features/superadmin/` (`NovaRevendaDialog`), `app/Domain/Saas/TenantProvisioningService.php`, `CatalogoInicialRevenda.php`, `ProntoParaVenderService.php`.
- **Aceite:** em homologação, uma revenda fictícia é criada, recebe catálogo inicial, conclui o "pronto para vender?" e registra o primeiro pedido em menos de uma hora; teste e2e cobre o caminho.

```text
Prompt para o Claude Code:
Leia app/Domain/Saas/* e frontend/src/features/superadmin/*. Transforme a
criação de revenda num assistente em etapas: dados da empresa, plano e
limites, usuário dono, catálogo inicial (CatalogoInicialRevenda), condição
de pagamento padrão, estoque inicial, convite do entregador. No fim, abra o
"pronto para vender?" da revenda. Crie um teste e2e Playwright em
homologação local que cria a revenda e registra o primeiro pedido. Respeite
RLS e o fluxo de provisionamento existente. api:manifest. Abra PR.
```

### Tarefa 8: cobrança da assinatura SaaS
- **Fecha:** GC-24. **Arquivos:** `app/Domain/Saas/LicencaService.php`, `app/Domain/Cobranca/` (drivers), super admin `SaPlanosPage.tsx`.
- **Aceite:** revenda tem assinatura com status; webhook idempotente; atraso além da tolerância bloqueia novas vendas, não os dados; driver fake em dev.

```text
Prompt para o Claude Code:
Implemente a cobrança da assinatura da revenda usando o padrão de drivers
com gate do projeto (fake em dev e CI, real em produção, que falha fechado
sem credencial). Assinatura por plano de LicencaService, faturas, webhook
idempotente, tolerância configurável e bloqueio de novas vendas (não de
leitura) quando vencido. Tela no super admin. Credenciais em três camadas
como em docs/01-vigente/INTEGRACOES_MULTITENANT.md, nunca no código. Testes
e api:manifest. Abra PR.
```

### Tarefa 9: menu por perfil e modo revenda pequena
- **Fecha:** GC-41, GC-42. **Arquivos:** `frontend/src/features/*`, layout da SPA, `docs/01-vigente/MAPA_NAVEGACAO_ALVO.md`.

```text
Prompt para o Claude Code:
Leia docs/01-vigente/MAPA_NAVEGACAO_ALVO.md. Faça o menu da SPA mostrar
só o que o papel do usuário usa (atendente, caixa, gerente, dono) e
esconder módulos avançados (frota, RH, SPED, satélites) quando o plano não
os inclui ou quando a revenda não os ativou em Configurações. A permissão
continua na API; o menu só reflete. Testes vitest do filtro de menu. Abra PR.
```

### Tarefa 10: água mineral como categoria com vasilhame
- **Fecha:** GC-36. **Arquivos:** `app/Domain/Produto`, `app/Domain/Satelite/VinculoVasilhame.php`, catálogo inicial.

```text
Prompt para o Claude Code:
Verifique se o modelo de vasilhame e comodato já suporta galão de água de
20 L. Se não, generalize o tipo de vasilhame (GLP P13, P45, galão 20 L) sem
quebrar dados existentes (migração expand/convert conforme o plano SaaS).
Acrescente "Água mineral 20 L" como opção no catálogo inicial da revenda.
Testes de estoque e custódia. api:manifest. Abra PR.
```

### Tarefa 11: landing comercial do ERP
- **Fecha:** GC-28, GC-29. **Arquivos:** novo diretório `deploy/landing-saas/` (estático).
- **Aceite:** página com o nome escolhido pelo Charles (placeholder até a decisão), módulos, planos, guia do Gás do Povo com link para a FAQ oficial e formulário de demonstração.

```text
Prompt para o Claude Code:
Crie uma landing estática em deploy/landing-saas/ para o ERP de revendas
(use o nome em uma variável no topo do HTML, padrão "GLP Gestor"): o que
faz por módulo, para quem, planos em tabela editável, seção "Gás do Povo
para revendas" com resumo das regras e link para a FAQ oficial do governo,
e formulário de demonstração que envia para um endpoint configurável. Não
cite o cliente Dubena nem números reais. Leve, acessível, sem framework.
Abra PR.
```

### Tarefa 12: organização da documentação
- **Fecha:** GC-23. **Arquivos:** `docs/README.md`, `docs/00-ARQUIVO-HISTORICO/`.

```text
Prompt para o Claude Code:
Reorganize a documentação sem apagar conteúdo: docs/README.md com um
índice curto (produto, módulos, operação, auditoria, histórico), mover para
docs/00-ARQUIVO-HISTORICO/ o que o próprio índice já marca como superado,
e mover docs/01-vigente/PROMPT_PARA_IA_M2CENTERAUTO.md para fora da pasta
vigente (é de outro projeto). Crie docs/produto/ com um README que aponte
para o plano de produto. Atualize links quebrados. Abra PR.
```

## 10. Métricas de sucesso

- Frente A: virada concluída dentro da janela medida no ensaio; zero divergência nos invariantes do `cutover:check` depois da virada; NF-e e Pix em produção na primeira semana.
- Frente B: revendas pagantes e MRR; tempo de ativação da revenda nova (meta abaixo de 1 dia útil); pedidos por mês por revenda; revendas com Gás do Povo operando no sistema.
- Marketplace: pedidos pelo app Gás em Casa por cidade; recompra em 30 dias.
- Saúde: churn mensal de revendas abaixo de 3%; chamados de suporte por revenda por mês.

## 11. Riscos, dependências e decisões do Charles

**Só o Charles pode:**
1. Fechar em particular os itens de segurança e privacidade da auditoria FUSE.
2. Trocar credenciais conforme o item F0-03 do plano SaaS.
3. Confirmar quem é dono de gasemcasa.com.br e qual domínio vale.
4. Obter com o cliente: JSON do Firebase, certificado A1 de cada empresa, credenciais do PSP do Pix, destino do backup externo e DSN do Sentry.
5. Nomear o decisor GO/NO-GO e a hora-limite do cutover; marcar o ensaio.
6. Responder as decisões do negócio: malote físico, bina, saldos das contas (`STATUS_FINAL.md` §3).
7. Combinar com a Dubena a propriedade intelectual do código (o cliente pagou o desenvolvimento) e se o produto pode ser vendido a outras revendas; definir nome e preço do SaaS.
8. Revisão jurídica do comodato e do contrato SaaS.

**Riscos.**
- Propriedade do software: sem acordo com a Dubena, a frente B não pode começar (inferido).
- Distribuidoras oferecendo apps grátis às revendas da sua bandeira (seção 5.2).
- Complexidade: 26 domínios assustam a revenda pequena; precisa do modo simples (GC-41, GC-42).
- Dependência de chaves externas que o cliente demora a entregar.

## 12. Fontes

Consultadas em 13/12/2026, salvo indicação.
- https://www.sindigas.org.br/Download/PANORAMAS/NOVO%20GLP%20EM%20MOVIMENTO_DEZ_2025.pdf (revendas autorizadas e volumes, dez/2025)
- https://neofeed.com.br/negocios/nacional-gas-cria-o-ifood-do-botijao-a-espera-do-boom-de-consumo-do-gas-de-cozinha/ (Minha Revenda, R$ 44 bi, 400 milhões de recargas, participação das distribuidoras, 27/10/2025)
- https://www.gov.br/secom/pt-br/arquivos/faq-consolidado-programa-gas-do-povo (regras do Gás do Povo, 23/03/2026)
- https://actana.com.br/sistema-para-distribuidoras-de-gas (preço do Actana)
- https://www.b2bstack.com.br/compare/gestor-disk-entrega-vs-marketup (Gestor Disk Entrega)
- https://www.b2bstack.com.br/compare/gestor-material-de-construcao-vs-bling-erp (preço do Bling)
- https://www.mobiletime.com.br/rss-site-antigo/16/10/2017/comercio-movel-chama-salta-de-400-para-1-mil-revendedores-em-seu-app-em-cinco-meses/ (Chama, 2017)
- https://apps.apple.com/BR/app/id1492200817 (Ultragaz), https://apps.apple.com/br/app/pedir-g%C3%A1s-supergasbras/id1185452674 (Supergasbras), https://apps.apple.com/us/app/id1491812654 (Appgas), https://apps.apple.com/app/id1364093652 (Upgas), https://apps.apple.com/br/app/id6467675700 (Gás Urgente): existência dos apps, sem preço
- Conferência de domínios: Hostinger `domains_availability_check`, 13/12/2026.
- Documentos do repositório: `README.md`, `AGENTS.md`, `CLAUDE.md`, `docs/gauntlet/STATUS_FINAL.md`, `docs/01-vigente/PLANO_TRANSFORMACAO_SAAS.md`, `docs/01-vigente/implementacao-saas/ESTADO_ATUAL.md`, `docs/pie/rodada3/CONSOLIDADO_RODADA3.md`.
