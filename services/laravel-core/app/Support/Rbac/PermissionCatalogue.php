<?php

namespace App\Support\Rbac;

/**
 * The permission catalogue.
 *
 * One class owns three facts that must never drift apart:
 *
 *   1. every permission key the code checks,
 *   2. which group it appears under in the UI, and
 *   3. which of the five built-in tenant roles grant it.
 *
 * Why a static catalogue rather than rows edited at runtime: the code branches on
 * these keys, so a tenant inventing `device.teleport` would create a permission
 * nothing enforces. Tenants may compose *custom roles* out of this catalogue but
 * cannot add keys to it.
 *
 * The role matrix below is the normative statement of PROMPT.md §5. A test asserts
 * that every permission appears in the matrix for at least one role, and that no
 * role grants a key that is not in the catalogue, so the two cannot drift.
 */
final class PermissionCatalogue
{
    /**
     * Group labels, in navigation order.
     *
     * The dashboard builds its sidebar from this ordering, so it is part of the
     * product surface: reordering here reorders navigation.
     *
     * @var array<string, string>
     */
    public const GROUPS = [
        'dashboard' => 'Dashboard',
        'devices' => 'Devices',
        'messaging' => 'Messaging',
        'campaigns' => 'Campaigns',
        'contacts' => 'Contacts',
        'templates' => 'Templates',
        'inbox' => 'Inbox',
        'integrations' => 'Integrations',
        'analytics' => 'Analytics',
        'team' => 'Team',
        'billing' => 'Billing',
        'settings' => 'Settings',
        'audit' => 'Audit log',
        'platform' => 'Platform administration',
    ];

    /**
     * Every permission, grouped.
     *
     * `dashboard.view` is required by every tenant role: a role that cannot see
     * the shell cannot use anything else, so it is the baseline rather than a
     * special case in the middleware.
     *
     * @var array<string, list<string>>
     */
    public const PERMISSIONS = [
        'dashboard' => [
            'dashboard.view',
        ],
        'devices' => [
            'device.view',
            'device.create',
            'device.update',
            'device.delete',
            'device.connect',
            'device.disconnect',
            'device.reset_session',
            'device.logs.view',
        ],
        'messaging' => [
            'message.view',
            'message.send',
            'message.retry',
            'message.delete',
        ],
        'campaigns' => [
            'campaign.view',
            'campaign.create',
            'campaign.update',
            'campaign.delete',
            'campaign.start',
            'campaign.pause',
            'campaign.cancel',
            'campaign.retry',
        ],
        'contacts' => [
            'contact.view',
            'contact.create',
            'contact.update',
            'contact.delete',
            'contact.import',
            'contact.export',
            'contact.consent.manage',
        ],
        'templates' => [
            'template.view',
            'template.create',
            'template.update',
            'template.delete',
        ],
        'inbox' => [
            'conversation.view',
            'conversation.reply',
            'conversation.assign',
            'conversation.close',
        ],
        'integrations' => [
            'api_key.view',
            'api_key.create',
            'api_key.revoke',
            'api_log.view',
            'webhook.view',
            'webhook.create',
            'webhook.update',
            'webhook.delete',
        ],
        'analytics' => [
            'analytics.view',
            'analytics.export',
        ],
        'team' => [
            'team.view',
            'team.invite',
            'team.update_role',
            'team.remove',
        ],
        'billing' => [
            'billing.view',
            'billing.manage',
        ],
        'settings' => [
            'settings.view',
            'settings.update',
        ],
        'audit' => [
            'audit.view',
        ],
        'platform' => [
            // Platform permissions are never granted to a tenant role. They are
            // listed so the middleware and the admin UI share one vocabulary.
            'platform.tenant.view',
            'platform.tenant.manage',
            'platform.plan.manage',
            'platform.audit.view',
            'platform.monitor',
            'platform.support.inspect',
        ],
    ];

