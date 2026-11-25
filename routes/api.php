<?php

declare(strict_types=1);

use App\Http\Controllers\Automations\AutomationWebhookController;
use App\Http\Controllers\WhatsApp\ConnectorCallbackController;
use App\Http\Controllers\Workers\ExternalWorkerController;
use App\Http\Middleware\VerifyConnectorSignature;
use Illuminate\Support\Facades\Route;

/*
 * Rotas sem sessão, cookies nem CSRF (grupo "api", prefixo /api). Os caminhos .php são os do original, porque o
 * grupizo-worker.py instalado nos workers e o conector do WhatsApp chamam esses endereços.
 */
Route::prefix('worker')->name('worker-api.')->group(function (): void {
    Route::post('/pair.php', [ExternalWorkerController::class, 'pair'])->name('pair');
    Route::post('/heartbeat.php', [ExternalWorkerController::class, 'heartbeat'])->name('heartbeat');
    Route::post('/claim.php', [ExternalWorkerController::class, 'claim'])->name('claim');
    Route::post('/result.php', [ExternalWorkerController::class, 'result'])->name('result');
    Route::post('/tunnel-auth.php', [ExternalWorkerController::class, 'tunnelAuth'])->name('tunnel-auth');
    Route::post('/tunnel-policy.php', [ExternalWorkerController::class, 'tunnelPolicy'])->name('tunnel-policy');
});

// Callbacks assinados do conector do WhatsApp (os caminhos do whatsapp-connector/.env.example). O número é o maior
// corpo aceito, o mesmo limite de leitura do original.
Route::post('/whatsapp-broadcast-status.php', [ConnectorCallbackController::class, 'broadcastStatus'])
    ->middleware(VerifyConnectorSignature::class . ':131073')->name('connector.broadcast-status');
Route::post('/whatsapp-community-member-event.php', [ConnectorCallbackController::class, 'memberEvent'])
    ->middleware(VerifyConnectorSignature::class . ':65537')->name('connector.member-event');
Route::post('/whatsapp-poll-response.php', [ConnectorCallbackController::class, 'pollResponse'])
    ->middleware(VerifyConnectorSignature::class . ':32769')->name('connector.poll-response');
Route::post('/whatsapp-engagement-event.php', [ConnectorCallbackController::class, 'engagementEvent'])
    ->middleware(VerifyConnectorSignature::class . ':2097153')->name('connector.engagement-event');
Route::post('/mcp-schedule-dispatch-guard.php', [ConnectorCallbackController::class, 'dispatchGuard'])
    ->middleware(VerifyConnectorSignature::class . ':4096')->name('connector.dispatch-guard');

// Webhook público das automações: o token da URL autoriza; os métodos aceitos dependem do gatilho.
Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '/automation-webhook.php', AutomationWebhookController::class)->name('automations.webhook');
