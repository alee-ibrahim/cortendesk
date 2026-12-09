<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person (by sign-in email, lowercase) who may reach a device from the
 * self-service page (/my). A device may have several, and a person several
 * devices. Not a console account. Changed only through App\Services\RemoteOwners.
 */
class DeviceRemoteOwner extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['device_id', 'email'];

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }
}
