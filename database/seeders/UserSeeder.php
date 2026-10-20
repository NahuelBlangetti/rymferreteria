<?php

namespace Database\Seeders;

use App\Support\InitialPassword;
use Illuminate\Database\Seeder;

/**
 * La contraseña inicial sale de SEED_USER_PASSWORD y no se vuelve a escribir si el usuario ya existe.
 */
class UserSeeder extends Seeder
{
    public function run(): void
    {
        InitialPassword::upsert('admin@rymferreteria.com', [
            'name' => 'Administrador',
            'email_verified_at' => now(),
        ]);
    }
}
