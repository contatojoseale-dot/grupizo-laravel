<?php

declare(strict_types=1);

use App\Http\Controllers\Email\EmailAssetController;
use Illuminate\Support\Facades\Route;

// Email clients must be able to load registered images without a Grupizo session.
Route::get('/email-asset.php', EmailAssetController::class)->name('email.asset');
