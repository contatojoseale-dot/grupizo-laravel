<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\UploadProgressRedirects;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * Uploads com progresso (feedback.js) chegam por XHR: o redirecionamento vira JSON com o destino para o navegador
 * navegar sem consumir a mensagem da sessão. Envios comuns não mudam.
 */
final class UploadProgressRedirectsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware('web')->post('/__upload-probe', fn () => redirect('/destino')->with('success', 'Arquivo salvo.')
            ->withCookie(new Cookie('probe', '1')));
        Route::middleware('web')->post('/__upload-page', fn () => response('<p>pagina</p>'));
    }

    public function testRedirectBecomesJsonWithTheTargetForUploadRequests(): void
    {
        $response = $this->withoutMiddleware(\App\Http\Middleware\PreventRequestForgery::class)
            ->post('/__upload-probe', [], [UploadProgressRedirects::HEADER => '1']);

        $response->assertOk()
            ->assertExactJson(['redirect' => url('/destino')])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertCookie('probe')
            ->assertSessionHas('success', 'Arquivo salvo.');
    }

    public function testRegularSubmissionsStillRedirect(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\PreventRequestForgery::class)
            ->post('/__upload-probe')
            ->assertRedirect('/destino');
    }

    public function testNonRedirectResponsesAreLeftAlone(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\PreventRequestForgery::class)
            ->post('/__upload-page', [], [UploadProgressRedirects::HEADER => '1'])
            ->assertOk()
            ->assertSee('<p>pagina</p>', false);
    }
}
