<?php

/*
|--------------------------------------------------------------------------
| Hashing
|--------------------------------------------------------------------------
|
| Passwords are stored with Argon2id (PROMPT.md §4). The platform never falls
| back to bcrypt for new hashes, so the algorithm is set explicitly rather than
| left to the framework default.
|
| The cost parameters are the OWASP-recommended minimums for Argon2id
| (19 MiB memory, 2 iterations, 1 lane) rounded up, and they are overridable per
| environment so a small container can be tuned without a code change.
|
| `verify: true` lets Laravel transparently upgrade an older digest on a
| successful login, which is how a cost increase rolls out without forcing a
| password reset.
|
*/

return [

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', true),
        'limit' => env('BCRYPT_LIMIT', null),
    ],

    'argon' => [
        // 64 MiB / 4 iterations / 1 lane. Higher than the OWASP floor because
        // this is an interactive login, not a high-throughput endpoint.
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        'verify' => env('HASH_VERIFY', true),
    ],

    'rehash_on_login' => true,

];
