<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

final class HomeController extends Controller
{
    public function index(): RedirectResponse
    {
        return redirect()->to(Auth::check() ? route('dashboard') : route('login'), 303);
    }
}
