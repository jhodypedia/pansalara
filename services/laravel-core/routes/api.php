<?php

use App\Http\Controllers\Auth\AccountController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Campaigns\CampaignController;
use App\Http\Controllers\Contacts\ContactController;
use App\Http\Controllers\Contacts\ContactImportController;
use App\Http\Controllers\Devices\DeviceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Internal\InternalCampaignController;
use App\Http\Controllers\Internal\InternalMessagingController;
use App\Http\Controllers\Messages\MessageController;
use App\Http\Controllers\NavigationController;
use App\Http\Controllers\Platform\PlatformController;
use App\Http\Middleware\EstablishTenantContext;
use App\Http\Middleware\ResolveAccountContext;
use App\Http\Middleware\VerifyInternalSignature;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes (v1)
|--------------------------------------------------------------------------
|
| Every route here is versioned. The health surfaces are unauthenticated by
| design: an orchestrator must be able to probe a service before it has any
| credentials, and they expose nothing but status.
|
| Authentication uses Sanctum bearer tokens. There are two authenticated scopes,
| and the split is deliberate:
|
|   `account`  — the user's own profile, sessions, 2FA. Needs a signed-in user,
|                not a workspace. A newly invited user, or a platform operator
|                with no workspace of their own, still needs these.
|
|   `tenant`   — everything that touches workspace data. Requires an ACTIVE
|                membership, and derives the tenant from it. It never takes a
|                tenant id from the request body.
|
*/

