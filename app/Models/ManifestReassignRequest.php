<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Permintaan pengalihan surat jalan dari supir pengganti ke admin ekspedisi.
 */
class ManifestReassignRequest extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
        ];
    }

    public function manifest()
    {
        return $this->belongsTo(Manifest::class);
    }

    public function expedition()
    {
        return $this->belongsTo(Expedition::class);
    }

    public function fromDriver()
    {
        return $this->belongsTo(Driver::class, 'from_driver_id');
    }

    public function toDriver()
    {
        return $this->belongsTo(Driver::class, 'to_driver_id');
    }

    public function toUser()
    {
        return $this->belongsTo(User::class, 'to_user_id');
    }

    public function reviewer()
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
