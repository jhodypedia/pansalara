<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The plan catalogue.
 *
 * Limits are the product's own numbers, and they are what device, message, and
 * campaign quotas read. A limit of `-1` means unlimited; every other value is a
 * hard ceiling. The distinction is explicit rather than "0 means unlimited",
 * which is the ambiguity that makes quota bugs.
 *
 * Prices are strings so no float rounding can occur on the way into a
 * `numeric(12,2)` column.
 */
final class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'key' => 'free',
                'name' => 'Free',
                'price_monthly' => '0.00',
                'price_annual' => '0.00',
                'sort_order' => 10,
                'limits' => [
                    'devices' => 1,
                    'messages_month' => 1000,
                    'campaigns' => 2,
                    'team_members' => 2,
                    'webhooks' => 1,
                    'api_rpm' => 60,
                    'storage_bytes' => 268435456, // 256 MiB
                ],
                'features' => [],
            ],
            [
                'key' => 'starter',
                'name' => 'Starter',
                'price_monthly' => '29.00',
                'price_annual' => '290.00',
                'sort_order' => 20,
                'limits' => [
                    'devices' => 3,
                    'messages_month' => 25000,
                    'campaigns' => 20,
                    'team_members' => 5,
                    'webhooks' => 3,
                    'api_rpm' => 300,
                    'storage_bytes' => 2147483648, // 2 GiB
                ],
                'features' => ['campaign_scheduling'],
            ],
            [
                'key' => 'professional',
                'name' => 'Professional',
                'price_monthly' => '99.00',
                'price_annual' => '990.00',
                'sort_order' => 30,
                'limits' => [
                    'devices' => 10,
                    'messages_month' => 150000,
                    'campaigns' => 100,
                    'team_members' => 15,
                    'webhooks' => 10,
                    'api_rpm' => 1200,
                    'storage_bytes' => 21474836480, // 20 GiB
                ],
                'features' => ['campaign_scheduling', 'priority_support', 'custom_roles'],
            ],
            [
                'key' => 'business',
                'name' => 'Business',
                'price_monthly' => '299.00',
                'price_annual' => '2990.00',
                'sort_order' => 40,
                'limits' => [
                    'devices' => 40,
                    'messages_month' => 750000,
                    'campaigns' => -1,
                    'team_members' => 50,
                    'webhooks' => 25,
                    'api_rpm' => 6000,
                    'storage_bytes' => 107374182400, // 100 GiB
                ],
                'features' => ['campaign_scheduling', 'priority_support', 'custom_roles', 'audit_export'],
            ],
            [
                'key' => 'enterprise',
                'name' => 'Enterprise',
                'price_monthly' => '0.00',
                'price_annual' => '0.00',
                'sort_order' => 50,
                // Enterprise is quoted per customer; the row exists so a
                // subscription can reference it. The limits below are the floor
                // the sales process may raise, never lower.
                'limits' => [
                    'devices' => -1,
                    'messages_month' => -1,
                    'campaigns' => -1,
                    'team_members' => -1,
                    'webhooks' => -1,
                    'api_rpm' => 30000,
                    'storage_bytes' => -1,
                ],
                'features' => [
                    'campaign_scheduling', 'priority_support', 'custom_roles',
                    'audit_export', 'sso', 'dedicated_infrastructure',
                ],
            ],
        ];

        foreach ($plans as $plan) {
            Plan::query()->updateOrCreate(
                ['key' => $plan['key']],
                [
                    'id' => Plan::query()->where('key', $plan['key'])->value('id') ?? (string) Str::uuid7(),
                    'name' => $plan['name'],
                    'price_monthly' => $plan['price_monthly'],
                    'price_annual' => $plan['price_annual'],
                    'currency' => 'USD',
                    'limits' => $plan['limits'],
                    'features' => $plan['features'],
                    'is_public' => $plan['key'] !== 'enterprise',
                    'sort_order' => $plan['sort_order'],
                ],
            );
        }
    }
}
