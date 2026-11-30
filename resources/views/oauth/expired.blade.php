{{-- Pedido de autorização já usado ou substituído por outro, sem como reabrir a tela de consentimento. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Autorização expirada · Yuv Sprint Metrics</title>
    @include('pwa-head')
    @include('oauth.style')
</head>
<body><main>
    <img src="/yuv-logo.png" alt="YUV">
    <h1>Este pedido de autorização expirou</h1>
    <p>Ele já foi usado ou foi substituído por um pedido mais novo, aberto em outra aba ou numa nova tentativa da ferramenta de IA.</p>
    <p>Feche esta aba, volte à ferramenta de IA e conecte o Metrics de novo.</p>
    <a class="button" href="{{ route('home') }}">Voltar ao Metrics</a>
</main></body></html>
