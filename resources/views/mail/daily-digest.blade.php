@extends('mail.layout')

@section('content')
    @php($link = fn (string $url, string $name) => $url !== '' ? '<a href="'.e($url).'" style="color:#1d6ef5;font-weight:600;text-decoration:none">'.e($name).'</a>' : '<strong>'.e($name).'</strong>')
    <p style="margin:0 0 16px">Olá, {{ $user->name }}.</p>
    <p style="margin:0 0 20px">
        {{ ucfirst($digest['period']) }}:
        <strong>{{ count($digest['status']) }}</strong> {{ count($digest['status']) === 1 ? 'task mudou' : 'tasks mudaram' }} de status,
        <strong>{{ count($digest['changes']) }}</strong> {{ count($digest['changes']) === 1 ? 'outra alteração' : 'outras alterações' }},
        <strong>{{ array_sum(array_column($digest['comments'], 'count')) }}</strong> {{ array_sum(array_column($digest['comments'], 'count')) === 1 ? 'comentário' : 'comentários' }}
        e <strong>{{ count($digest['actions']) }}</strong> {{ count($digest['actions']) === 1 ? 'aviso' : 'avisos' }} da Daily e da Retro.
    </p>

    @if ($digest['status'] !== [])
        <div style="font-size:13px;font-weight:700;margin:0 0 8px">Mudanças de status</div>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:13px;border-collapse:collapse;margin:0 0 20px">
            @foreach ($digest['status'] as $row)
                <tr>
                    <td style="padding:10px 8px 10px 0;border-bottom:1px solid #f1f5f9;vertical-align:top">{!! $link($row['item_url'], $row['item_name']) !!}<div style="font-size:11px;color:#64748b;margin-top:2px">{{ $row['actor'] !== '' ? $row['actor'].' · ' : '' }}{{ $row['at'] }}</div></td>
                    <td style="padding:10px 0;border-bottom:1px solid #f1f5f9;vertical-align:top;width:210px">{{ $row['from'] !== '' ? $row['from'] : 'sem status' }} → <strong>{{ $row['to'] }}</strong>@if ($row['count'] > 1)<div style="font-size:11px;color:#64748b">{{ $row['count'] }} mudanças no período</div>@endif</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if ($digest['changes'] !== [])
        <div style="font-size:13px;font-weight:700;margin:0 0 8px">Outras alterações</div>
        <ul style="margin:0 0 20px;padding-left:18px;font-size:13px;line-height:1.7">
            @foreach ($digest['changes'] as $row)
                <li>{!! $link($row['item_url'], $row['item_name']) !!}: {{ mb_strtolower($row['field']) }} {{ $row['from'] !== '' ? $row['from'] : '—' }} → {{ $row['to'] !== '' ? $row['to'] : '—' }}@if ($row['actor'] !== '') <span style="color:#64748b">· {{ $row['actor'] }}</span>@endif</li>
            @endforeach
        </ul>
    @endif

    @if ($digest['comments'] !== [])
        <div style="font-size:13px;font-weight:700;margin:0 0 8px">Comentários</div>
        <ul style="margin:0 0 20px;padding-left:18px;font-size:13px;line-height:1.7">
            @foreach ($digest['comments'] as $row)
                <li>{!! $link($row['item_url'], $row['item_name']) !!}: {{ $row['count'] }} {{ $row['count'] === 1 ? 'comentário' : 'comentários' }}@if ($row['authors'] !== '') <span style="color:#64748b">· {{ $row['authors'] }}</span>@endif</li>
            @endforeach
        </ul>
    @endif

    @if ($digest['actions'] !== [])
        <div style="font-size:13px;font-weight:700;margin:0 0 8px">Suas ações da Daily e da Retro</div>
        <ul style="margin:0 0 20px;padding-left:18px;font-size:13px;line-height:1.7">
            @foreach ($digest['actions'] as $row)
                <li style="{{ $row['late'] ? 'color:#b91c1c' : '' }}">{{ $row['label'] }}: <strong>{{ $row['description'] }}</strong> <span style="color:#64748b">· {{ $row['context'] }}</span></li>
            @endforeach
        </ul>
    @endif

    <p style="margin:0">@include('mail.partials.button', ['url' => route('notifications.index'), 'label' => 'Ver tudo no Metrics'])</p>
@endsection
