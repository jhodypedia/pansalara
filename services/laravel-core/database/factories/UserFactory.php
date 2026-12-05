<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    protected $model = User::class;

    /**
     * The plaintext password used by the factory.
     *
     * Kept as a constant so a test can sign in with it. The model's mutator hashes
     * it, so this never reaches the database as plaintext.
     */
    public const PASSWORD = 'correct-horse-battery-staple-9';

    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password_hash' => self::PASSWORD,
            'status' => 'ACTIVE',
            'remember_token' => Str::random(10),
        ];
    }

    public function unverified(): static
    {
        return $this->state(fn () => ['email_verified_at' => null]);
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => 'SUSPENDED']);
    }

    public function withPassword(string $password): static
    {
        return $this->state(fn () => ['password_hash' => $password]);
    }
}
