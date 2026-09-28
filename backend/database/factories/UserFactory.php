<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** @extends Factory<User> */
class UserFactory extends Factory
{
    protected static ?string $password;

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->userName().'@example.test',
            'password' => static::$password ??= Hash::make('password'),
            'role' => Role::Employee,
            'remember_token' => Str::random(10),
        ];
    }

    public function employee(): static
    {
        return $this->state(['role' => Role::Employee]);
    }

    public function procurement(): static
    {
        return $this->state(['role' => Role::Procurement]);
    }

    public function manager(): static
    {
        return $this->state(['role' => Role::Manager]);
    }
}
