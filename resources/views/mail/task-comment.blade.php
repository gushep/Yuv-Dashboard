@extends('mail.layout')

@section('content')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0 0 16px">{{ $intro }}</p>
    <div style="font-size:16px;font-weight:700;margin:0 0 12px">{{ $comment['item_name'] }}</div>
    <div style="border:1px solid #e5e9f5;border-radius:10px;padding:16px;background:#fafbff;margin:0 0 20px">
        <div style="font-size:13px"><strong>{{ $author }}</strong> <span style="color:#64748b">· {{ \Illuminate\Support\Carbon::parse($comment['occurred_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</span></div>
        <p style="margin:6px 0 0;font-size:14px;line-height:1.5;white-space:pre-line">{{ $comment['text'] }}</p>
    </div>
    @if ($comment['item_url'] !== '')<p style="margin:0">@include('mail.partials.button', ['url' => $comment['item_url'], 'label' => 'Responder no Metrics'])</p>@endif
@endsection
