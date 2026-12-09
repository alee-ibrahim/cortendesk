<?php

use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakeGraph;

/*
 * devices.remote_owner_email -> device_remote_owners (several owners per
 * device) -> owners by Entra object ID. The live install has owners set by
 * email: they must survive and be resolved.
 *
 * The migrations' DDL commits MySQL's open transaction, so RefreshDatabase
 * cannot roll this test back: it puts the schema back and deletes its own
 * rows itself.
 */

const MIG_MEERAS = '06cb089d-9840-40d6-b38b-25756b052493';
const MIG_ALI = '0be982c1-129d-4366-9c1e-089aa8eb6099';

function migGraph(): void
{
    FakeGraph::reset([
        FakeGraph::user(MIG_MEERAS, 'ahmed.meeras@majlis.gov.mv', 'ahmed.meeras@majlis.gov.mv', 'Ahmed Meeras'),
        // Stored by UPN; Access signs him in with mail.
        FakeGraph::user(MIG_ALI, 'ali@majlis.gov.mv', 'ali.ibrahim@majlis.gov.mv', 'Ali Ibrahim'),
    ]);
    Http::fake(fn ($request) => FakeGraph::respond($request) ?? Http::response('', 404));
}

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

it('resolves the live owners to Entra object IDs when it migrates', function () {
    $m20 = require database_path('migrations/2026_12_09_000020_add_device_remote_owners.php');
    $m30 = require database_path('migrations/2026_12_09_000030_add_entra_oid_to_remote_owners.php');
    migGraph();

    try {
        $meeras = Device::create(['rustdesk_id' => '241105809', 'uuid' => 'mig-1', 'hostname' => 'admin-meeras']);
        $lap = Device::create(['rustdesk_id' => '390304714', 'uuid' => 'mig-3', 'hostname' => 'it-lounge-lap']);
        $m30->down();
        // As live before this release: emails only, Ali's by UPN.
        DeviceRemoteOwner::create(['device_id' => $meeras->id, 'email' => 'ahmed.meeras@majlis.gov.mv']);
        DeviceRemoteOwner::create(['device_id' => $lap->id, 'email' => 'ali@majlis.gov.mv']);

        $m30->up();

        $rows = DeviceRemoteOwner::query()->orderBy('device_id')->get()->keyBy('device_id');
        expect($rows[$meeras->id]->entra_oid)->toBe(MIG_MEERAS)
            ->and($rows[$lap->id]->only(['entra_oid', 'email', 'upn', 'mail', 'display_name']))->toBe([
                'entra_oid' => MIG_ALI, 'email' => 'ali@majlis.gov.mv', 'upn' => 'ali@majlis.gov.mv',
                'mail' => 'ali.ibrahim@majlis.gov.mv', 'display_name' => 'Ali Ibrahim',
            ])
            ->and(Device::query()->selfServiceFor(MIG_ALI)->pluck('id')->all())->toBe([])   // remote_enabled is off
            ->and(Schema::hasColumn('self_service_sessions', 'entra_oid'))->toBeTrue();

        // Ali signs in to Access with mail: the same object ID.
        expect(app(\App\Services\EntraDirectory::class)->forSignIn('ali.ibrahim@majlis.gov.mv')['oid'])->toBe(MIG_ALI);
        $lap->forceFill(['remote_enabled' => true])->save();
        expect(Device::query()->selfServiceFor(MIG_ALI)->pluck('id')->all())->toBe([$lap->id]);
    } finally {
        migRestore($m20, $m30);
    }
});

it('keeps owners unresolved when Graph is down at migrate time', function () {
    $m20 = require database_path('migrations/2026_12_09_000020_add_device_remote_owners.php');
    $m30 = require database_path('migrations/2026_12_09_000030_add_entra_oid_to_remote_owners.php');
    migGraph();
    FakeGraph::$down = true;

    try {
        $meeras = Device::create(['rustdesk_id' => '241105809', 'uuid' => 'mig-1', 'hostname' => 'admin-meeras']);
        $m30->down();
        DeviceRemoteOwner::create(['device_id' => $meeras->id, 'email' => 'ahmed.meeras@majlis.gov.mv']);

        $m30->up(); // does not throw

        expect(DeviceRemoteOwner::query()->sole()->only(['email', 'entra_oid']))
            ->toBe(['email' => 'ahmed.meeras@majlis.gov.mv', 'entra_oid' => null]);

        FakeGraph::$down = false;
        $this->artisan('cortendesk:remote-owners:resolve')->assertSuccessful();
        expect(DeviceRemoteOwner::query()->sole()->entra_oid)->toBe(MIG_MEERAS);
    } finally {
        migRestore($m20, $m30);
    }
});
