@extends('mail.layout')

@section('content')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0 0 20px">Recebemos um pedido para criar uma senha nova na sua conta do Metrics.</p>
    <p style="margin:0 0 20px">@include('mail.partials.button', ['url' => $url, 'label' => 'Criar senha nova'])</p>
    <p style="margin:0 0 8px;font-size:13px;color:#4b5568">O link vale por {{ $minutes }} minutos e só pode ser usado uma vez.</p>
    <p style="margin:0;font-size:13px;color:#4b5568">Não foi você? Ignore este e-mail: sua senha atual continua valendo.</p>
@endsection
