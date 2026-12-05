<?php

namespace Database\Factories;

use App\Models\Contact;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Contact>
 */
class ContactFactory extends Factory
{
    protected $model = Contact::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // A real E.164 number, not the faker `phoneNumber()` default: the
            // suppression and consent checks key on the canonical form, and a
            // factory that produced `(555) 123-4567` would let a test pass while
            // the production path refused the number.
            'phone_e164' => '+1555'.str_pad((string) $this->faker->unique()->numberBetween(0, 9999999), 7, '0', STR_PAD_LEFT),
            'name' => $this->faker->name(),
            'first_name' => $this->faker->firstName(),
            'company' => $this->faker->company(),
            'email' => $this->faker->unique()->safeEmail(),
            'attributes' => [],
            'consent_status' => 'UNKNOWN',
        ];
    }

    public function optedIn(): static
    {
        return $this->state(fn () => ['consent_status' => 'OPTED_IN']);
    }

    public function optedOut(): static
    {
        return $this->state(fn () => ['consent_status' => 'OPTED_OUT']);
    }
}
