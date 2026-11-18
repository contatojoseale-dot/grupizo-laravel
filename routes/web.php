<?php

declare(strict_types=1);

use App\Http\Controllers\Blacklist\BlacklistController;
use App\Http\Controllers\Contacts\ContactsController;
use App\Http\Controllers\Auth\AcceptInviteController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\TwoFactorLoginController;
use App\Http\Controllers\Auth\VerifyEmailController;
use App\Http\Controllers\ClientContextController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Preferences\LocaleController;
use App\Http\Controllers\Preferences\ThemeController;
use App\Http\Controllers\Settings\SecuritySettingsController;
use App\Http\Controllers\Settings\TeamSettingsController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])->name('login.store');
    Route::get('/login/two-factor', [TwoFactorLoginController::class, 'show'])->name('login.two-factor');
    Route::post('/login/two-factor', [TwoFactorLoginController::class, 'store'])->name('login.two-factor.store');
    Route::get('/forgot-password', [ForgotPasswordController::class, 'show'])->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
    Route::get('/reset-password', [ResetPasswordController::class, 'show'])->name('password.reset');
    Route::post('/reset-password', [ResetPasswordController::class, 'store'])->name('password.update');
});

Route::get('/verify-email', [VerifyEmailController::class, 'verify'])->name('verification.verify');
Route::get('/accept-invite', [AcceptInviteController::class, 'show'])->name('invite.accept');
Route::post('/accept-invite', [AcceptInviteController::class, 'store'])->name('invite.accept.store');
Route::post('/logout', [LogoutController::class, 'destroy'])->name('logout');

Route::post('/locale', [LocaleController::class, 'update'])->name('preferences.locale');

Route::middleware(['auth', 'grupizo.auth'])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/theme', [ThemeController::class, 'update'])->name('preferences.theme');
    Route::post('/client-context', [ClientContextController::class, 'update'])->name('client-context.update');

    Route::get('/contacts', [ContactsController::class, 'index'])->name('contacts.index');
    Route::post('/contacts', [ContactsController::class, 'update'])->name('contacts.update');
    Route::get('/contacts/details', [ContactsController::class, 'details'])->name('contacts.details');
    Route::middleware('grupizo.full-access')->group(function (): void {
        Route::get('/blacklist', [BlacklistController::class, 'index'])->name('blacklist.index');
        Route::post('/blacklist', [BlacklistController::class, 'update'])->name('blacklist.update');
    });
    Route::get('/settings/account', static fn (): RedirectResponse => redirect()->route('settings.security'))->name('settings.account');
    Route::get('/settings/security', [SecuritySettingsController::class, 'show'])->name('settings.security');
    Route::post('/settings/security', [SecuritySettingsController::class, 'update'])->name('settings.security.update');

    Route::middleware('grupizo.owner')->group(function (): void {
        Route::get('/settings/team', [TeamSettingsController::class, 'show'])->name('settings.team');
        Route::post('/settings/team', [TeamSettingsController::class, 'update'])->name('settings.team.update');
    });
});
