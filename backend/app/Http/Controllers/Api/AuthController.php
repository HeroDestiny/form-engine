<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

class AuthController extends Controller
{
    public function __construct(private readonly AuthService $authService) {}

    public function login(LoginRequest $request): JsonResponse
    {
        if (EnsureFrontendRequestsAreStateful::fromFrontend($request) && $request->hasSession()) {
            $payload = $this->authService->loginStateful($request->validated());
            Auth::guard('web')->login($payload['user']);
            $request->session()->regenerate();
        } else {
            $payload = $this->authService->login($request->validated());
        }

        return response()->json([
            'success' => true,
            'data' => $payload,
            'message' => 'Login realizado com sucesso',
            'errors' => null,
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => [
                'user' => $user,
                'tenant' => $user?->tenant,
            ],
            'message' => 'Usuario autenticado',
            'errors' => null,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $this->authService->logout($request->user());

        if ($request->hasSession()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json([
            'success' => true,
            'data' => null,
            'message' => 'Logout realizado com sucesso',
            'errors' => null,
        ]);
    }
}
