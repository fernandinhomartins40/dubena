<?php

/**
 * Termos do app do consumidor no modelo MARKETPLACE (decisão do dono, 21/11 —
 * PIE P2-B-07 e P2-A-09).
 *
 * Dois textos, aceitos em momentos diferentes:
 *  - o da PLATAFORMA, no primeiro acesso: quem opera o app é a plataforma;
 *  - o da REVENDA, na escolha ou troca de revenda: quem vende, entrega e emite a
 *    nota é ela. Cada revenda edita o seu no painel (Empresa → Termos do app).
 *
 * O texto padrão da revenda mora AQUI, e não no banco de uma revenda: revenda
 * que ainda não escreveu o seu recebe um texto neutro da plataforma com o nome
 * dela — nunca o texto de outra revenda (era o defeito: o app mostrava o termo
 * do controlador antigo, de outra empresa, num site externo).
 *
 * `versao` muda quando o texto muda. É o que fica gravado no aceite
 * (`termos_aceites`), então trocar o texto sem trocar a versão faria o aceite
 * antigo valer para um texto que a pessoa nunca leu.
 *
 * ⚠ O conteúdo abaixo é um rascunho operacional. Precisa da revisão jurídica
 * antes da publicação nas lojas (ver docs/pie/rodada4/C2_CONSUMIDOR_LGPD_TERMOS.md).
 */
return [
    'plataforma' => [
        'versao' => env('TERMOS_PLATAFORMA_VERSAO', '2026-11-21'),
        'titulo' => 'Termos de uso do aplicativo',
        'texto' => <<<'TXT'
Este aplicativo é operado pela plataforma que o publica nas lojas e conecta você às revendas de gás da sua região.

A plataforma não vende o gás: cada pedido é feito diretamente com a revenda que você escolher, que é responsável pelo preço, pela entrega, pelo pagamento e pela nota fiscal. Antes de comprar de uma revenda, você verá e aceitará os termos dela.

Para funcionar, o aplicativo usa o seu telefone (verificado por SMS), o seu nome, os endereços de entrega que você cadastrar e, se você permitir, a sua localização para encontrar revendas próximas e acompanhar a entrega. Dados que você informa no cadastro são compartilhados com a revenda escolhida para que ela atenda o seu pedido.

Você pode excluir a sua conta a qualquer momento pelo próprio aplicativo (Perfil → Excluir conta). Os dados que a lei fiscal obriga a guardar são mantidos pelo prazo legal; o restante é apagado.

A política de privacidade completa está disponível no link desta tela e no Perfil do aplicativo.
TXT,
    ],

    'revenda_padrao' => [
        // Muda junto com o texto padrão; o aceite registra `padrao-<versao>`.
        'versao' => env('TERMOS_REVENDA_PADRAO_VERSAO', '2026-11-21'),
        'titulo' => 'Termos de venda da revenda',
        // `{revenda}` é trocado pelo nome da revenda escolhida.
        'texto' => <<<'TXT'
Ao fazer pedidos pelo aplicativo, você compra diretamente de {revenda}.

{revenda} é responsável pelos preços exibidos, pelas formas de pagamento aceitas, pela entrega no endereço informado e pela emissão do documento fiscal da venda.

Para atender o seu pedido, {revenda} recebe o seu nome, telefone, endereço de entrega e, quando você informar, CPF e e-mail. Esses dados são usados para a venda, a entrega, a cobrança e as obrigações fiscais.

Dúvidas sobre um pedido, troca ou cancelamento devem ser tratadas com {revenda} pelos canais exibidos no aplicativo.
TXT,
    ],

    // Teto do texto que a revenda pode gravar no painel (caracteres).
    'texto_max' => 20000,
];
