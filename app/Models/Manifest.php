<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Manifest extends Model
{
    use \App\Traits\BelongsToExpedition;
    protected $guarded = [];

    public function driver()
    {
        return $this->belongsTo(Driver::class);
    }

    public function kolis()
    {
        return $this->belongsToMany(Koli::class, 'manifest_items');
    }

    public function originWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'origin_warehouse_id');
    }

    public function destinationWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'destination_warehouse_id');
    }

    public function reassignRequests()
    {
        return $this->hasMany(ManifestReassignRequest::class);
    }

    public function pendingReassignRequests()
    {
        return $this->hasMany(ManifestReassignRequest::class)
            ->where('status', 'PENDING')
            ->latest('id');
    }
}
