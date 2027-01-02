<?php

declare(strict_types=1);

namespace App\Services\Auth;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Throwable;

/**
 * OWN-2026-024 S0.25 — a user who forgot the password sets a new one through a link sent by e-mail. Shared by the web pages
 * and `api/auth/password/reset*`.
 *
 * - Nothing said or timed tells whether an address has an account; a deactivated account counts as none.
 * - A link works once, for `auth.passwords.users.expire` minutes, and only for the account it was sent to.
 * - A reset ends the user's API tokens, "remember me" cookies and open sessions (EndSessionsAfterPasswordChange).
 * - No token, password, address or exception message is logged: a database message carries the values it was given.
 */
final class PasswordResetService
{
    /** Long enough to hide one password-hash comparison, which only happens for an address that has a link waiting. */
    private const MIN_MICROSECONDS = 600_000;

    /**
     * Runs after the response has been sent, so neither its content nor its timing depends on the address. Sent directly, not
     * queued: a queued message would keep the link in the jobs table.
     */
    public function sendLinkAfterResponse(string $email): void
    {
        $pending = true;
        app()->terminating(function () use ($email, &$pending): void {
            if (!$pending) {
                return;
            }
            $pending = false;

            try {
                Password::sendResetLink(['email' => $email, 'is_active' => true]);
            } catch (Throwable $e) {
                Log::error('Password reset link could not be sent', ['exception' => $e::class]);
            }
        });
    }

    public function linkIsValid(string $email, #[\SensitiveParameter] string $token): bool
    {
        return (new Timebox())->call(fn (): bool => $this->matches($email, $token), self::MIN_MICROSECONDS);
    }

    public function reset(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password, Request $request): bool
    {
        return (new Timebox())->call(function (Timebox $timebox) use ($email, $token, $password, $request): bool {
            // Before the lock: attempts with a made-up link would queue on it for an existing address only, and so tell it apart.
            if (!$this->matches($email, $token)) {
                return false;
            }

            try {
                $done = DB::transaction(function () use ($email, $token, $password, $request): bool {
                    // Two requests with the same link: the second waits here and then finds the link used.
                    User::query()->where('email', $email)->lockForUpdate()->value('id');

                    return Password::reset(
                        ['email' => $email, 'is_active' => true, 'token' => $token, 'password' => $password],
                        fn (User $user, string $new) => $this->store($user, $new, $request)
                    ) === Password::PASSWORD_RESET;
                });
            } catch (Throwable $e) {
                Log::error('Password reset failed', ['exception' => $e::class]);

                return false;
            }

            if ($done) {
                $timebox->returnEarly();
            }

            return $done;
        }, self::MIN_MICROSECONDS);
    }

    private function matches(string $email, #[\SensitiveParameter] string $token): bool
    {
        try {
            $user = Password::getUser(['email' => $email, 'is_active' => true]);

            return $user !== null && Password::tokenExists($user, $token);
        } catch (Throwable $e) {
            Log::error('Password reset link could not be checked', ['exception' => $e::class]);

            return false;
        }
    }

    private function store(User $user, #[\SensitiveParameter] string $password, Request $request): void
    {
        $user->forceFill([
            'password' => Hash::make($password),
            'password_changed_at' => now(),
            'remember_token' => Str::random(60),
        ])->save();
        $user->tokens()->delete();

        AuditLog::query()->create([
            'user_id' => (string) $user->id,
            'tenant_id' => $user->tenant_id,
            'action' => 'auth.password.reset',
            'entity_type' => 'user',
            'entity_id' => (string) $user->id,
            'new_data' => ['source' => $request->is('api/*') ? 'api' : 'web'],
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);
    }
}
