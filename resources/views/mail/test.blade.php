@extends('mail.layout')

@section('content')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0">Tudo certo: este endereço recebe os avisos do Metrics.</p>
@endsection
