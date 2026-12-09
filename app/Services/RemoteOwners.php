<?php

namespace App\Services;

use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\DeviceRemoteOwner;
use App\Models\SelfServiceSession;
use Illuminate\Support\Facades\DB;

/**
 * Who may reach a device from the self-service page (/my), and whether they
 * may now (docs/self-service-remote.md). The only writer of a device's owners
 * and remote flag: every change is audited, and access taken away ends the
 * open sessions it covered at once.
 */
class RemoteOwners
{
    /** Windows accounts that are never a person. */
    private const BUILT_IN = ['administrator', 'admin', 'guest', 'system', 'defaultaccount', 'wdagutilityaccount', 'defaultuser0'];

    /** A valid owner email, normalised, or null. */
    public static function normalize(?string $email): ?string
    {
        $email = Device::normalizeRemoteEmail($email);

        return $email !== null && strlen($email) <= 254 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
            ? $email
            : null;
    }

    /**
     * Replace a device's owners and remote flag. The flag needs at least one
     * owner: with none, remote access is off. True when anything changed.
     *
     * @param  list<string>  $emails  already normalised
     */
    public static function save(Device $device, array $emails, bool $enabled): bool
    {
        $emails = array_values(array_unique(array_filter(array_map(self::normalize(...), $emails))));
        sort($emails);
        $enabled = $enabled && $emails !== [];

        $old = $device->remoteOwners()->pluck('email')->all();
        $oldEnabled = (bool) $device->remote_enabled;
        $added = array_values(array_diff($emails, $old));
        $removed = array_values(array_diff($old, $emails));
        if ($added === [] && $removed === [] && $oldEnabled === $enabled) {
            return false;
        }

        DB::transaction(function () use ($device, $added, $removed, $enabled) {
            if ($removed !== []) {
                $device->remoteOwners()->whereIn('email', $removed)->delete();
            }
            foreach ($added as $email) {
                DeviceRemoteOwner::create(['device_id' => $device->id, 'email' => $email]);
            }
            $device->forceFill(['remote_enabled' => $enabled])->save();
        });
        $device->unsetRelation('remoteOwners');

        $id = $device->rustdesk_id;
        foreach ($added as $email) {
            ConsoleAudit::record('device.remote-owner.add', 'Remote access owner added to '.$id.': '.$email, 'device', $id);
        }
        foreach ($removed as $email) {
            ConsoleAudit::record('device.remote-owner.remove', 'Remote access owner removed from '.$id.': '.$email, 'device', $id);
        }
        if ($oldEnabled !== $enabled) {
            ConsoleAudit::record('device.remote-access', 'Remote access for '.$id.' turned '.($enabled ? 'on' : 'off'), 'device', $id);
        }

        // Off ends everyone's session; a removed owner ends only theirs.
        SelfServiceSession::query()->with('device')
            ->where('device_id', $device->id)->whereNull('ended_at')
            ->when($enabled, fn ($q) => $q->whereIn('email', $removed === [] ? [''] : $removed))
            ->get()
            ->each(fn (SelfServiceSession $s) => SelfService::end($s, 'console_change'));

        return true;
    }

    /**
     * The owner a device's signed-in Windows user suggests: <user>@<domain>,
     * or null when there is no usable user or domain. DOMAIN\user and
     * user@realm become user; built-in accounts suggest nothing.
     */
    public static function suggestFor(Device $device): ?string
    {
        $user = mb_strtolower(trim((string) $device->username));
        $slash = strrpos($user, '\\');
        $user = $slash === false ? $user : substr($user, $slash + 1);
        $user = explode('@', $user)[0];
        $domain = self::suggestionDomain();
        if ($domain === '' || ! preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $user) || in_array($user, self::BUILT_IN, true)) {
            return null;
        }

        return self::normalize($user.'@'.$domain);
    }

    /** CORTENDESK_SELF_SERVICE_OWNER_DOMAIN, else the domain most owners already have. */
    public static function suggestionDomain(): string
    {
        $configured = mb_strtolower(trim((string) config('cortendesk.self_service.owner_domain', '')));
        if ($configured !== '') {
            return $configured;
        }

        return mb_strtolower((string) DeviceRemoteOwner::query()
            ->selectRaw("SUBSTRING_INDEX(email, '@', -1) as domain, COUNT(*) as n")
            ->groupBy('domain')->orderByDesc('n')->orderBy('domain')
            ->value('domain'));
    }
}
