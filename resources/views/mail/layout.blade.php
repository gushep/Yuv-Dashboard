{{-- Modelo dos e-mails do Metrics: faixa azul, corpo branco e rodapé com o motivo do envio e os links de preferência. --}}
<!doctype html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $subject ?? 'Yuv Sprint Metrics' }}</title>
</head>
<body style="margin:0;padding:24px 12px;background:#eef1f6;font-family:'DM Sans',Arial,Helvetica,sans-serif;color:#0d1117">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;margin:0 auto;background:#ffffff;border:1px solid #e5e9f5;border-radius:12px;overflow:hidden">
    <tr><td style="background:#1d6ef5;color:#ffffff;padding:18px 28px;font-weight:700;font-size:15px">Yuv Sprint Metrics{{ isset($headline) ? ' · '.$headline : '' }}</td></tr>
    <tr><td style="padding:28px;font-size:15px;line-height:1.5">
        @yield('content')
    </td></tr>
    <tr><td style="padding:16px 28px;background:#f8fafc;border-top:1px solid #e5e9f5;font-size:12px;color:#64748b;line-height:1.5">
        {{ $footer ?? '' }}
        @isset($preferencesUrl) <a href="{{ $preferencesUrl }}" style="color:#1d6ef5">Mudar preferências</a> @endisset
        @isset($unsubscribeUrl) · <a href="{{ $unsubscribeUrl }}" style="color:#1d6ef5">Parar de receber</a> @endisset
    </td></tr>
</table>
</body>
</html>
