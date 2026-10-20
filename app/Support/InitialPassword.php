<?php

namespace App\Support;

use App\Models\User;
use RuntimeException;

/**
 * Alta inicial sin dejar una contraseña escrita en el repositorio.
 * Si el usuario ya existe, no se le pisa la clave.
 */
final class InitialPassword
{
    public static function upsert(string $email, array $attributes): User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user) {
            $user->fill($attributes);
            $user->save();

            return $user;
        }

        return User::query()->create($attributes + [
            'email' => $email,
            'password' => self::fromEnvironment($email),
        ]);
    }

    public static function fromEnvironment(string $email): string
    {
        $password = env('SEED_USER_PASSWORD');

        if (! is_string($password) || strlen($password) < 12) {
            throw new RuntimeException(
                "Para crear {$email} definí SEED_USER_PASSWORD con al menos 12 caracteres. El repositorio no guarda una contraseña inicial."
            );
        }

        return $password;
    }
}
