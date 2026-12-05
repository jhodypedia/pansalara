<?php

namespace App\Support\Rbac;

use App\Support\Tenancy\Principal;

/**
 * Builds the permission-aware navigation payload.
 *
 * The dashboard renders its sidebar from this, not from a hardcoded list. That
 * eliminates the classic bug where a menu item is visible but the endpoint behind
 * it returns 403 — the visibility rule and the authorization rule are the same
 * permission key.
 *
 * A section whose permission the caller lacks is omitted entirely, and every
 * section's `items` are filtered the same way.
 */
final class NavigationBuilder
{
    /**
     * The dashboard structure.
     *
     * Each section names the permission that reveals it. Most sections need a
     * single `.view` permission; areas with a destructive action are revealed by
     * the view permission and their individual actions are separately gated by the
     * endpoint. Navigation answers "can you get there", the endpoint answers "can
     * you do it".
     *
     * `items` exist where a section has more than one page worth distinguishing.
     *
     * @var list<array{key: string, label: string, icon: string, permission: string, route: string, items?: list<array{key: string, label: string, permission: string, route: string}>}>
     */
    private const SECTIONS = [
        [
            'key' => 'overview',
            'label' => 'Overview',
            'icon' => 'gauge',
            'permission' => 'dashboard.view',
            'route' => '/dashboard',
        ],
        [
            'key' => 'devices',
            'label' => 'Devices',
            'icon' => 'smartphone',
            'permission' => 'device.view',
            'route' => '/devices',
            'items' => [
                ['key' => 'devices.list', 'label' => 'All devices', 'permission' => 'device.view', 'route' => '/devices'],
                ['key' => 'devices.logs', 'label' => 'Connection logs', 'permission' => 'device.logs.view', 'route' => '/devices/logs'],
            ],
        ],
        [
            'key' => 'campaigns',
            'label' => 'Campaigns',
            'icon' => 'megaphone',
            'permission' => 'campaign.view',
            'route' => '/campaigns',
        ],
        [
            'key' => 'contacts',
            'label' => 'Contacts',
            'icon' => 'users',
            'permission' => 'contact.view',
            'route' => '/contacts',
        ],
        [
            'key' => 'templates',
            'label' => 'Templates',
            'icon' => 'file-text',
            'permission' => 'template.view',
            'route' => '/templates',
        ],
        [
            'key' => 'inbox',
            'label' => 'Inbox',
            'icon' => 'inbox',
            'permission' => 'conversation.view',
            'route' => '/inbox',
        ],
        [
            'key' => 'analytics',
            'label' => 'Analytics',
            'icon' => 'chart',
            'permission' => 'analytics.view',
            'route' => '/analytics',
        ],
        [
            'key' => 'integrations',
            'label' => 'Developers',
            'icon' => 'terminal',
            'permission' => 'api_key.view',
            'route' => '/developers',
            'items' => [
                ['key' => 'integrations.api-keys', 'label' => 'API keys', 'permission' => 'api_key.view', 'route' => '/developers/api-keys'],
                ['key' => 'integrations.webhooks', 'label' => 'Webhooks', 'permission' => 'webhook.view', 'route' => '/developers/webhooks'],
                ['key' => 'integrations.api-logs', 'label' => 'API logs', 'permission' => 'api_log.view', 'route' => '/developers/logs'],
            ],
        ],
        [
            'key' => 'team',
            'label' => 'Team',
            'icon' => 'shield',
            'permission' => 'team.view',
            'route' => '/team',
        ],
        [
            'key' => 'billing',
            'label' => 'Billing',
            'icon' => 'credit-card',
            'permission' => 'billing.view',
            'route' => '/billing',
        ],
        [
            'key' => 'audit',
            'label' => 'Audit log',
            'icon' => 'history',
            'permission' => 'audit.view',
            'route' => '/audit',
        ],
        [
            'key' => 'settings',
            'label' => 'Settings',
            'icon' => 'settings',
            'permission' => 'settings.view',
            'route' => '/settings',
        ],
    ];

    /**
     * Platform sections, rendered only for platform staff.
     *
     * @var list<array{key: string, label: string, icon: string, permission: string, route: string}>
     */
    private const PLATFORM_SECTIONS = [
        ['key' => 'platform.tenants', 'label' => 'Tenants', 'icon' => 'building', 'permission' => 'platform.tenant.view', 'route' => '/admin/tenants'],
        ['key' => 'platform.audit', 'label' => 'Platform audit', 'icon' => 'history', 'permission' => 'platform.audit.view', 'route' => '/admin/audit'],
        ['key' => 'platform.monitor', 'label' => 'System monitor', 'icon' => 'activity', 'permission' => 'platform.monitor', 'route' => '/admin/monitor'],
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(Principal $principal): array
    {
        $sections = [];

        foreach (self::SECTIONS as $section) {
            if (! $principal->can($section['permission'])) {
                continue;
            }

            $items = [];

            foreach ($section['items'] ?? [] as $item) {
                if ($principal->can($item['permission'])) {
                    $items[] = [
                        'key' => $item['key'],
                        'label' => $item['label'],
                        'route' => $item['route'],
                    ];
                }
            }

            $entry = [
                'key' => $section['key'],
                'label' => $section['label'],
                'icon' => $section['icon'],
                'route' => $section['route'],
            ];

            if ($items !== []) {
                $entry['items'] = $items;
            }

            $sections[] = $entry;
        }

        $platformSections = [];
        foreach (self::PLATFORM_SECTIONS as $section) {
            if ($principal->canPlatform($section['permission'])) {
                $platformSections[] = [
                    'key' => $section['key'],
                    'label' => $section['label'],
                    'icon' => $section['icon'],
                    'route' => $section['route'],
                ];
            }
        }

        return [
            'sections' => $sections,
            'platform_sections' => $platformSections,
            'role' => $principal->roles[0] ?? null,
            'roles' => $principal->roles,
            'is_platform_staff' => $principal->isPlatformStaff(),
        ];
    }

    /**
     * The permission groups, for a role editor.
     *
     * @return array<string, list<string>>
     */
    public function permissionGroups(): array
    {
        return PermissionCatalogue::PERMISSIONS;
    }
}
