<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sanctum's table, adapted to UUID primary keys.
     *
     * The stock migration uses `$table->morphs('tokenable')`, which creates a
     * **bigint** `tokenable_id`. This platform keys `users` on a UUID, so the stock
     * shape fails at insert time with
     * `invalid input syntax for type bigint: "01a2…"` — a failure that only shows
     * up the first time a token is issued, i.e. at the first login.
     *
     * `uuidMorphs` is the correct call, and the composite index it creates is what
     * makes "all sessions for this user" cheap.
     *
     * The token id itself stays an auto-incrementing bigint: it is never exposed to
     * a client (the client holds the opaque token string), so it does not need the
     * non-guessability that drives `HasUuidV7` elsewhere.
     */
    public function up(): void
    {
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->uuidMorphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestampTz('last_used_at')->nullable();
            $table->timestampTz('expires_at')->nullable()->index();
            $table->timestampTz('created_at')->nullable();
            $table->timestampTz('updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
    }
};
