<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * OWN-2026-024 S0.25 — a session opened with an older password is signed out on its next request. The session in which the
 * signed-in user changes the own password stays open.
 *
 * Same idea and session key (written by SessionGuard at sign-in) as Laravel's AuthenticateSession, bound to the `web` guard
 * and to the user the key was written for.
 */
final class EndSessionsAfterPasswordChange
{
    private const PASSWORD_KEY = 'password_hash_web';

    private const USER_KEY = 'password_hash_web_user';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        if (!$guard instanceof SessionGuard || !$request->hasSession()) {
            return $next($request);
        }

        $user = $guard->user();
        if ($user instanceof User && $this->passwordChanged($request, $guard, $user)) {
            $guard->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => 'Unauthenticated.'], 401)
                : redirect('/login')->withErrors(['email' => 'Mật khẩu đã được thay đổi. Vui lòng đăng nhập lại.']);
        }

        $response = $next($request);

        $user = $guard->user();
        if ($user instanceof User) {
            $request->session()->put([
                self::PASSWORD_KEY => $guard->hashPasswordForCookie($user->getAuthPassword()),
                self::USER_KEY => (string) $user->id,
            ]);
        }

        return $response;
    }

    private function passwordChanged(Request $request, SessionGuard $guard, User $user): bool
    {
        $stored = $request->session()->get(self::PASSWORD_KEY);
        $storedFor = $request->session()->get(self::USER_KEY, (string) $user->id);

        if (!is_string($stored)) {
            // Signing in writes the key, so this session is older than the key. It may also be older than a recent reset.
            $changedAt = $user->getAttribute('password_changed_at');

            return $changedAt !== null && Carbon::parse($changedAt)->gt(now()->subMinutes((int) config('session.lifetime')));
        }

        return $storedFor === (string) $user->id
            && !hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $stored);
    }
}
