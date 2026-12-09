<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Models\SelfServiceSession;
use App\Services\SelfService;
use App\Services\WebClientAddressBookPassword;
use Livewire\Component;

/**
 * "Remote access" on the device page: who may reach this device from the
 * self-service page (/my), and whether they may now. Seeing it needs device
 * read access; changing it needs write access. Every change is audited, and
 * a change that takes access away ends open sessions at once.
 */
class DeviceRemoteAccess extends Component
{
    use AuthorizesConsole;

    public int $deviceId;

    public string $ownerEmail = '';

    public bool $remoteEnabled = false;

    public ?string $result = null;

    public function mount(int $deviceId): void
    {
        $this->authorizeConsole('device', 'r');
        $this->deviceId = $deviceId;
        $device = $this->device();
        $this->ownerEmail = (string) $device->remote_owner_email;
        $this->remoteEnabled = (bool) $device->remote_enabled;
    }

    private function device(): Device
    {
        return Device::query()->visibleTo(auth()->user())->findOrFail($this->deviceId);
    }

    public function save(): void
    {
        $this->authorizeConsole('device', 'rw');
        $this->ownerEmail = (string) Device::normalizeRemoteEmail($this->ownerEmail);
        $this->validate([
            'ownerEmail' => ['nullable', 'string', 'max:254', 'email:rfc'],
            'remoteEnabled' => ['boolean'],
        ]);
        $this->result = self::apply($this->device(), $this->ownerEmail, $this->remoteEnabled)
            ? 'Saved.'
            : 'No change.';
    }

    /**
     * Set a device's owner and flag, audit the change and end sessions that
     * lost access. Shared with the CSV import. True when anything changed.
     */
    public static function apply(Device $device, ?string $email, bool $enabled, string $via = ''): bool
    {
        $email = Device::normalizeRemoteEmail($email);
        // No owner, no access: the flag alone means nothing.
        $enabled = $enabled && $email !== null;
        $oldEmail = Device::normalizeRemoteEmail($device->remote_owner_email);
        $oldEnabled = (bool) $device->remote_enabled;
        if ($oldEmail === $email && $oldEnabled === $enabled) {
            return false;
        }

        $device->forceFill(['remote_owner_email' => $email, 'remote_enabled' => $enabled])->save();

        ConsoleAudit::record(
            'device.remote-access',
            'Remote access for '.$device->rustdesk_id.$via.': owner '.($oldEmail ?? '-').' -> '.($email ?? '-')
                .', '.($oldEnabled ? 'on' : 'off').' -> '.($enabled ? 'on' : 'off'),
            'device',
            $device->rustdesk_id,
        );

        SelfServiceSession::query()->with('device')
            ->where('device_id', $device->id)->whereNull('ended_at')
            ->where(fn ($q) => $enabled ? $q->where('email', '!=', (string) $email) : $q)
            ->get()
            ->each(fn (SelfServiceSession $s) => SelfService::end($s, 'console_change'));

        return true;
    }

    public function render()
    {
        $device = $this->device();

        return view('livewire.device-remote-access', [
            'device' => $device,
            'canEdit' => $this->consoleAllows('device', 'rw'),
            'featureOn' => SelfService::enabled(),
            'hasPassword' => WebClientAddressBookPassword::escrowedEntryFor($device->rustdesk_id) !== null,
            'live' => SelfServiceSession::query()->live()->where('device_id', $device->id)->get(),
        ]);
    }
}
