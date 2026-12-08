<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time `state` values of the OAuth connect flow (Connections\OAuth\OAuthStates): hashes only, bound to the
 * connection, the manager, the redirect URI and the client, with the PKCE verifier and a client registered for the
 * connect (kept until its callback succeeds) encrypted. Re-runnable; down() drops it, as the rows live ten minutes.
 */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('afina_oauth_states')) {
            return;
        }

        Schema::create('afina_oauth_states', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->char('state_hash', 64)->unique();
            $table->string('connection_id', 64);
            $table->unsignedInteger('user_id');
            $table->char('redirect_hash', 64);
            $table->char('client_hash', 16);
            $table->text('verifier')->nullable();
            $table->text('pending_client')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['connection_id', 'id']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('afina_oauth_states');
    }
};
