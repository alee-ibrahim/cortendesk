<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Self-service remote: a device may have several owners (docs/self-service-remote.md).
 *
 * device_remote_owners replaces devices.remote_owner_email. Every existing
 * owner moves across first, lowercased, then the column goes.
 * devices.remote_enabled stays per device.
 *
 * created_at has ->useCurrent() (MariaDB, see the share links migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_remote_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('email', 254);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['device_id', 'email']);
            $table->index('email');
        });

        if (Schema::hasColumn('devices', 'remote_owner_email')) {
            DB::table('devices')->whereNotNull('remote_owner_email')->orderBy('id')
                ->select(['id', 'remote_owner_email'])
                ->each(function ($row) {
                    $email = mb_strtolower(trim((string) $row->remote_owner_email));
                    if ($email !== '') {
                        DB::table('device_remote_owners')->insertOrIgnore([
                            'device_id' => $row->id,
                            'email' => $email,
                            'created_at' => now(),
                        ]);
                    }
                });

            Schema::table('devices', function (Blueprint $table) {
                $table->dropIndex(['remote_owner_email']);
                $table->dropColumn('remote_owner_email');
            });
        }
    }

    /** Back to one owner per device: the first one added is kept. */
    public function down(): void
    {
        Schema::table('devices', function (Blueprint $table) {
            $table->string('remote_owner_email', 254)->nullable()->index();
        });

        DB::table('device_remote_owners')->orderBy('id')->get(['device_id', 'email'])
            ->unique('device_id')
            ->each(fn ($row) => DB::table('devices')->where('id', $row->device_id)
                ->update(['remote_owner_email' => $row->email]));

        Schema::dropIfExists('device_remote_owners');
    }
};
