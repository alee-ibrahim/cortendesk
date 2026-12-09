<?php

use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * devices.remote_owner_email -> device_remote_owners (several owners per
 * device). The live install has one owner set: it must survive.
 *
 * The migration's DDL commits MySQL's open transaction, so RefreshDatabase
 * cannot roll this test back: it puts the schema back and deletes its own
 * rows itself.
 */
it('moves the existing owner into device_remote_owners and back', function () {
    $migration = require database_path('migrations/2026_12_09_000020_add_device_remote_owners.php');

    try {
        $owned = Device::create(['rustdesk_id' => '241105809', 'uuid' => 'mig-1', 'hostname' => 'admin-meeras']);
        $owned->forceFill(['remote_enabled' => true])->save();
        $plain = Device::create(['rustdesk_id' => '241105810', 'uuid' => 'mig-2', 'hostname' => 'other']);
        DeviceRemoteOwner::create(['device_id' => $owned->id, 'email' => 'ahmed.meeras@majlis.gov.mv']);
        DeviceRemoteOwner::create(['device_id' => $owned->id, 'email' => 'zz.second@majlis.gov.mv']);

        // Down: one owner per device again, the first one added kept.
        $migration->down();
        expect(Schema::hasTable('device_remote_owners'))->toBeFalse()
            ->and(DB::table('devices')->where('id', $owned->id)->value('remote_owner_email'))->toBe('ahmed.meeras@majlis.gov.mv')
            ->and(DB::table('devices')->where('id', $plain->id)->value('remote_owner_email'))->toBeNull();

        // The live state before this release, written by hand with stray case and spaces.
        DB::table('devices')->where('id', $owned->id)->update(['remote_owner_email' => ' Ahmed.Meeras@Majlis.gov.mv ']);

        $migration->up();
        expect(Schema::hasColumn('devices', 'remote_owner_email'))->toBeFalse()
            ->and(DeviceRemoteOwner::query()->get(['device_id', 'email'])->map->only(['device_id', 'email'])->all())
            ->toBe([['device_id' => $owned->id, 'email' => 'ahmed.meeras@majlis.gov.mv']])
            ->and($owned->fresh()->remote_enabled)->toBeTrue()
            ->and(Device::query()->selfServiceFor('ahmed.meeras@majlis.gov.mv')->pluck('id')->all())->toBe([$owned->id]);
    } finally {
        if (! Schema::hasTable('device_remote_owners')) {
            $migration->up();
        }
        DB::table('device_remote_owners')->delete();
        DB::table('devices')->whereIn('rustdesk_id', ['241105809', '241105810'])->delete();
    }
});
