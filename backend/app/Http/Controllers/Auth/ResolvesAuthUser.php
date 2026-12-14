<?php
namespace App\Http\Controllers\Concerns;

use App\Models\User;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;

trait ResolvesAuthUser
{
    /** The route group is already behind `auth.jwt`, so this only reads the user from the token. */
    protected function authUser(): User
    {
        /** @var User $user */
        $user = JWTAuth::parseToken()->authenticate();
        return $user;
    }

    protected function notFound(string $what): \Illuminate\Http\JsonResponse
    {
        return response()->json(['detail' => "$what not found"], 404);
    }
}
