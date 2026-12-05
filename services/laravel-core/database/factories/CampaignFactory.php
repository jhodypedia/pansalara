<?php

namespace Database\Factories;

use App\Models\Campaign;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Campaign>
 */
class CampaignFactory extends Factory
{
    protected $model = Campaign::class;

    public function definition(): array
    {
        return [
            'name' => 'Campaign '.Str::upper(Str::random(6)),
            'description' => null,
            'tags' => [],
            'category' => null,
            'status' => 'DRAFT',
            'message_type' => 'text',
            'message_body' => ['text' => 'Hello {{first_name}}'],
            'audience_def' => ['type' => 'all_contacts'],
            'exclusion_def' => [],
            'max_attempts' => 3,
            'expires_at' => null,
        ];
    }

    public function scheduled(): static
    {
        return $this->state(fn (): array => ['status' => 'SCHEDULED']);
    }

    /**
     * A campaign that has been materialized and is running.
     *
     * Sets the status only. A test that needs runs, lanes and recipients must build
     * them, because a `RUNNING` campaign with no run is a state the lifecycle
     * cannot produce and asserting against it would prove nothing.
     */
    public function running(): static
    {
        return $this->state(fn (): array => ['status' => 'RUNNING']);
    }

    public function completed(): static
    {
        return $this->state(fn (): array => ['status' => 'COMPLETED']);
    }

    public function archived(): static
    {
        return $this->state(fn (): array => ['archived_at' => now()]);
    }
}
