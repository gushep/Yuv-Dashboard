{{-- Moldura das telas da conta: barra com o caminho de volta ao Metrics e o conteúdo da tela. Segue o tema da pessoa. --}}
<!doctype html>
<html lang="pt-BR" data-theme="{{ auth()->user()?->theme->value ?? 'light' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title') · Yuv Sprint Metrics</title>
    @include('pwa-head')
    <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ URL::versioned('account.css') }}">
    <link rel="stylesheet" href="{{ URL::versioned('dark-theme.css') }}">
</head>
<body>
<header class="acc-top">
    <a href="{{ route('home') }}">Metrics</a>
    <span class="sep" aria-hidden="true">/</span>
    <strong>@yield('title')</strong>
    <nav class="right" aria-label="Conta">
        <a href="{{ route('profile.show') }}">Meu perfil</a>
        <a href="{{ route('notifications.preferences') }}">Preferências</a>
        <a href="{{ route('notifications.index') }}">Notificações</a>
    </nav>
</header>
<main class="acc-main @yield('main-class')">
    @if (session('status'))<div class="flash ok" role="status">{{ session('status') }}</div>@endif
    @if (session('warning'))<div class="flash warn" role="status">{{ session('warning') }}</div>@endif
    @if ($errors->any())
        <div class="flash error" role="alert"><ul class="errors">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @yield('content')
</main>
@stack('scripts')
</body>
</html>
