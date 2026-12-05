<?php

/*
|--------------------------------------------------------------------------
| Elena platform configuration
|--------------------------------------------------------------------------
|
| Values that are specific to this application (not framework defaults).
| Everything here is read from the environment with an explicit default so a
| missing variable never silently changes behaviour.
|
*/

return [

    /*
    | The public prefix for resource ids (msg_, cmp_, dev_, …). Internal UUIDs
    | never leave the platform; these prefixed ids are what customers see.
    */
    'public_id_prefix' => [
        'tenant' => 'ten_',
        'device' => 'dev_',
        'message' => 'msg_',
        'campaign' => 'cmp_',
        'contact' => 'con_',
        'contact_import' => 'imp_',
        'api_key' => 'key_',
        'webhook' => 'whk_',
    ],

    /*
    | Public URLs the *emails* link to. Separate from the API base: a password
    | reset link must land on a page a person can type into, not on a JSON
    | endpoint.
    */
    'frontend' => [
        'dashboard_url' => env('DASHBOARD_URL', 'http://localhost:3000'),
    ],

    /*
    | Internal service endpoints. Laravel never talks to WhatsApp directly; it
    | calls the Rust gateway, which calls the Node engine.
    */
    'services' => [
        'gateway' => [
            'url' => env('GATEWAY_URL', 'http://rust-gateway:7200'),
            'key_id' => env('GATEWAY_KEY_ID', 'dev'),
            'key_secret' => env('GATEWAY_KEY_SECRET', 'dev-secret'),
            'timeout_ms' => (int) env('GATEWAY_TIMEOUT_MS', 5000),
        ],
        'engine' => [
            'url' => env('ENGINE_URL', 'http://whatsapp-engine:7100'),
            'key_id' => env('ENGINE_KEY_ID', 'dev'),
            'key_secret' => env('ENGINE_KEY_SECRET', 'dev-secret'),
            'timeout_ms' => (int) env('ENGINE_TIMEOUT_MS', 30000),
        ],
    ],

    /*
    | Authentication of internal callers. The previous secret is accepted during
    | a rotation window so a rolling deploy does not drop signed requests.
    */
    'internal_auth' => [
        'keys' => array_filter([
            env('ELENA_INTERNAL_KEY_ID', 'dev') => env('ELENA_INTERNAL_KEY_SECRET', 'dev-secret'),
            env('ELENA_INTERNAL_KEY_ID_PREVIOUS', '') => env('ELENA_INTERNAL_KEY_SECRET_PREVIOUS', ''),
        ], static fn ($secret, $id) => $id !== '' && $secret !== '', ARRAY_FILTER_USE_BOTH),
        'replay_window_ms' => (int) env('ELENA_INTERNAL_REPLAY_WINDOW_MS', 300000),
    ],

    /*
    | Tenant isolation. `enforce_rls` turns on the Postgres session variable that
    | every row-level-security policy reads. It must stay on in every environment;
    | the flag exists so a migration can run with it disabled deliberately.
    */
    'tenancy' => [
        // RLS is the third isolation layer. Disable only for a database that
        // cannot carry the policies (see TenantSession for what changes).
        'enforce_rls' => (bool) env('ELENA_ENFORCE_RLS', true),
    ],

    /*
    | Device defaults applied when a tenant does not override them.
    */
    'devices' => [
        'default_delay_ms' => (int) env('ELENA_DEFAULT_DELAY_MS', 15000),
        'default_daily_quota' => (int) env('ELENA_DEFAULT_DAILY_QUOTA', 1000),
    ],

    /*
    | Messaging. `media_disk` names a Laravel filesystem disk: `local` in
    | development, `s3` in production. Media is content-addressed, so switching
    | disks does not change object keys.
    */
    'messaging' => [
        'media_disk' => env('ELENA_MEDIA_DISK', 'local'),

        /*
        | Reconciler deadlines, in seconds.
        |
        | `accept_deadline_seconds` is how long an attempt may sit in
        | DISPATCHING before the platform concludes it will never learn what
        | happened. It must be comfortably longer than the gateway's own
        | timeout to the engine, or the reconciler would race a call that is
        | simply slow rather than lost.
        |
        | `outcome_deadline_seconds` is how long a DISPATCHED attempt waits for
        | a status event before it is called ambiguous.
        */
        'accept_deadline_seconds' => (int) env('ELENA_ACCEPT_DEADLINE_SECONDS', 120),
        'outcome_deadline_seconds' => (int) env('ELENA_OUTCOME_DEADLINE_SECONDS', 120),
    ],

    /*
    | Campaign scheduling floors. These mirror packages/shared-types so the API
    | and the scheduler enforce the same bounds.
    */
    'scheduling' => [
        'min_delay_ms' => 250,
        'max_delay_ms' => 86400000,
        'default_max_attempts' => 3,
        'max_max_attempts' => 10,
    ],

];
