<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Agendamentos (N12) — recriados do legado. Em produção, o cron chama
| `php artisan schedule:run` a cada minuto.
*/

// Ciclo de vida da assinatura (PIE P2-A-05) — 00:10. Logo depois da virada do
// dia: o trial que venceu ontem não pode passar a manhã contado como cliente
// ativo, e a carência que acabou ontem suspende antes do expediente.
Schedule::command('saas:assinatura:ciclo')->dailyAt('00:10')->withoutOverlapping(60);

// Fatura da plataforma (PIE P2-A-05, parte 3) — dia 1, 01:00, depois do ciclo.
// Idempotente por (assinatura, competência): reexecutar à mão depois de uma
// falha do PSP só emite o que faltou.
Schedule::command('saas:fatura:emitir')->monthlyOn(1, '01:00')->withoutOverlapping(60);

// Alertas diários (estoque baixo) — 07:00.
Schedule::command('notify:alertas')->dailyAt('07:00')->withoutOverlapping();

// Sync de posições GPS (Traccar) — a cada 30s. O mapa ao vivo é a tela que o
// dono deixa aberta durante a operação; um minuto de atraso já faz o caminhão
// aparecer numa esquina que ele passou faz tempo. `withoutOverlapping` impede
// que uma consulta lenta ao provedor acumule execuções.
// O TTL de 5 min no lock nao e detalhe: `withoutOverlapping()` sem argumento
// usa 24 HORAS. Se o processo morre sem soltar o lock — OOM, container
// recriado, deploy no meio do ciclo — a sincronizacao fica travada o dia
// inteiro e o mapa congela, sem erro em lugar nenhum. Cinco minutos e folgado
// para um ciclo que deve durar segundos, e curto o bastante para se recuperar
// sozinho.
Schedule::command('monitora:sync-positions')->everyThirtySeconds()->withoutOverlapping(5);

// Expira cobranças PIX vencidas — a cada minuto (espelha pix:expired do legado). C9.
Schedule::command('pix:expirar')->everyMinute()->withoutOverlapping();

// Apura parcelas a receber vencidas (lembrete de cobrança) — 07:30. C9.
Schedule::command('financeiro:notificar-vencidos')->dailyAt('07:30')->withoutOverlapping();

// Venda diária por empresa — 07:15 (base do e-mail; envio é gate SMTP). C9.
Schedule::command('vendas:diaria')->dailyAt('07:15')->withoutOverlapping();

// Certificado A1 vencendo/vencido por empresa — 06:45 (F5-06).
//
// Cedo de proposito: se o certificado venceu, a emissao ja esta parada, e a
// revenda precisa saber ANTES de carregar o caminhao — nao depois da primeira
// nota recusada com o cliente esperando.
Schedule::command('fiscal:certificado-vigilancia')->dailyAt('06:45')->withoutOverlapping();

// Inconsistências de saldo (estoque/caixa) — segunda 03:00. C9.
Schedule::command('notify:inconsistencias')->weeklyOn(1, '03:00')->withoutOverlapping();

// Atualização da tabela IBPT (Lei 12.741) — dia 1 de cada mês 05:00 (gate: só roda
// efetivamente se IBPT_CSV_URL estiver configurada). Espelha o ibpt:update do legado. F09.
Schedule::command('ibpt:atualizar')->monthlyOn(1, '05:00')->withoutOverlapping();

// Missões de campo (L7) — a cada 10 min atribui missões aos entregadores ociosos
// (em jornada, sem entregas há mais de `ociosidade_min` da config da empresa).
Schedule::command('logistica:gerar-missoes')->everyTenMinutes()->withoutOverlapping();

// Expurgo do historico de rastreamento — diario 03:30.
//
// A tabela e append-only e ate aqui nunca teve limpeza: so cresce. Roda antes
// da vigilancia do comodato (04:00) e depois do backup (03:15 no cron do host),
// para que o dia apagado ja tenha sido salvo pelo menos uma vez.
Schedule::command('monitora:expurgar-posicoes')->dailyAt('03:30')->withoutOverlapping(60);

// LGPD (P2-B-05): fim da guarda fiscal de quem excluiu a conta pelo app — 03:45.
Schedule::command('lgpd:expirar-retencao-fiscal')->dailyAt('03:45')->withoutOverlapping(30);

// Vigilância do comodato — segunda 04:00. Semanal e não diária de propósito: o
// giro se mede em janela de 180 dias, e a variação de um dia para o outro é
// ruído. Rodar de madrugada porque varre o histórico de pedidos de cada cliente
// com comodato.
Schedule::command('comodato:vigiar --aplicar')->weeklyOn(1, '04:00')->withoutOverlapping();
