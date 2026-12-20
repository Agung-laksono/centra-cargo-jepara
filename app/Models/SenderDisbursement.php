<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class SenderDisbursement extends Model
{
    use BelongsToExpedition;

    protected $guarded = [];

    protected $casts = [
        'total_goods_value' => 'float',
        'freight_deduction' => 'float',
        'other_adjustment' => 'float',
        'net_amount' => 'float',
        'is_advance' => 'boolean',
        'disbursed_at' => 'datetime',
    ];

    public function sender()
    {
        return $this->belongsTo(Sender::class);
    }

    public function items()
    {
        return $this->hasMany(SenderDisbursementItem::class);
    }

    public function disburser()
    {
        return $this->belongsTo(User::class, 'disbursed_by');
    }
}
