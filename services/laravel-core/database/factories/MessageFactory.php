<?php

namespace Database\Factories;

use App\Models\Message;
use App\Support\PublicId;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Message>
 */
class MessageFactory extends Factory
{
    protected $model = Message::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => PublicId::generate('message'),
            'direction' => 'OUT',
            'type' => 'text',
            'status' => 'QUEUED',
            'to_phone_e164' => '+15551234567',
            'to_jid' => '15551234567@s.whatsapp.net',
            'body_text' => $this->faker->sentence(),
            'payload' => ['type' => 'text'],
            'command_id' => (string) Str::ulid(),
            'correlation_id' => (string) Str::ulid(),
            'queued_at' => now(),
        ];
    }

    public function sent(): static
    {
        return $this->state(fn () => [
            'status' => 'SENT',
            'engine_message_id' => 'wamid.'.Str::random(24),
            'sent_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'status' => 'FAILED',
            'failure_class' => 'PRE_TRANSMISSION',
            'error_code' => 'DEPENDENCY_UNAVAILABLE',
            'error_message' => 'The gateway was unreachable.',
            'failed_at' => now(),
        ]);
    }

    public function unknown(): static
    {
        return $this->state(fn () => [
            'status' => 'UNKNOWN',
            'failure_class' => 'AMBIGUOUS',
            'error_code' => 'DISPATCH_OUTCOME_UNKNOWN',
            'error_message' => 'The dispatch outcome could not be established.',
        ]);
    }

    public function inbound(): static
    {
        return $this->state(fn () => [
            'direction' => 'IN',
            'status' => 'SENT',
            'to_phone_e164' => null,
            'to_jid' => null,
            'from_jid' => '15551234567@s.whatsapp.net',
            'engine_message_id' => 'wamid.'.Str::random(24),
            'sent_at' => now(),
        ]);
    }
}
