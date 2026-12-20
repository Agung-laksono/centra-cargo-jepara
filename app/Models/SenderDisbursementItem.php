<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SenderDisbursementItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'goods_value' => 'float',
        'freight_deducted' => 'float',
        'net_amount' => 'float',
    ];

    public function disbursement()
    {
        return $this->belongsTo(SenderDisbursement::class, 'sender_disbursement_id');
    }

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }
}
