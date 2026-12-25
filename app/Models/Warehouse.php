<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class Warehouse extends Model
{
    use BelongsToExpedition;

    public const TYPE_MAIN = 'MAIN';

    public const TYPE_DROP = 'DROP';

    protected $guarded = [];

    protected $casts = [
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    protected static function booted(): void
    {
        static::creating(function (Warehouse $warehouse): void {
            if (! empty($warehouse->type)) {
                return;
            }

            $hasMain = static::withoutGlobalScope('expedition')
                ->when(
                    $warehouse->expedition_id !== null,
                    fn ($q) => $q->where('expedition_id', $warehouse->expedition_id),
                    fn ($q) => $q->whereNull('expedition_id')
                )
                ->where('type', self::TYPE_MAIN)
                ->exists();

            $warehouse->type = $hasMain ? self::TYPE_DROP : self::TYPE_MAIN;
        });
    }

    public function isMain(): bool
    {
        return $this->type === self::TYPE_MAIN;
    }

    public function isDrop(): bool
    {
        return ! $this->isMain();
    }

    public static function mainWarehouseIdFor(?int $expeditionId = null): ?int
    {
        $query = static::withoutGlobalScope('expedition');

        if ($expeditionId !== null) {
            $query->where('expedition_id', $expeditionId);
        }

        $mainId = (clone $query)->where('type', self::TYPE_MAIN)->orderBy('id')->value('id');

        if ($mainId !== null) {
            return (int) $mainId;
        }

        $fallbackId = $query->orderBy('id')->value('id');

        return $fallbackId !== null ? (int) $fallbackId : null;
    }
}
