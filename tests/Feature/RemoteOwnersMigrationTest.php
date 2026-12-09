<?php

use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * devices.remote_owner_email -> device_remote_owners (several owners per
 * device) -> owners by Entra object ID. The live install has owners set by
 * email: they must survive (object IDs are set at deploy).
 *
 * The migrations' DDL commits MySQL's open transaction, so RefreshDatabase
 * cannot roll this test back: it puts the schema back and deletes its own
 * rows itself.
 */

/** Both migrations back as they were, and this test's rows gone. */
function migRestore(object $m20, object $m30): void
{
    if (! Schema::hasTable('device_remote_owners')) {
        $m20->up();
    }
    if (! Schema::hasColumn('device_remote_owners', 'entra_oid')) {
        $m30->up();
    }
    DB::table('device_remote_owners')->delete();
    DB::table('devices')->whereIn('rustdesk_id', ['241105809', '241105810', '390304714'])->delete();
}

it('moves the existing owner into device_remote_owners and back', function () {
    $m20 = require database_path('migrations/2026_12_09_000020_add_device_remote_owners.php');
    $m30 = require database_path('migrations/2026_12_09_000030_add_entra_oid_to_remote_owners.php');

    try {
        $owned = Device::create(['rustdesk_id' => '241105809', 'uuid' => 'mig-1', 'hostname' => 'admin-meeras']);
        $owned->forceFill(['remote_enabled' => true])->save();
        $plain = Device::create(['rustdesk_id' => '241105810', 'uuid' => 'mig-2', 'hostname' => 'other']);
        DeviceRemoteOwner::create(['device_id' => $owned->id, 'email' => 'ahmed.meeras@majlis.gov.mv']);
        DeviceRemoteOwner::create(['device_id' => $owned->id, 'email' => 'zz.second@majlis.gov.mv']);

        // Down: one owner per device again, the first one added kept.
        $m30->down();
        $m20->down();
        expect(Schema::hasTable('device_remote_owners'))->toBeFalse()
            ->and(DB::table('devices')->where('id', $owned->id)->value('remote_owner_email'))->toBe('ahmed.meeras@majlis.gov.mv')
            ->and(DB::table('devices')->where('id', $plain->id)->value('remote_owner_email'))->toBeNull();

        // The live state before 1.24.0-selfservice.3, written by hand with stray case and spaces.
        DB::table('devices')->where('id', $owned->id)->update(['remote_owner_email' => ' Ahmed.Meeras@Majlis.gov.mv ']);

        $m20->up();
        expect(Schema::hasColumn('devices', 'remote_owner_email'))->toBeFalse()
            ->and(DeviceRemoteOwner::query()->get(['device_id', 'email'])->map->only(['device_id', 'email'])->all())
            ->toBe([['device_id' => $owned->id, 'email' => 'ahmed.meeras@majlis.gov.mv']])
            ->and($owned->fresh()->remote_enabled)->toBeTrue();
    } finally {
        migRestore($m20, $m30);
    }
});

it('adds object IDs without touching the owners, and the deploy backfill makes them match', function () {
    $m20 = require database_path('migrations/2026_12_09_000020_add_device_remote_owners.php');
    $m30 = require database_path('migrations/2026_12_09_000030_add_entra_oid_to_remote_owners.php');

    try {
        $meeras = Device::create(['rustdesk_id' => '241105809', 'uuid' => 'mig-1', 'hostname' => 'admin-meeras']);
        $lap = Device::create(['rustdesk_id' => '390304714', 'uuid' => 'mig-3', 'hostname' => 'it-lounge-lap']);
        $meeras->forceFill(['remote_enabled' => true])->save();
        $lap->forceFill(['remote_enabled' => true])->save();
        $m30->down();
        // As live before this release: emails only, Ali's by UPN.
        DB::table('device_remote_owners')->insert([
            ['device_id' => $meeras->id, 'email' => 'ahmed.meeras@majlis.gov.mv'],
            ['device_id' => $lap->id, 'email' => 'ali@majlis.gov.mv'],
        ]);

        $m30->up();
        expect(DeviceRemoteOwner::query()->orderBy('device_id')->pluck('entra_oid', 'email')->all())
            ->toBe(['ahmed.meeras@majlis.gov.mv' => null, 'ali@majlis.gov.mv' => null])
            ->and(Schema::hasColumn('self_service_sessions', 'entra_oid'))->toBeTrue();

        // The deploy step: the two live owners by their known object IDs.
        DeviceRemoteOwner::where('device_id', $meeras->id)->update(['entra_oid' => '06cb089d-9840-40d6-b38b-25756b052493']);
        DeviceRemoteOwner::where('device_id', $lap->id)->update(['entra_oid' => '0be982c1-129d-4366-9c1e-089aa8eb6099']);
        expect(Device::query()->selfServiceFor('0be982c1-129d-4366-9c1e-089aa8eb6099')->pluck('id')->all())->toBe([$lap->id])
            ->and(Device::query()->selfServiceFor('06cb089d-9840-40d6-b38b-25756b052493')->pluck('id')->all())->toBe([$meeras->id]);
    } finally {
        migRestore($m20, $m30);
    }
});
