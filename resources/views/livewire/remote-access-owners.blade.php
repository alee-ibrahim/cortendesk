<div>
    <div class="card">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0"><i class="ri-home-wifi-line me-1"></i>Remote access owners</h5>
            <button type="button" class="btn btn-sm btn-outline-light" wire:click="export">
                <i class="ri-download-2-line me-1"></i>Export CSV</button>
        </div>
        <div class="card-body">
            <p class="text-muted fs-13 mb-2">
                Who may open which PC from the self-service page (/my). {{ $assigned }} devices have an owner, {{ $enabled }} enabled.
            </p>
            <p class="text-muted fs-13">
                Export lists every device with its signed-in OS user (username) to help match people to PCs.
                Edit the email and enabled columns, review, then paste it back below.
                Lines are <code>rustdesk_id,email[,enabled]</code>; other columns are ignored. An empty email removes the owner.
            </p>
            <form wire:submit="preview">
                <label class="form-label" for="ra-csv">CSV</label>
                <textarea id="ra-csv" class="form-control font-monospace fs-13 @error('csv') is-invalid @enderror" rows="10"
                          wire:model="csv" placeholder="rustdesk_id,email,enabled&#10;123456789,name@example.org,1"></textarea>
                @error('csv') <div class="invalid-feedback">{{ $message }}</div> @enderror
                <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="ra-default" wire:model="enableByDefault">
                    <label class="form-check-label" for="ra-default">Enable rows without an enabled column</label>
                </div>
                <div class="mt-3 d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-outline-light">Preview</button>
                    <button type="button" class="btn btn-sm btn-primary" wire:click="import"
                            wire:confirm="Apply these owners? Every change is logged.">Import</button>
                </div>
            </form>
        </div>
    </div>

    @if ($summary)
        <div class="card">
            <div class="card-header"><h5 class="card-title mb-0">{{ $summary }}</h5></div>
            <div class="card-body table-responsive">
                <table class="table table-sm fs-13 mb-0">
                    <thead><tr><th>Line</th><th>Device</th><th>Email</th><th>Enabled</th><th>Result</th></tr></thead>
                    <tbody>
                    @foreach ($report as $r)
                        <tr>
                            <td>{{ $r['line'] }}</td>
                            <td>{{ $r['id'] }}</td>
                            <td>{{ $r['email'] ?: '—' }}</td>
                            <td>{{ $r['enabled'] === '' ? 'default' : $r['enabled'] }}</td>
                            <td @class(['text-danger' => str_starts_with($r['outcome'], 'error')])>{{ $r['outcome'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
