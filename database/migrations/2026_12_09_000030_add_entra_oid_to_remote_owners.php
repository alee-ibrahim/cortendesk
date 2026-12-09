<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service remote: owners are matched by Entra object ID, not by email
 * (docs/self-service-remote.md). The same person signs in with their mail in
 * Cloudflare Access and may have been added by UPN in the console.
 *
 * device_remote_owners gains entra_oid (the key) and upn / mail /
 * display_name (labels only). self_service_sessions gains entra_oid.
 * Existing owners keep their email and get no object ID here (no directory
 * access at migrate time): they grant nothing until IT sets the object ID
 * (pick the person again in the console, or set entra_oid at deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('device_remote_owners', function (Blueprint $table) {
            $table->char('entra_oid', 36)->nullable()->after('device_id');
            $table->string('upn', 254)->nullable()->after('email');
            $table->string('mail', 254)->nullable()->after('upn');
            $table->string('display_name', 255)->nullable()->after('mail');
            $table->timestamp('resolved_at')->nullable()->after('display_name');
            $table->index('entra_oid');
            $table->unique(['device_id', 'entra_oid']);
        });

        Schema::table('self_service_sessions', function (Blueprint $table) {
            $table->char('entra_oid', 36)->nullable()->after('email');
            $table->index(['entra_oid', 'device_id']);
        });

    }

    public function down(): void
    {
        Schema::table('self_service_sessions', function (Blueprint $table) {
            $table->dropIndex(['entra_oid', 'device_id']);
            $table->dropColumn('entra_oid');
        });

        Schema::table('device_remote_owners', function (Blueprint $table) {
            $table->dropUnique(['device_id', 'entra_oid']);
            $table->dropIndex(['entra_oid']);
            $table->dropColumn(['entra_oid', 'upn', 'mail', 'display_name', 'resolved_at']);
        });
    }
};
