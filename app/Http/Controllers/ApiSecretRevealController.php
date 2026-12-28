<?php

namespace App\Http\Controllers;

use App\Services\ApiSecretReveal;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class ApiSecretRevealController extends Controller
{
    public function issue(Request $request, string $mode, ApiSecretReveal $reveal): JsonResponse
    {
        // Prevent normal form submissions and flashing of sensitive input.
        abort_unless($request->expectsJson() && $request->isJson(), 415);
        try {
            $challenge = $reveal->issue($request, $mode);
        } catch (QueryException) {
            throw ValidationException::withMessages(['reveal' => 'Credential verification is unavailable. Check the database migration and retry.']);
        }
        return $this->privateJson(['message' => 'Verification code sent to your registered email.'] + $challenge);
    }

    public function verify(Request $request, string $mode, ApiSecretReveal $reveal): JsonResponse
    {
        abort_unless($request->expectsJson() && $request->isJson(), 415);
        $data = $request->validate([
            'challenge_id' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/D'],
            'otp' => ['required', 'string', 'regex:/^[0-9]{6}$/D'],
        ]);
        try {
            $secret = $reveal->verify($request, $mode, $data['challenge_id'], $data['otp']);
        } catch (QueryException) {
            throw ValidationException::withMessages(['otp' => 'Verification is unavailable. Please request a new code.']);
        }

        return $this->privateJson(['secret' => $secret, 'display_seconds' => ApiSecretReveal::DISPLAY_SECONDS]);
    }

    private function privateJson(#[\SensitiveParameter] array $data): JsonResponse
    {
        return response()->json($data)->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