    /**
     * The five tenant roles from PROMPT.md §5, as permission sets.
     *
     * Deliberately exhaustive rather than pattern-based: a wildcard like
     * `device.*` would silently grant every device permission added later,
     * including a destructive one. Listing each key means adding a permission
     * requires an explicit decision about who gets it.
     *
     * @var array<string, list<string>>
     */
    public const ROLE_MATRIX = [
        // Full tenant access: billing, team, everything.
        'owner' => [
            'dashboard.view',
            'device.view', 'device.create', 'device.update', 'device.delete',
            'device.connect', 'device.disconnect', 'device.reset_session', 'device.logs.view',
            'message.view', 'message.send', 'message.retry', 'message.delete',
            'campaign.view', 'campaign.create', 'campaign.update', 'campaign.delete',
            'campaign.start', 'campaign.pause', 'campaign.cancel', 'campaign.retry',
            'contact.view', 'contact.create', 'contact.update', 'contact.delete',
            'contact.import', 'contact.export', 'contact.consent.manage',
            'template.view', 'template.create', 'template.update', 'template.delete',
            'conversation.view', 'conversation.reply', 'conversation.assign', 'conversation.close',
            'api_key.view', 'api_key.create', 'api_key.revoke', 'api_log.view',
            'webhook.view', 'webhook.create', 'webhook.update', 'webhook.delete',
            'analytics.view', 'analytics.export',
            'team.view', 'team.invite', 'team.update_role', 'team.remove',
            'billing.view', 'billing.manage',
            'settings.view', 'settings.update',
            'audit.view',
        ],

        // Everything operational, plus team permissions. No billing.
        'admin' => [
            'dashboard.view',
            'device.view', 'device.create', 'device.update', 'device.delete',
            'device.connect', 'device.disconnect', 'device.reset_session', 'device.logs.view',
            'message.view', 'message.send', 'message.retry', 'message.delete',
            'campaign.view', 'campaign.create', 'campaign.update', 'campaign.delete',
            'campaign.start', 'campaign.pause', 'campaign.cancel', 'campaign.retry',
            'contact.view', 'contact.create', 'contact.update', 'contact.delete',
            'contact.import', 'contact.export', 'contact.consent.manage',
            'template.view', 'template.create', 'template.update', 'template.delete',
            'conversation.view', 'conversation.reply', 'conversation.assign', 'conversation.close',
            'api_key.view', 'webhook.view', 'webhook.create', 'webhook.update', 'webhook.delete',
            'analytics.view', 'analytics.export',
            'team.view', 'team.invite', 'team.update_role', 'team.remove',
            'settings.view', 'settings.update',
            'audit.view',
        ],

        // API-first: keys, logs, webhooks. Cannot start a campaign.
        'developer' => [
            'dashboard.view',
            'device.view', 'device.logs.view',
            'message.view', 'message.send', 'message.retry',
            'campaign.view',
            'contact.view',
            'template.view',
            'api_key.view', 'api_key.create', 'api_key.revoke', 'api_log.view',
            'webhook.view', 'webhook.create', 'webhook.update', 'webhook.delete',
            'analytics.view',
            'settings.view',
        ],

        // Runs the work: devices, conversations, and campaigns when granted.
        'operator' => [
            'dashboard.view',
            'device.view', 'device.connect', 'device.disconnect', 'device.logs.view',
            'message.view', 'message.send', 'message.retry',
            'campaign.view', 'campaign.start', 'campaign.pause', 'campaign.cancel', 'campaign.retry',
            'contact.view',
            'template.view',
            'conversation.view', 'conversation.reply', 'conversation.assign', 'conversation.close',
            'analytics.view',
        ],

        // Read-only, everywhere.
        'viewer' => [
            'dashboard.view',
            'device.view',
            'message.view',
            'campaign.view',
            'contact.view',
            'template.view',
            'conversation.view',
            'analytics.view',
        ],
    ];

    /**
     * Platform roles.
     *
     * `super_admin` gets the whole platform group plus `platform.audit.view`.
     * `platform_support` is deliberately narrower: support staff can look, but
     * cannot change plans or tenants, and cannot read customer secrets.
     *
     * @var array<string, list<string>>
     */
    public const PLATFORM_ROLE_MATRIX = [
        'super_admin' => [
            'platform.tenant.view', 'platform.tenant.manage',
            'platform.plan.manage', 'platform.audit.view',
            'platform.monitor', 'platform.support.inspect',
        ],
        'platform_support' => [
            'platform.tenant.view',
            'platform.monitor',
            'platform.support.inspect',
        ],
    ];

    /**
     * @return list<string> Every permission key, deduplicated, in catalogue order.
     */
    public static function allKeys(): array
    {
        $keys = [];
        foreach (self::PERMISSIONS as $group) {
            foreach ($group as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @return array<string, string> permission key => group name
     */
    public static function groupOf(): array
    {
        $map = [];
        foreach (self::PERMISSIONS as $group => $keys) {
            foreach ($keys as $key) {
                $map[$key] = $group;
            }
        }

        return $map;
    }

    /**
     * Permissions granted to a role key, or an empty list for an unknown role.
     *
     * @return list<string>
     */
    public static function forRole(string $roleKey): array
    {
        return self::ROLE_MATRIX[$roleKey] ?? self::PLATFORM_ROLE_MATRIX[$roleKey] ?? [];
    }

    /**
     * @return list<string>
     */
    public static function tenantRoleKeys(): array
    {
        return array_keys(self::ROLE_MATRIX);
    }

    /**
     * @return list<string>
     */
    public static function platformRoleKeys(): array
    {
        return array_keys(self::PLATFORM_ROLE_MATRIX);
    }
}
