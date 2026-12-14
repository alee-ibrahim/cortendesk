<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service remote (docs/self-service-remote.md).
 *
 * devices.remote_owner_email: the person (by sign-in email, lowercase) who may
 * reach this device from /my. It is not a console account: staff never get
 * one. remote_enabled must also be on.
 *
 * self_service_sessions: one row per connect from /my, like a share link's
 * viewer session. Only a sha256 of the session key is stored.
 *
 * Every NOT NULL timestamp has ->useCurrent() (MariaDB, see the share links
 * migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('remote_owner_email', 254)->nullable()->index();
            $table->boolean('remote_enabled')->default(false);
        });

        Schema::create('self_service_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->string('key_hash', 64)->unique();
            $table->string('ip', 64)->nullable();
            $table->string('country', 8)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->timestamp('last_seen_at')->useCurrent();
            $table->timestamp('expires_at')->useCurrent();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 40)->nullable();
            $table->index(['email', 'device_id', 'ended_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_service_sessions');
        Schema::table('devices', function (Blueprint $table) {
            $table->dropIndex(['remote_owner_email']);
            $table->dropColumn(['remote_owner_email', 'remote_enabled']);
        });
    }
};
