<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\PasswordResetConfirmRequest;
use App\Http\Requests\Auth\PasswordResetRequest;
use App\Services\Auth\PasswordResetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PasswordResetController extends Controller
{
    public function __construct(private readonly PasswordResetService $passwords)
    {
    }

    /**
     * Send password reset link. The answer is the same whether or not the address has an account.
     */
    public function sendResetLink(PasswordResetRequest $request): JsonResponse
    {
        $this->passwords->sendLinkAfterResponse($request->string('email')->toString());

        return response()->json([
            'message' => 'Password reset link has been sent to your email.',
            'status' => 'success',
        ]);
    }

    /**
     * Reset password.
     */
    public function reset(PasswordResetConfirmRequest $request): JsonResponse
    {
        $done = $this->passwords->reset(
            $request->string('email')->toString(),
            $request->string('token')->toString(),
            $request->string('password')->toString(),
            $request
        );

        if (!$done) {
            return response()->json([
                'message' => 'Unable to reset password. Please check your token and try again.',
                'status' => 'error',
            ], 400);
        }

        return response()->json([
            'message' => 'Password has been reset successfully.',
            'status' => 'success',
        ]);
    }

    /**
     * Check if reset token is valid.
     */
    public function checkToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|string|email|max:255',
            'token' => 'required|string|max:255',
        ]);
        $valid = $this->passwords->linkIsValid($data['email'], $data['token']);

        return response()->json([
            'valid' => $valid,
            'message' => $valid ? 'Token is valid' : 'Invalid or expired token',
        ]);
    }
}
