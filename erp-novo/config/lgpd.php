<?php

/**
 * Exclusão de conta pelo titular no app (LGPD art. 18, VI — PIE P2-B-05).
 *
 * O prazo de guarda fiscal é CONFIGURAÇÃO, não constante: quem o define é o
 * jurídico, e ele pode mudar sem deploy de código. O padrão de 5 anos segue o
 * prazo decadencial do CTN (art. 173, I), contado a partir do primeiro dia do
 * exercício seguinte ao da última nota do titular.
 *
 * ⚠ Precisa da validação jurídica antes da publicação nas lojas.
 */
return [
    'retencao_fiscal_anos' => (int) env('LGPD_RETENCAO_FISCAL_ANOS', 5),

    // O que fica no lugar do nome quando não há documento fiscal a preservar.
    'nome_anonimizado' => 'Titular excluído',
];
