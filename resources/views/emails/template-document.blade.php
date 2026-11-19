<!doctype html>
<html lang="{{ $languageTag }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>{{ $subject }}</title>
    <style @if($styleNonce) nonce="{{ $styleNonce }}" @endif>
        @media (max-width: 520px) {
            .gz-outer { padding: 20px 10px !important; }
            .gz-head { padding: 30px 24px 18px !important; }
            .gz-brand { font-size: 34px !important; }
            .gz-content, .gz-footer, .gz-rule { padding-left: 28px !important; padding-right: 28px !important; }
            .gz-title { font-size: 27px !important; }
            .gz-copy { font-size: 16px !important; }
        }
    </style>
</head>
<body style="margin:0;padding:0;background:#f4f7fb;font-family:Arial,Helvetica,sans-serif;color:#0f2341">
<table class="gz-shell" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f4f7fb">
    <tr><td class="gz-outer" align="center" style="padding:40px 16px">
        <table class="gz-card" role="presentation" width="600" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:600px;background:#fff;border-radius:18px;box-shadow:0 10px 35px rgba(15,35,65,.08)">
            <tr><td class="gz-head" align="center" style="padding:42px 40px 22px">
                <table role="presentation" cellspacing="0" cellpadding="0" border="0">
                    <tr>
                        @if($logoUrl !== '')
                            <td valign="middle" style="padding-right:10px"><img alt="" src="{{ $logoUrl }}" width="42" height="42" style="display:block;border:0"></td>
                        @endif
                        <td class="gz-brand" valign="middle" style="font-size:42px;line-height:42px;font-weight:700;letter-spacing:-2px;color:#0f2341">Grupizo</td>
                    </tr>
                </table>
            </td></tr>
            <tr><td class="gz-content" style="padding:0 48px">
                <h1 class="gz-title" style="margin:0 0 24px;color:#0f2341;font-size:32px;line-height:1.2;font-weight:700;text-align:center">{{ $subject }}</h1>
                @foreach($blocks as $block)
                    @if($block['action'])
                        <table class="gz-action" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="width:100%;margin:34px 0 36px">
                            <tr><td align="center" bgcolor="#1677ff" style="border-radius:10px;background:#1677ff">
                                <a class="gz-button" href="{{ $block['parts'][0]['url'] }}" target="_blank" rel="noopener noreferrer" style="display:block;padding:17px 28px;border-radius:10px;background:#1677ff;color:#fff;font-size:17px;font-weight:700;line-height:1;text-decoration:none">{{ $block['parts'][0]['text'] }}</a>
                            </td></tr>
                        </table>
                    @else
                        <p class="gz-copy" style="margin:0 0 18px;color:#27384f;font-size:17px;line-height:1.65">
                            @foreach($block['parts'] as $part)
                                @if($part['url'] !== null)
                                    <a href="{{ $part['url'] }}" style="color:#1677ff">{{ $part['text'] }}</a>
                                @else
                                    {!! nl2br(e($part['text']), false) !!}
                                @endif
                            @endforeach
                        </p>
                    @endif
                @endforeach
            </td></tr>
            <tr><td class="gz-rule" style="padding:0 48px"><div style="height:1px;background:#e3e8ef"></div></td></tr>
            <tr><td class="gz-footer" align="center" style="padding:28px 48px 36px;color:#8090a6;font-size:13px;line-height:1.6">
                {{ __('email_templates.document.notice', [], $locale) }}<br>
                @if($support !== '')
                    {{ __('email_templates.document.support', [], $locale) }} <a href="mailto:{{ $support }}" style="color:#1677ff">{{ $support }}</a><br>
                @else
                    {{ __('email_templates.document.support_fallback', [], $locale) }}<br>
                @endif
                @if($baseUrl !== '')
                    <a href="{{ $baseUrl }}" target="_blank" rel="noopener noreferrer" style="color:#697b90;text-decoration:none">{{ $baseUrl }}</a><br>
                @endif
                <small style="color:#697b90">{{ __('email_templates.document.copyright', ['year' => $year], $locale) }}</small>
            </td></tr>
        </table>
        <p style="max-width:600px;color:#697b90;font-size:11px;line-height:1.5">{{ __('email_templates.document.automatic', [], $locale) }}</p>
    </td></tr>
</table>
</body>
</html>
