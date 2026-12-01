{{-- Confirmação do "Parar de receber" dos e-mails (link assinado, sem login). --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>E-mails desligados · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
</head>
<body class="auth-page"><main class="auth-card">
    <img src="/yuv-logo.png" alt="YUV">
    <h1>Você não vai mais receber e-mails</h1>
    <p>
        @if ($user->notificationPreferences()->wantsPlatform())
            Os avisos continuam só no sininho do Metrics.
        @else
            As notificações de {{ $user->email }} foram desligadas.
        @endif
        Para mudar de novo, entre no Metrics e abra Preferências de notificação.
    </p>
    <a class="btn" href="{{ route('notifications.preferences') }}" style="min-height:46px">Abrir preferências</a>
</main></body></html>
