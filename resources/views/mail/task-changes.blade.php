@extends('mail.layout')

@section('content')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0 0 16px">{{ $intro }}</p>
    <div style="border:1px solid #e5e9f5;border-radius:10px;padding:18px;margin:0 0 20px">
        @if ($item['details'] !== '')<div style="font-size:12px;color:#64748b;margin-bottom:8px">{{ $item['details'] }}</div>@endif
        <div style="font-size:16px;font-weight:700;margin-bottom:12px">{{ $item['name'] }}</div>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;border-collapse:collapse">
            @foreach ($changes as $change)
                <tr>
                    <td style="padding:8px 8px 8px 0;color:#4b5568;vertical-align:top;width:140px;border-top:{{ $loop->first ? '0' : '1px solid #f1f5f9' }}">{{ $change['field'] !== '' ? $change['field'] : $change['title'] }}</td>
                    <td style="padding:8px 0;border-top:{{ $loop->first ? '0' : '1px solid #f1f5f9' }}">
                        {{ $change['from'] !== '' ? $change['from'] : '—' }} <span style="color:#94a3b8">→</span> <strong>{{ $change['to'] !== '' ? $change['to'] : '—' }}</strong>
                        <div style="font-size:12px;color:#64748b">{{ $change['actor'] !== '' ? $change['actor'].' · ' : '' }}{{ \Illuminate\Support\Carbon::parse($change['occurred_at'])->timezone('America/Sao_Paulo')->format('d/m/Y H:i') }}</div>
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
    @if ($item['url'] !== '')<p style="margin:0">@include('mail.partials.button', ['url' => $item['url'], 'label' => 'Abrir no Metrics'])</p>@endif
@endsection
