<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesConsole;
use App\Models\ConsoleAudit;
use App\Models\Device;
use App\Support\Csv;
use Livewire\Component;

/**
 * Remote access owners (self-service, /my): export the devices with their
 * signed-in OS user, to match people to PCs, and import the result as
 * rustdesk_id,email[,enabled] lines. Nothing is matched automatically: IT
 * reviews the file. Every change is audited per device
 * (DeviceRemoteAccess::apply), plus one line for the import itself.
 */
class RemoteAccessOwners extends Component
{
    use AuthorizesConsole;

    public const MAX_ROWS = 5000;

    public string $csv = '';

    /** Enable access for rows that do not say (no third column). */
    public bool $enableByDefault = false;

    /** @var list<array{line: int, id: string, email: string, enabled: string, outcome: string}> */
    public array $report = [];

    public ?string $summary = null;

    public function mount(): void
    {
        $this->authorizeConsole('device', 'rw');
    }

    public function preview(): void
    {
        $this->run(false);
    }

    public function import(): void
    {
        $this->run(true);
    }

    private function run(bool $apply): void
    {
        $this->authorizeConsole('device', 'rw');
        $this->validate(['csv' => ['required', 'string', 'max:1000000']]);
        $user = auth()->user();

        $lines = preg_split('/\r\n|\r|\n/', trim($this->csv)) ?: [];
        if (count($lines) > self::MAX_ROWS + 1) {
            $this->addError('csv', 'At most '.self::MAX_ROWS.' rows at a time.');

            return;
        }

        $report = [];
        $changed = 0;
        $errors = 0;
        $seen = [];
        foreach ($lines as $i => $line) {
            $cells = array_map('trim', str_getcsv($line, ',', '"', ''));
            $id = preg_replace('/\s+/', '', (string) ($cells[0] ?? ''));
            if ($id === '' || ($i === 0 && strtolower($id) === 'rustdesk_id')) {
                continue;
            }
            $email = Device::normalizeRemoteEmail($cells[1] ?? '');
            $flag = strtolower((string) ($cells[2] ?? ''));
            $row = ['line' => $i + 1, 'id' => $id, 'email' => (string) $email, 'enabled' => $flag, 'outcome' => ''];

            $enabled = match (true) {
                $flag === '' => $this->enableByDefault,
                in_array($flag, ['1', 'true', 'yes', 'y', 'on'], true) => true,
                in_array($flag, ['0', 'false', 'no', 'n', 'off'], true) => false,
                default => null,
            };
            $device = Device::query()->visibleTo($user)->where('rustdesk_id', $id)->first();

            $row['outcome'] = match (true) {
                isset($seen[$id]) => 'error: device listed twice',
                $enabled === null => 'error: enabled must be 1/0, yes/no or true/false',
                $email !== null && (strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) => 'error: not an email',
                $device === null => 'error: no such device (or not visible to you)',
                default => '',
            };
            $seen[$id] = true;
            if ($row['outcome'] !== '') {
                $errors++;
            } elseif ($apply) {
                $did = DeviceRemoteAccess::apply($device, $email, $enabled, ' (CSV import)');
                $changed += $did ? 1 : 0;
                $row['outcome'] = $did ? 'updated' : 'unchanged';
            } else {
                $same = Device::normalizeRemoteEmail($device->remote_owner_email) === $email
                    && (bool) $device->remote_enabled === ($enabled && $email !== null);
                $row['outcome'] = $same ? 'unchanged' : 'will update';
            }
            $report[] = $row;
        }

        if ($apply) {
            ConsoleAudit::record('device.remote-access.import', 'Remote access CSV import: '.count($report).' rows, '.$changed.' updated, '.$errors.' errors', 'device', '');
        }
        $this->report = $report;
        $this->summary = ($apply ? 'Imported: ' : 'Preview: ').count($report).' rows, '
            .($apply ? $changed.' updated' : count(array_filter($report, fn ($r) => $r['outcome'] === 'will update')).' to update')
            .', '.$errors.' errors.';
    }

    /** Devices with their OS user and current owner, for mapping people to PCs. */
    public function export()
    {
        $this->authorizeConsole('device', 'r');
        $rows = Device::query()->visibleTo(auth()->user())->with('group')->orderBy('rustdesk_id')->get();
        ConsoleAudit::record('device.remote-access.export', 'Exported '.$rows->count().' devices for remote access mapping', 'device', '');

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fputcsv($out, Csv::row(['rustdesk_id', 'email', 'enabled', 'hostname', 'alias', 'username', 'group', 'last_online_at']));
            foreach ($rows as $d) {
                fputcsv($out, Csv::row([
                    $d->rustdesk_id,
                    $d->remote_owner_email,
                    $d->remote_enabled ? 1 : 0,
                    $d->hostname,
                    $d->alias,
                    $d->username,
                    $d->group?->name,
                    $d->last_online_at?->toDateTimeString(),
                ]));
            }
            fclose($out);
        }, 'remote-access-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    public function render()
    {
        return view('livewire.remote-access-owners', [
            'assigned' => Device::query()->visibleTo(auth()->user())->whereNotNull('remote_owner_email')->count(),
            'enabled' => Device::query()->visibleTo(auth()->user())->whereNotNull('remote_owner_email')->where('remote_enabled', true)->count(),
        ]);
    }
}
