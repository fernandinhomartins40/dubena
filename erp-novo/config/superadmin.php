<?php

/*
| Regras de acesso do operador da PLATAFORMA (SuperAdmin). É a única identidade
| que cruza todas as revendas: uma senha vazada aqui vaza todas elas.
*/
return [
    // PIE P2-E-06 — 2FA obrigatório ANTES de emitir token de operação. Sem ele
    // configurado, o login devolve só um token de cadastro do 2FA (15 min), que
    // não abre nenhuma outra rota. Desligar só faz sentido em ambiente de teste
    // descartável; fail-closed por padrão.
    'dois_fatores_obrigatorio' => (bool) env('SUPERADMIN_2FA_OBRIGATORIO', true),

    // Lockout POR CONTA: o throttle da rota é por IP e não segura quem troca de
    // IP. Mesmos números do login de revenda (LoginSeguranca).
    'lockout_falhas' => 5,
    'lockout_janela_min' => 15,

    // Validade do token que só serve para cadastrar o 2FA.
    'token_cadastro_2fa_min' => 15,

    // PIE P2-A-01 — revenda criada pelo painel. São só os DEFAULTS do
    // formulário: o operador escolhe plano e trial a cada revenda. Ficam aqui, e
    // não no código, porque a oferta comercial muda sem deploy. Plano padrão que
    // não existe (ou está inativo) recusa a criação — nunca cai num plano
    // qualquer.
    'provisionamento' => [
        'plano_padrao' => env('SAAS_PROVISIONAMENTO_PLANO', 'essencial'),
        'trial_dias' => (int) env('SAAS_PROVISIONAMENTO_TRIAL_DIAS', 14),
    ],

    // PIE P2-A-05 — dias em que a assinatura EM ATRASO continua liberando tudo.
    // Passado o prazo, o job diário (`saas:assinatura:ciclo`) a suspende. É
    // decisão comercial, por isso fica em configuração e não no código: com 0,
    // o atraso suspende no dia seguinte.
    'assinatura' => [
        'carencia_dias' => (int) env('SAAS_ASSINATURA_CARENCIA_DIAS', 10),
    ],

    // PIE P2-A-05 (parte 3) — fatura mensal da plataforma à revenda, pelo
    // `PixDriver` do domínio Cobranca (o mesmo PIX_DRIVER das revendas: o
    // driver recebe a credencial por chamada, e aqui ela é a DA PLATAFORMA).
    // O valor vem do plano (`planos.preco_mensal`), nunca daqui.
    //
    // Fail-closed: com driver real, ou em produção com qualquer driver, sem
    // client_id + client_secret + chave da plataforma o job NÃO emite. Não há
    // fallback para a credencial de uma revenda nem para o PIX_* global.
    'faturamento' => [
        // Dias entre a emissão (dia 1 da competência) e o vencimento.
        'vencimento_dias' => (int) env('SAAS_FATURA_VENCIMENTO_DIAS', 10),
        'pix' => [
            'psp' => env('PLATAFORMA_PIX_PSP'),
            'client_id' => env('PLATAFORMA_PIX_CLIENT_ID'),
            'client_secret' => env('PLATAFORMA_PIX_CLIENT_SECRET'),
            'chave' => env('PLATAFORMA_PIX_CHAVE'),
            'ambiente' => env('PLATAFORMA_PIX_AMBIENTE', 'homologacao'),
            // Retorno (webhook) do PSP da plataforma. Sem nenhum dos dois, recusa.
            'webhook_secret' => env('PLATAFORMA_PIX_WEBHOOK_SECRET'),
            'webhook_hmac_secret' => env('PLATAFORMA_PIX_WEBHOOK_HMAC_SECRET'),
            'webhook_signature_header' => env('PLATAFORMA_PIX_WEBHOOK_SIGNATURE_HEADER', 'X-Webhook-Signature'),
        ],
    ],
];
