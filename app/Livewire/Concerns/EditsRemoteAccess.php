<?php

namespace App\Livewire\Concerns;

use App\Models\Device;
use App\Models\SelfServiceSession;
use App\Services\RemoteOwners;
use App\Services\SelfService;
use App\Services\WebClientAddressBookPassword;

/**
 * The remote access form (self-service, /my): the on/off switch and the
 * device's owners, edited locally and written by Save through
 * RemoteOwners::save, which audits and ends the sessions that lost access.
 * Shared by the device page card and the Devices list dialog; the host uses
 * AuthorizesConsole.
 */
trait EditsRemoteAccess
{
    /** Most owners one device may have. */
    public const REMOTE_MAX_OWNERS = 50;

    public int $remoteDeviceId = 0;

    /** @var list<string> */
    public array $remoteOwners = [];

    public bool $remoteEnabled = false;

    public string $remoteNewOwner = '';

    public string $remoteResult = '';

    protected function loadRemoteAccess(int $id): void
    {
        $device = $this->remoteDevice($id);
        $this->remoteDeviceId = $device->id;
        $this->remoteOwners = $device->remoteOwnerEmails();
        $this->remoteEnabled = (bool) $device->remote_enabled;
        $this->remoteNewOwner = '';
        $this->resetValidation('remoteNewOwner');
    }

    private function remoteDevice(int $id): Device
    {
        return Device::query()->visibleTo(auth()->user())->with('remoteOwners')->findOrFail($id);
    }

    /** Add the typed email, or the given one (the suggestion chip), to the list. Saved by Save. */
    public function addRemoteOwner(?string $email = null): bool
    {
        $this->authorizeConsole('device', 'rw');
        $this->remoteResult = '';
        $normalized = RemoteOwners::normalize($email ?? $this->remoteNewOwner);
        if ($normalized === null) {
            $this->addError('remoteNewOwner', 'Enter a valid email address.');

            return false;
        }
        if (! in_array($normalized, $this->remoteOwners, true)) {
            if (count($this->remoteOwners) >= self::REMOTE_MAX_OWNERS) {
                $this->addError('remoteNewOwner', 'At most '.self::REMOTE_MAX_OWNERS.' owners.');

                return false;
            }
            $this->remoteOwners[] = $normalized;
            sort($this->remoteOwners);
        }
        if ($email === null) {
            $this->remoteNewOwner = '';
        }
        $this->resetValidation('remoteNewOwner');

        return true;
    }

    public function removeRemoteOwner(string $email): void
    {
        $this->authorizeConsole('device', 'rw');
        $this->remoteResult = '';
        $this->remoteOwners = array_values(array_filter($this->remoteOwners, fn ($e) => $e !== $email));
    }

    /**
     * Write the form. An email still in the box is added first, so typing one
     * and pressing Save does what it looks like. Null when the form has an
     * error, else whether anything changed.
     */
    protected function persistRemoteAccess(): ?bool
    {
        $this->authorizeConsole('device', 'rw');
        if (trim($this->remoteNewOwner) !== '' && ! $this->addRemoteOwner()) {
            return null;
        }
        // The list is browser state: whatever is not a valid email is dropped.
        $owners = array_slice(array_values(array_filter(array_map(
            fn ($e) => is_string($e) ? RemoteOwners::normalize($e) : null,
            $this->remoteOwners,
        ))), 0, self::REMOTE_MAX_OWNERS);

        $changed = RemoteOwners::save($this->remoteDevice($this->remoteDeviceId), $owners, $this->remoteEnabled);
        $this->loadRemoteAccess($this->remoteDeviceId);
        $this->remoteResult = $changed ? 'Saved.' : 'No change.';

        return $changed;
    }

    /** What the form partial (livewire.partials.remote-access-form) needs. */
    protected function remoteAccessViewData(): array
    {
        $device = $this->remoteDevice($this->remoteDeviceId);
        $suggestion = RemoteOwners::suggestFor($device);

        return [
            'raDevice' => $device,
            'raCanEdit' => $this->consoleAllows('device', 'rw'),
            'raFeatureOn' => SelfService::enabled(),
            'raHasPassword' => WebClientAddressBookPassword::escrowedEntryFor($device->rustdesk_id) !== null,
            'raSuggestion' => $suggestion !== null && ! in_array($suggestion, $this->remoteOwners, true) ? $suggestion : null,
            'raLive' => SelfServiceSession::query()->live()->where('device_id', $device->id)->get(),
        ];
    }
}
