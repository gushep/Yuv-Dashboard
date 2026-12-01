{{-- Criar senha nova pelo link do e-mail (PasswordResetController). Link vencido ou já usado volta com o aviso e o
     caminho para pedir outro. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Criar senha nova · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
</head>
<body class="auth-page"><main class="auth-card">
    <img src="/yuv-logo.png" alt="YUV">
    <h1>Criar senha nova</h1>
    <p>Para <strong>{{ $email }}</strong></p>
    @if ($errors->any())
        <div class="flash error" role="alert">
            {{ $errors->first() }}
            @if ($errors->has('email'))<br><a href="{{ route('password.request') }}">Pedir um link novo</a>@endif
        </div>
    @endif
    <form method="POST" action="{{ route('password.update') }}" style="display:flex;flex-direction:column;gap:14px">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="email" value="{{ $email }}">
        <label class="field">Nova senha<input type="password" name="password" required minlength="10" autocomplete="new-password" autofocus></label>
        <ul class="rules"><li>Pelo menos 10 caracteres</li><li>Letras e números</li></ul>
        <label class="field">Confirmar nova senha<input type="password" name="password_confirmation" required autocomplete="new-password"></label>
        <button type="submit" class="btn" style="min-height:46px">Salvar e entrar</button>
    </form>
    <p style="font-size:12px">Ao salvar, as sessões abertas em outros dispositivos são encerradas.</p>
</main></body></html>
