<div class="card" id="remote-access">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="card-title mb-0"><i class="ri-home-wifi-line me-1"></i>Remote access (My PC)</h5>
        @if ($device->remote_enabled && $device->remote_owner_email)
            <span class="badge bg-success-subtle text-success">On</span>
        @else
            <span class="badge bg-secondary-subtle text-secondary">Off</span>
        @endif
    </div>
    <div class="card-body">
        <p class="text-muted fs-13">The owner can open this device from the self-service page (/my) without anyone at the device. Both an owner and "enabled" are needed.</p>
        @unless ($featureOn)
            <div class="alert alert-secondary fs-13" role="status">Self-service is off on this server (CORTENDESK_SELF_SERVICE).</div>
        @endunless
        @unless ($hasPassword)
            <div class="alert alert-warning fs-13" role="alert"><i class="ri-error-warning-line me-1"></i>No escrowed password in a shared address book: the owner cannot connect unattended.</div>
        @endunless

        @if ($canEdit)
            <form wire:submit="save">
                <div class="mb-3">
                    <label class="form-label" for="ra-email">Owner email</label>
                    <input id="ra-email" type="email" class="form-control @error('ownerEmail') is-invalid @enderror" maxlength="254"
                           wire:model="ownerEmail" placeholder="name@example.org" autocomplete="off">
                    @error('ownerEmail') <div class="invalid-feedback">{{ $message }}</div> @enderror
                    @if ($device->username)
                        <div class="form-text">Signed-in OS user: {{ $device->username }}</div>
                    @endif
                </div>
                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" role="switch" id="ra-enabled" wire:model="remoteEnabled">
                    <label class="form-check-label" for="ra-enabled">Remote access enabled</label>
                </div>
                <button type="submit" class="btn btn-sm btn-primary">Save</button>
                @if ($result)<span class="fs-13 text-muted ms-2">{{ $result }}</span>@endif
            </form>
        @else
            <dl class="mb-0">
                <dt>Owner</dt><dd>{{ $device->remote_owner_email ?: '—' }}</dd>
                <dt>Enabled</dt><dd>{{ $device->remote_enabled ? 'Yes' : 'No' }}</dd>
            </dl>
        @endif

        @if ($live->isNotEmpty())
            <div class="mt-3 fs-13">
                <div class="fw-semibold">Open sessions</div>
                @foreach ($live as $s)
                    <div>{{ $s->email }} · since {{ $s->started_at->diffForHumans() }} · {{ $s->ip }}@if ($s->country) ({{ $s->country }})@endif</div>
                @endforeach
            </div>
        @endif
    </div>
</div>
