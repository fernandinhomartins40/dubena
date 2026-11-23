# Jornadas E2E por perfil

Prova em runtime do [protocolo de varredura](../../PROTOCOLO_VARREDURA_PONTA_A_PONTA.md) §5:
navegador real → SPA → API como `erp_app` → Postgres com RLS → releitura no banco.

## Subir o ambiente (Windows, sem Docker)

1. **Banco do agente**, clonado do banco-base (dados de demonstração, 2 empresas, 1 tenant,
   usuários por perfil, superadmin):
   ```bash
   psql -h 127.0.0.1 -p 55432 -U postgres -c "create database pie_r3_<x> template pie_r3_base"
   ```
   O `template` exige o `pie_r3_base` sem conexões abertas.
   Depois, aplique as migrations que o banco-base ainda não tem (como owner):
   `php artisan migrate --database=pgsql_owner --force`, com as variáveis do passo 2.
2. **API** (PowerShell), com o runtime `erp_app` e os enforcements como na homologação:
   ```powershell
   $env:Path = "$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe;$env:Path"
   $env:DB_CONNECTION='pgsql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='55432'; $env:DB_DATABASE='pie_r3_<x>'
   $env:DB_USERNAME='erp_app'; $env:DB_PASSWORD='runtime_test_password_2026'; $env:RLS_APP_DB_PASSWORD='runtime_test_password_2026'
   $env:DB_OWNER_USERNAME='postgres'; $env:DB_OWNER_PASSWORD='postgres'
   $env:CACHE_STORE='file'; $env:QUEUE_CONNECTION='sync'; $env:SESSION_DRIVER='array'
   $env:SAAS_ENFORCE_LICENCA='true'; $env:SAAS_ENFORCE_TENANT_ENVELOPE='true'
   cd erp-novo/public
   php -d zend_extension=opcache -d opcache.enable_cli=1 -S 127.0.0.1:<porta> `
     ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
   ```
   **Não use `php artisan serve` aqui.** No Windows ele sobe sem opcache (o `php.ini` do
   winget não carrega a extensão): cada requisição leva de 1 a 2,5 s, o login passa dos
   10 s do `expect` e a jornada falha por latência, não por defeito (A3, rodada 4). O
   comando acima usa o mesmo roteador do `artisan serve`, com opcache, como em produção.
   O servidor atende uma requisição por vez, por isso `workers: 1`.
3. **Aquecimento.** O primeiro login e o primeiro `/api/me` de um servidor recém-subido
   levam de 13 a 18 s (cache frio). Faça dois logins antes do Playwright, senão as
   primeiras jornadas reprovam por tempo:
   ```bash
   for i in 1 2; do curl -s -o /dev/null -w "%{http_code} %{time_total}s\n" -H 'Accept: application/json' \
     -H 'Content-Type: application/json' -d '{"email":"admin@pie.local","password":"Pie-R3-Admin!2026"}' \
     http://127.0.0.1:<porta-api>/api/login; done
   ```
   O segundo deve voltar `200` em menos de 1 s.
4. **SPA**: `cd erp-novo/frontend && npx vite --port <porta> --strictPort`.
5. **Jornadas** (projetos `desktop` e `celular`, este com `devices['Pixel 7']` no Chromium,
   sem emulador Android):
   ```bash
   cd erp-novo/e2e && npm install
   PIE_DB=pie_r3_<x> PIE_API_URL=http://127.0.0.1:<porta-api> PIE_SPA_URL=http://localhost:<porta-spa>/novo/app/ \
     PIE_CHROMIUM="$LOCALAPPDATA/ms-playwright/chromium-<versão>/chrome-win64/chrome.exe" \
     npx playwright test --project=desktop   # e depois --project=celular
   ```
   `PIE_CHROMIUM` só é preciso se a versão padrão do `playwright.config.ts` não estiver
   instalada (`ls $LOCALAPPDATA/ms-playwright`). Recrie o banco do passo 1 antes de cada
   execução completa: algumas jornadas consomem estado (o 2FA do `sa@`, a conta "Sem
   abertura").

## Contas (só no banco local de teste)

| Perfil | E-mail | Senha |
|---|---|---|
| Administrador | `admin@pie.local` | `Pie-R3-Admin!2026` |
| Gerente / Operador / Entregador | `gerente@` / `operador@` / `entregador@pie.local` | `Pie-R3-Perfil!2026` |
| Superadmin | `sa@pie.local` | `Pie-R3-Super!2026` |

## Regras para escrever uma jornada

- Uma pasta por perfil ou área (`atendimento/`, `caixa/`, `plataforma/`…).
- Use as fixtures de `support/fixtures.ts`: `entrar(perfil)`, `evidencia` (console e HTTP ≥ 400)
  e `acessibilidade(nome)`. Termine com `semErroGrave(evidencia)`.
- `acessibilidade(nome)` roda o axe (WCAG 2.0/2.1/2.2 AA) na tela como está, **no tema
  claro e no escuro** (troca por `prefers-color-scheme`, sem recarregar, então diálogo
  aberto continua aberto), anexa os dois resultados e **reprova** em violação `critical`
  ou `serious`. As `moderate`/`minor` só ficam no anexo.
- A varredura das telas principais do painel está em `acessibilidade/painel.spec.ts`.
  Tela nova de peso entra na lista dela.
- **Prova de persistência:** depois de salvar, `recarregar(page)` **e** `consultar(sql)` de
  `support/db.ts`. O toast de "salvo" não é prova.
- Todo caso negativo do protocolo §5.2 que se aplica à tela entra como `test` próprio.
- Seletores por papel ou rótulo (`getByRole`, `getByLabel`), como o usuário enxerga. Se a
  tela não tem rótulo acessível, isso **é** um achado.
