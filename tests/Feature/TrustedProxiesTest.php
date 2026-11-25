<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Atrás do Caddy (rede interna do Docker) e da Cloudflare, os redirecionamentos precisam sair em https. Com http, o
 * navegador bloqueia o envio do login pela CSP form-action 'self' e o login "trava" até atualizar a página.
 */
final class TrustedProxiesTest extends TestCase
{
    public function testRedirectsKeepHttpsWhenTheInternalProxySaysSo(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.7'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Port' => '443'])
            ->get('http://grupizo.test/dashboard')
            ->assertRedirect('https://grupizo.test/login');
    }

    public function testForwardedHeadersFromTheInternetAreIgnored(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.test'])
            ->get('http://grupizo.test/dashboard')
            ->assertRedirect('http://grupizo.test/login');
    }
}
