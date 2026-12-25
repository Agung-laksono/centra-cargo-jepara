<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class Shipment extends Model
{
    use BelongsToExpedition;

    public const PAYMENT_NOT_APPLICABLE = 'NOT_APPLICABLE';
    public const PAYMENT_UNPAID = 'UNPAID';
    public const PAYMENT_COLLECTED_BY_DRIVER = 'COLLECTED_BY_DRIVER';
    public const PAYMENT_PENDING_VERIFICATION = 'PENDING_VERIFICATION';
    public const PAYMENT_PAID = 'PAID';

    public const FREIGHT_UNPAID = 'UNPAID';
    public const FREIGHT_PENDING_VERIFICATION = 'PENDING_VERIFICATION';
    public const FREIGHT_PAID = 'PAID';

    public const FREIGHT_PAYER_SENDER = 'SENDER';
    public const FREIGHT_PAYER_RECIPIENT = 'RECIPIENT';

    public const DISBURSEMENT_NOT_APPLICABLE = 'NOT_APPLICABLE';
    public const DISBURSEMENT_UNPAID_TO_SENDER = 'UNPAID_TO_SENDER';
    public const DISBURSEMENT_DISBURSED = 'DISBURSED';

    protected $guarded = [];

    protected $casts = [
        'destination_province' => 'array',
        'destination_city' => 'array',
        'destination_district' => 'array',
        'goods_value' => 'float',
        'freight_fee' => 'float',
        'total_cod' => 'float',
        'latitude' => 'float',
        'longitude' => 'float',
        'driver_collected_at' => 'datetime',
        'payment_verified_at' => 'datetime',
        'freight_paid_at' => 'datetime',
        'delivered_at' => 'datetime',
    ];

    public function sender()
    {
        return $this->belongsTo(Sender::class);
    }

    public function recipient()
    {
        return $this->belongsTo(Recipient::class);
    }

    public function items()
    {
        return $this->hasMany(ShipmentItem::class);
    }

    public function kolis()
    {
        return $this->hasMany(Koli::class);
    }

    public function currentWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'current_warehouse_id');
    }

    public function trackingLogs()
    {
        return $this->hasMany(TrackingLog::class)->orderBy('created_at', 'desc');
    }

    public function driverCollector()
    {
        return $this->belongsTo(User::class, 'driver_collected_by');
    }

    public function paymentVerifier()
    {
        return $this->belongsTo(User::class, 'payment_verified_by');
    }

    public function freightVerifier()
    {
        return $this->belongsTo(User::class, 'freight_verified_by');
    }

    public function settlements()
    {
        return $this->hasMany(PaymentSettlement::class)->orderByDesc('settled_at');
    }

    public function disbursementItems()
    {
        return $this->hasMany(SenderDisbursementItem::class);
    }
}
