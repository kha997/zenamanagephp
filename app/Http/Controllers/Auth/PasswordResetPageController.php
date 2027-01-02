<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordResetConfirmRequest;
use App\Http\Requests\Auth\PasswordResetRequest;
use App\Services\Auth\PasswordResetService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * OWN-2026-024 S0.25 — the web pages for a forgotten password: ask for a link, then choose a new password.
 */
final class PasswordResetPageController extends Controller
{
    public function __construct(private readonly PasswordResetService $passwords)
    {
    }

    public function requestForm(): View
    {
        return view('auth.password-request');
    }

    public function send(PasswordResetRequest $request): RedirectResponse
    {
        $this->passwords->sendLinkAfterResponse($request->string('email')->toString());

        return redirect()->route('password.reset')
            ->with('success', 'We have emailed your password reset link, if this address belongs to an active account. Please also check your spam folder.');
    }

    public function newPasswordForm(): View
    {
        return view('auth.password-new');
    }

    public function store(PasswordResetConfirmRequest $request): RedirectResponse
    {
        $done = $this->passwords->reset(
            $request->string('email')->toString(),
            $request->string('token')->toString(),
            $request->string('password')->toString(),
            $request
        );

        return $done
            ? redirect()->route('login')->with('success', 'Your password has been changed. Please log in with the new password.')
            : redirect()->route('password.reset.new')->withErrors(['token' => 'This link is invalid, has expired or was already used. Please request a new one.']);
    }
}