Route::prefix('v1')->group(function (): void {
    /*
    | Unauthenticated.
    */
    Route::get('/health', [HealthController::class, 'live'])->name('api.v1.health');
    Route::get('/ready', [HealthController::class, 'ready'])->name('api.v1.ready');
    Route::get('/version', [HealthController::class, 'version'])->name('api.v1.version');

    Route::prefix('auth')->name('api.v1.auth.')->group(function (): void {
        Route::post('/register', [AuthController::class, 'register'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->name('login');

        Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLink'])
            ->name('forgot-password');
        Route::post('/reset-password', [PasswordResetController::class, 'reset'])
            ->name('reset-password');

        // Signed URL: the signature is the credential, so no session is required.
        // That is what lets a user verify from a phone after registering on a
        // laptop.
        Route::get('/verify-email/{id}/{hash}', [PasswordResetController::class, 'verify'])
            ->middleware('signed')
            ->name('verify-email');
    });

    /**
     * The one route a challenge token may reach.
     *
     * It requires `two-factor-challenge` rather than `session`, so neither token
     * kind can be used where the other belongs.
     */
    Route::middleware(['auth:sanctum', 'abilities:two-factor-challenge'])
        ->post('/auth/two-factor-challenge', [AuthController::class, 'twoFactorChallenge'])
        ->name('api.v1.auth.two-factor-challenge');

    /**
     * Account-scoped. A signed-in user, no workspace required.
     *
     * `abilities:session` is what keeps the two token kinds apart. A session token
     * carries `session`; the short-lived token issued between password and TOTP
     * carries only `two-factor-challenge`. Requiring the ability here means a
     * challenge token cannot be used as a session even if a route is added later
     * without thinking about it.
     */
    Route::middleware(['auth:sanctum', 'abilities:session', ResolveAccountContext::class])->group(function (): void {
        Route::prefix('auth')->name('api.v1.auth.')->group(function (): void {
            Route::post('/email/verify/resend', [PasswordResetController::class, 'resendVerification'])
                ->name('verify-email.resend');

            Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
            Route::get('/me', [AuthController::class, 'me'])->name('me');

            Route::post('/password', [AccountController::class, 'changePassword'])
                ->name('password.change');

            Route::get('/sessions', [AccountController::class, 'sessions'])->name('sessions.index');
            Route::delete('/sessions/{sessionId}', [AccountController::class, 'revokeSession'])
                ->name('sessions.revoke');

            Route::get('/login-history', [AccountController::class, 'loginHistory'])
                ->name('login-history');

            Route::post('/two-factor/enable', [AccountController::class, 'beginTwoFactor'])
                ->name('two-factor.begin');
            Route::post('/two-factor/confirm', [AccountController::class, 'confirmTwoFactor'])
                ->name('two-factor.confirm');
            Route::delete('/two-factor', [AccountController::class, 'disableTwoFactor'])
                ->name('two-factor.disable');
            Route::post('/two-factor/recovery-codes', [AccountController::class, 'regenerateRecoveryCodes'])
                ->name('two-factor.recovery-codes');

            Route::delete('/account', [AccountController::class, 'deleteAccount'])
                ->name('account.delete');
        });

        /*
        | Platform administration. Guarded by platform permissions, a vocabulary
        | disjoint from tenant permissions, and deliberately outside the tenant
        | scope: a platform operator acts *on* tenants, not *as* one. Every read
        | here raises the audited RLS bypass and writes an audit row.
        */
        Route::prefix('platform')->name('api.v1.platform.')->group(function (): void {
            Route::get('/tenants', [PlatformController::class, 'tenants'])
                ->middleware('platform.permission:platform.tenant.view')
                ->name('tenants.index');

            Route::get('/audit-logs', [PlatformController::class, 'auditLogs'])
                ->middleware('platform.permission:platform.audit.view')
                ->name('audit-logs.index');

            Route::get('/system-status', [PlatformController::class, 'systemStatus'])
                ->middleware('platform.permission:platform.monitor')
                ->name('system-status');
        });
    });

    /*
    | Tenant-scoped. Everything below requires an ACTIVE membership, and the
    | tenant is derived from it.
    |
    | The session ability is required here too: without it the 2FA challenge
    | token would reach workspace data, which is precisely the bypass the second
    | factor exists to prevent.
    */
    Route::middleware(['auth:sanctum', 'abilities:session', EstablishTenantContext::class])->group(function (): void {
        // The permission-aware navigation payload the dashboard renders its
        // sidebar from. It reports what the caller may do, so a hidden menu item
        // and a blocked request can never disagree.
        Route::get('/navigation', [NavigationController::class, 'show'])->name('api.v1.navigation');

        /*
        | Devices.
        |
        | Every route is tenant-scoped and additionally gated by a permission, so
        | a role that may view devices cannot also connect or reset one. The device
        | is resolved through the tenant scope: an id from another workspace
        | resolves to 404, never to someone else's phone.
        */
        Route::prefix('devices')->name('api.v1.devices.')->group(function (): void {
            Route::get('/', [DeviceController::class, 'index'])
                ->middleware('permission:device.view')
                ->name('index');

            Route::post('/', [DeviceController::class, 'store'])
                ->middleware('permission:device.create')
                ->name('store');

            Route::get('/{device}', [DeviceController::class, 'show'])
                ->middleware('permission:device.view')
                ->name('show');

            Route::patch('/{device}', [DeviceController::class, 'update'])
                ->middleware('permission:device.update')
                ->name('update');

            Route::delete('/{device}', [DeviceController::class, 'destroy'])
                ->middleware('permission:device.delete')
                ->name('destroy');

            Route::post('/{device}/connect', [DeviceController::class, 'connect'])
                ->middleware('permission:device.connect')
                ->name('connect');

            Route::post('/{device}/disconnect', [DeviceController::class, 'disconnect'])
                ->middleware('permission:device.disconnect')
                ->name('disconnect');

            // The destructive one: it discards credentials and forces a re-pair.
            // Guarded by the permission *and* a typed confirmation phrase.
            Route::post('/{device}/reset-session', [DeviceController::class, 'resetSession'])
                ->middleware('permission:device.reset_session')
                ->name('reset-session');

            Route::get('/{device}/connections', [DeviceController::class, 'connections'])
                ->middleware('permission:device.logs.view')
                ->name('connections');

            Route::get('/{device}/events', [DeviceController::class, 'events'])
                ->middleware('permission:device.logs.view')
                ->name('events');

            Route::get('/{device}/observations', [DeviceController::class, 'observations'])
                ->middleware('permission:device.logs.view')
                ->name('observations');
        });

        /*
        | Messages.
        |
        | Sends answer `202` — accepted and queued — never `200`. The platform does
        | not know yet whether WhatsApp took the message, and a response that says
        | "sent" would be claiming something it has not observed.
        |
        | `message.send` gates every send endpoint; `message.view` gates the log.
        | Retry needs `message.retry` on top of `message.send`, because pushing a
        | failed message back onto the queue is a distinct action a reviewer may
        | want restricted.
        */
        Route::prefix('messages')->name('api.v1.messages.')->group(function (): void {
            Route::get('/', [MessageController::class, 'index'])
                ->middleware('permission:message.view')
                ->name('index');

            Route::get('/capabilities', [MessageController::class, 'capabilities'])
                ->middleware('permission:message.view')
                ->name('capabilities');

            Route::post('/send-text', [MessageController::class, 'sendText'])
                ->middleware('permission:message.send')
                ->name('send-text');

            Route::post('/send-image', [MessageController::class, 'sendImage'])
                ->middleware('permission:message.send')
                ->name('send-image');

            Route::post('/send-video', [MessageController::class, 'sendVideo'])
                ->middleware('permission:message.send')
                ->name('send-video');

            Route::post('/send-document', [MessageController::class, 'sendDocument'])
                ->middleware('permission:message.send')
                ->name('send-document');

            Route::post('/send-location', [MessageController::class, 'sendLocation'])
                ->middleware('permission:message.send')
                ->name('send-location');

            Route::get('/{message}', [MessageController::class, 'show'])
                ->middleware('permission:message.view')
                ->name('show');

            Route::post('/{message}/retry', [MessageController::class, 'retry'])
                ->middleware(['permission:message.send', 'permission:message.retry'])
                ->name('retry');
        });

        /*
        | Campaigns.
        |
        | The lifecycle verbs are separate routes rather than a status field on
        | `PATCH /campaigns/{id}`. A pause has different semantics from a cancel
        | (in-flight attempts finish in both cases, but cancel settles the
        | remaining recipients), and collapsing them into a status assignment
        | would let a caller make a transition the lifecycle refuses.
        */
        Route::prefix('campaigns')->name('api.v1.campaigns.')->group(function (): void {
            Route::get('/', [CampaignController::class, 'index'])
                ->middleware('permission:campaign.view')
                ->name('index');

            Route::post('/', [CampaignController::class, 'store'])
                ->middleware('permission:campaign.create')
                ->name('store');

            Route::get('/{campaign}', [CampaignController::class, 'show'])
                ->middleware('permission:campaign.view')
                ->name('show');

            Route::put('/{campaign}', [CampaignController::class, 'update'])
                ->middleware('permission:campaign.update')
                ->name('update');

            Route::delete('/{campaign}', [CampaignController::class, 'destroy'])
                ->middleware('permission:campaign.delete')
                ->name('destroy');

            Route::post('/{campaign}/archive', [CampaignController::class, 'archive'])
                ->middleware('permission:campaign.update')
                ->name('archive');

            Route::post('/{campaign}/duplicate', [CampaignController::class, 'duplicate'])
                ->middleware('permission:campaign.create')
                ->name('duplicate');

            // Preview is a read: it counts an audience and estimates a duration
            // without writing anything, so it needs `campaign.view` only.
            Route::post('/{campaign}/preview', [CampaignController::class, 'preview'])
                ->middleware('permission:campaign.view')
                ->name('preview');

            Route::post('/{campaign}/start', [CampaignController::class, 'start'])
                ->middleware('permission:campaign.start')
                ->name('start');

            Route::post('/{campaign}/pause', [CampaignController::class, 'pause'])
                ->middleware('permission:campaign.pause')
                ->name('pause');

            Route::post('/{campaign}/resume', [CampaignController::class, 'resume'])
                ->middleware('permission:campaign.start')
                ->name('resume');

            Route::post('/{campaign}/cancel', [CampaignController::class, 'cancel'])
                ->middleware('permission:campaign.cancel')
                ->name('cancel');

            Route::get('/{campaign}/recipients', [CampaignController::class, 'recipients'])
                ->middleware('permission:campaign.view')
                ->name('recipients');

            // The recipient log is customer data leaving the platform, so it is
            // gated on `contact.export` rather than `campaign.view` — viewing a
            // campaign's progress is not the same permission as extracting the
            // phone numbers it was sent to.
            Route::get('/{campaign}/recipients/export', [CampaignController::class, 'exportRecipients'])
                ->middleware('permission:contact.export')
                ->name('recipients.export');

            Route::get('/{campaign}/statistics', [CampaignController::class, 'statistics'])
                ->middleware('permission:campaign.view')
                ->name('statistics');

            Route::get('/{campaign}/events', [CampaignController::class, 'events'])
                ->middleware('permission:campaign.view')
                ->name('events');
        });

        /*
        | Contacts and audience imports.
        |
        | `contact.import` is separate from `contact.create` on purpose: an import
        | writes thousands of rows and can overwrite a workspace's audience, which
        | is a different risk from adding one contact by hand.
        */
        Route::prefix('contacts')->name('api.v1.contacts.')->group(function (): void {
            Route::get('/', [ContactController::class, 'index'])
                ->middleware('permission:contact.view')
                ->name('index');

            Route::get('/export', [ContactController::class, 'export'])
                ->middleware('permission:contact.export')
                ->name('export');

            Route::get('/imports', [ContactImportController::class, 'index'])
                ->middleware('permission:contact.view')
                ->name('imports.index');

            Route::post('/imports', [ContactImportController::class, 'store'])
                ->middleware('permission:contact.import')
                ->name('imports.store');

            Route::get('/imports/template', [ContactImportController::class, 'template'])
                ->middleware('permission:contact.view')
                ->name('imports.template');

            Route::get('/imports/{import}', [ContactImportController::class, 'show'])
                ->middleware('permission:contact.view')
                ->name('imports.show');

            Route::post('/imports/{import}/run', [ContactImportController::class, 'run'])
                ->middleware('permission:contact.import')
                ->name('imports.run');

            Route::get('/imports/{import}/rejections', [ContactImportController::class, 'rejections'])
                ->middleware('permission:contact.view')
                ->name('imports.rejections');

            Route::delete('/imports/{import}', [ContactImportController::class, 'destroy'])
                ->middleware('permission:contact.import')
                ->name('imports.destroy');

            Route::get('/{contact}', [ContactController::class, 'show'])
                ->middleware('permission:contact.view')
                ->name('show');
        });
    });
});

/*
| Internal service surface.
|
| Called by the Rust gateway and the events service, never by a client. The
| signature is the credential; there is no user token and no tenant header.
|
| Deliberately outside the `v1` prefix: this is not part of the public contract,
| and versioning it alongside the customer API would suggest a client may depend
| on it. The `v1` here versions the internal protocol between our own services.
*/
Route::prefix('internal/v1')->name('internal.')->group(function (): void {
    Route::middleware(VerifyInternalSignature::class)->group(function (): void {
        Route::post('/messages/inbound', [InternalMessagingController::class, 'inbound'])
            ->name('messages.inbound');

        Route::post('/messages/status', [InternalMessagingController::class, 'status'])
            ->name('messages.status');

        // Campaign dispatch. The scheduler has already claimed the recipient and
        // recorded the attempt; this creates the message and pushes it through the
        // same transmission path a single send uses.
        Route::post('/campaigns/dispatch', [InternalCampaignController::class, 'dispatch'])
            ->name('campaigns.dispatch');
    });
});
