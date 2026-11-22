@extends('publico.layout')

@section('titulo', 'Excluir conta')

@section('conteudo')
<h1>Como excluir sua conta</h1>
<p class="vig">Aplicativo {{ $p['app_nome'] }} · {{ $p['razao_social'] }}</p>

<h2>Pelo aplicativo (imediato)</h2>
<ol>
    <li>Abra o aplicativo <strong>{{ $p['app_nome'] }}</strong> e entre com seu telefone.</li>
    <li>Toque em <strong>Perfil</strong>.</li>
    <li>Toque em <strong>Excluir conta</strong> e confirme.</li>
</ol>

<h2>Sem o aplicativo</h2>
<p>Se você não tem mais o aplicativo ou não consegue entrar, peça a exclusão por um dos contatos abaixo, informando o
telefone cadastrado. Confirmamos a identidade do titular antes de atender e respondemos em até 15 dias.</p>
@include('publico.contato')

<h2>O que acontece quando a conta é excluída</h2>
<ul>
    <li>Seu acesso ao aplicativo é encerrado na hora, em todos os aparelhos, e o seu usuário é apagado.</li>
    <li><strong>Apagamos:</strong> e-mail, data de nascimento, telefones, endereços, aparelhos cadastrados para
        notificação e o telefone de entrega dos seus pedidos.</li>
    <li><strong>O que guardamos por obrigação legal:</strong> se houver nota fiscal emitida em seu nome, o nome e o CPF
        ficam guardados pelo prazo da legislação tributária ({{ config('lgpd.retencao_fiscal_anos') }} anos, contados a
        partir do ano seguinte ao da última nota) e são apagados ao fim do prazo. Sem nota fiscal, o nome e o CPF também
        são apagados na hora. Os pedidos já realizados continuam no registro da revenda, sem os seus dados de contato.</li>
</ul>

<p>Mais detalhes na <a href="{{ url('privacidade') }}">Política de Privacidade</a>.</p>
@endsection
