<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DriverLocationLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'driver_id',
        'manifest_id',
        'expedition_id',
        'lat',
        'lng',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lng' => 'float',
            'recorded_at' => 'datetime',
        ];
    }

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function manifest()
    {
        return $this->belongsTo(Manifest::class);
    }
}
