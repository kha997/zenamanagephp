<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * OWN-2026-024 S0.25 — the link of a forgotten password. Not queueable on purpose: a queued message would store the link.
 */
class PasswordResetEmail extends Mailable
{
    public string $resetUrl;

    public function __construct(string $email, #[\SensitiveParameter] string $token)
    {
        // From the configured address, never from the request: a forged Host header must not decide where the link goes.
        // After the '#', so that the token and the address reach no server log.
        $this->resetUrl = rtrim((string) config('app.url'), '/') . route('password.reset.new', [], false)
            . '#token=' . rawurlencode($token) . '&email=' . rawurlencode($email);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Đặt lại mật khẩu ZenaManage');
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.password-reset',
            with: ['resetUrl' => $this->resetUrl, 'minutes' => (int) config('auth.passwords.users.expire')],
        );
    }
}
