<?php

namespace Database\Factories;

use App\Models\WhatsAppDevice;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WhatsAppDevice>
 */
class WhatsAppDeviceFactory extends Factory
{
    protected $model = WhatsAppDevice::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => PublicId::generate('device'),
            'engine_device_key' => 'devkey_'.Str::lower(Str::random(40)),
            'name' => 'Device '.$this->faker->unique()->numerify('####'),
            'status' => 'CREATED',
            'auth_state' => 'NONE',
            'default_delay_ms' => 15000,
            'daily_quota' => 1000,
            'last_status_change_at' => now(),
            'metadata' => [],
        ];
    }

    public function connected(): static
    {
        return $this->state(fn () => [
            'status' => 'CONNECTED',
            'auth_state' => 'AUTHENTICATED',
            'phone_e164' => '+15551234567',
            'last_connected_at' => now()->subHour(),
        ]);
    }

    public function disconnected(): static
    {
        return $this->state(fn () => [
            'status' => 'DISCONNECTED',
            'auth_state' => 'AUTHENTICATED',
            'phone_e164' => '+15551234567',
            'last_connected_at' => now()->subHour(),
            'last_disconnected_at' => now(),
        ]);
    }

    public function loggedOut(): static
    {
        return $this->state(fn () => [
            'status' => 'LOGGED_OUT',
            'auth_state' => 'NONE',
            'last_disconnected_at' => now(),
        ]);
    }
}
