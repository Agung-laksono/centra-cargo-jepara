<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class Sender extends Model
{
    use BelongsToExpedition;

    protected $guarded = [];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    public function shipments()
    {
        return $this->hasMany(Shipment::class);
    }

    public function disbursements()
    {
        return $this->hasMany(SenderDisbursement::class)->orderByDesc('disbursed_at');
    }
}
