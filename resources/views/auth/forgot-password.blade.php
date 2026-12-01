{{-- Esqueci minha senha (PasswordResetController): pede o e-mail e envia o link. A resposta é sempre a mesma, exista ou
     não o cadastro, para não revelar quem tem conta. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Esqueci minha senha · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
</head>
<body class="auth-page"><main class="auth-card">
    <img src="/yuv-logo.png" alt="YUV">
    @if (session('status'))
        <h1>Confira seu e-mail</h1>
        <p>Se <strong>{{ session('email') }}</strong> estiver cadastrado, o link chega em alguns minutos. Ele vale por {{ $minutes }} minutos e só pode ser usado uma vez.</p>
        <p style="font-size:13px">Não chegou? Veja o spam ou peça de novo abaixo.</p>
    @else
        <h1>Esqueci minha senha</h1>
        <p>Informe o e-mail de acesso. Se ele estiver cadastrado, enviamos um link para criar uma senha nova.</p>
    @endif
    @if ($errors->any())<div class="flash error" role="alert">{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('password.email') }}" style="display:flex;flex-direction:column;gap:14px">
        @csrf
        <label class="field">E-mail<input type="email" name="email" value="{{ old('email', session('email')) }}" required autocomplete="username" autofocus></label>
        <button type="submit" class="btn" style="min-height:46px">{{ session('status') ? 'Enviar de novo' : 'Enviar link' }}</button>
    </form>
    <a href="{{ route('login') }}" style="text-align:center;font-size:13px;font-weight:600">Voltar para o login</a>
</main></body></html>
