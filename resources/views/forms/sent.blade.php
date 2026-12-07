{{-- Confirmação do formulário público (PublicFormController::sent): mostra o protocolo (id da task) do envio. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Envio recebido · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
</head>
<body class="auth-page"><main class="auth-card">
    <img src="/yuv-logo.png" alt="YUV">
    <h1>Recebemos seu envio</h1>
    @if ($protocol)
        <p>Guarde o número do protocolo para acompanhar o pedido com o time:</p>
        <div class="protocol">Protocolo #{{ $protocol }}</div>
    @endif
    <p>O pedido entrou no Funil de Demandas com o status <strong>Novo</strong>. O time analisa e dá retorno pelo e-mail informado.</p>
    <a href="{{ route('forms.create', $form) }}" class="btn ghost" style="min-height:46px">Enviar outro</a>
</main></body></html>
