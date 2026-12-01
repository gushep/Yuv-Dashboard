@extends('mail.layout')

@section('content')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0 0 16px"><strong>{{ $title }}</strong></p>
    <div style="border:1px solid #e5e9f5;border-radius:10px;padding:18px;margin:0 0 20px">
        <div style="font-size:12px;color:#64748b;margin-bottom:8px">{{ $payload['context'] }}</div>
        <div style="font-size:16px;font-weight:700">{{ $payload['description'] }}</div>
        @if ($payload['item_name'] !== '')<div style="font-size:13px;color:#4b5568;margin-top:6px">Card: {{ $payload['item_name'] }}</div>@endif
        @if ($payload['due_date'])<div style="font-size:13px;color:#4b5568;margin-top:6px">Prazo: {{ \Illuminate\Support\Carbon::parse($payload['due_date'])->format('d/m/Y') }}</div>@endif
        @if ($payload['actor'] !== '')<div style="font-size:12px;color:#64748b;margin-top:10px">Por {{ $payload['actor'] }}</div>@endif
    </div>
    <p style="margin:0">@include('mail.partials.button', ['url' => $payload['url'], 'label' => $payload['source'] === 'retro' ? 'Abrir a Retrospectiva' : 'Abrir a Daily'])</p>
@endsection
