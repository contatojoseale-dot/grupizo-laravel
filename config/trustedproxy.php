<?php

declare(strict_types=1);

/*
 * Proxies cujos cabeçalhos X-Forwarded-* o Laravel aceita (Illuminate\Http\Middleware\TrustProxies).
 *
 * Na VPS, Cloudflare termina o HTTPS e o Caddy repassa para o container `app` pela rede interna do Docker, avisando
 * o protocolo em X-Forwarded-Proto. Sem confiar nesse salto, o Laravel acha que a requisição é HTTP e gera
 * redirecionamentos para `http://`; o navegador então bloqueia o envio do login pela CSP `form-action 'self'`.
 * O padrão confia só em endereços privados, que é de onde o Caddy fala com o app; o container `app` não publica
 * porta, então ninguém de fora chega por esses endereços.
 */
return [
    'proxies' => env('TRUSTED_PROXIES', '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7'),
];
