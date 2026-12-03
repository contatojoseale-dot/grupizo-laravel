<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

final class ForgotPasswordController extends Controller
{
    public function show(): View
    {
        return view('auth.forgot-password', ['errorsList' => []]);
    }

    public function store(): RedirectResponse
    {
        return redirect()->route('password.request', status: 303);
    }
}
