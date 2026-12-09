<?php

use App\Services\RemoteOwners;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service remote: owners are matched by Entra object ID, not by email
 * (docs/self-service-remote.md). The same person signs in with their mail in
 * Cloudflare Access and may have been added by UPN in the console.
 *
 * device_remote_owners gains entra_oid (the key) and upn / mail /
 * display_name (labels only). self_service_sessions gains entra_oid.
 * Existing owners are resolved through Microsoft Graph now; when Graph cannot
 * answer, the row stays unresolved (it grants nothing) and
 * cortendesk:remote-owners:resolve (hourly) finishes the job.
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

        try {
            $result = RemoteOwners::resolvePending();
            Log::info('Self-service owners resolved to Entra object IDs', $result);
        } catch (\Throwable $e) {
            Log::warning('Self-service owners not resolved at migrate time; cortendesk:remote-owners:resolve will retry', [
                'error' => $e->getMessage(),
            ]);
        }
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
