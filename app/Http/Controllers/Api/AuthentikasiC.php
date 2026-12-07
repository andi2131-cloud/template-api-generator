<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\AuthentikasiRequest;
use App\Http\Resources\AuthentikasiResource;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class AuthentikasiC extends \App\Http\Controllers\Controller
{
    use ApiResponse;

    public function login(AuthentikasiRequest $request): JsonResponse
    {
        $credentials = $request->validated();
        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return $this->errorResponse('Email atau password tidak valid.', [], 401);
        }

        return $this->successResponse('Login berhasil.', [
            'token' => $user->createToken('api-token')->plainTextToken,
            'user' => new AuthentikasiResource($user),
        ]);
    }
}