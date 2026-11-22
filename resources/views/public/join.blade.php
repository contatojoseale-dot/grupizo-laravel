{{-- Aviso de link de campanha sem destino agora (antes joinPage() em public/join.php). Página isolada, sem scripts. --}}
<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="description" content="{{ $message }}">
    <title>{{ $title }}</title>
    <style>
        *{box-sizing:border-box}html{background:#080d16;color:#edf3fa;font-family:Arial,Helvetica,sans-serif}
        body{margin:0}.campaign-link-status{display:grid;min-height:100vh;place-items:center;padding:24px}
        .campaign-link-status>div{width:min(100%,480px);padding:34px;border:1px solid rgba(61,134,255,.28);border-radius:18px;background:linear-gradient(135deg,rgba(47,125,245,.1),rgba(15,27,47,.72));box-shadow:inset 0 1px rgba(255,255,255,.04);text-align:center}
        .campaign-link-status small{color:#23d5e8;font-size:11px;font-weight:800;letter-spacing:.16em;text-transform:uppercase}
        .campaign-link-status h1{margin:12px 0;color:#edf3fa;font-size:clamp(24px,5vw,34px);letter-spacing:-.04em}
        .campaign-link-status p{margin:0;color:#98a6b7;font-size:14px;line-height:1.65}
    </style>
</head>
<body>
<main class="campaign-link-status">
    <div>
        <small>{{ __('public.join.kicker') }}</small>
        <h1>{{ $title }}</h1>
        <p>{{ $message }}</p>
    </div>
</main>
</body>
</html>
