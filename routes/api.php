<?php

declare(strict_types=1);

use App\Http\Controllers\Workers\ExternalWorkerController;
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
