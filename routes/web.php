<?php

declare(strict_types=1);

use App\Http\Controllers\HomeController;
use App\Http\Controllers\Preferences\LocaleController;
use App\Http\Controllers\Preferences\ThemeController;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

// Placeholder named login route until Stage 2 implements full authentication flows.
Route::get('/login', [HomeController::class, 'index'])->name('login');

Route::post('/locale', [LocaleController::class, 'update'])->name('preferences.locale');
Route::post('/theme', [ThemeController::class, 'update'])->middleware('auth')->name('preferences.theme');
