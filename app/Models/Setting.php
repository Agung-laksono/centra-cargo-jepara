<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class Setting extends Model
{
    use HasFactory, \App\Traits\BelongsToExpedition;

    protected $fillable = [
        'key',
        'value',
        'expedition_id'
    ];

    /**
     * Retrieve a global platform setting value (not scoped to a tenant expedition).
     */
    public static function getPlatformValue(string $key, ?string $default = null): ?string
    {
        try {
            if (! Schema::hasTable('settings')) {
                return $default;
            }

            $value = static::withoutGlobalScope('expedition')
                ->whereNull('expedition_id')
                ->where('key', $key)
                ->value('value');

            return $value !== null && $value !== '' ? $value : $default;
        } catch (\Throwable) {
            return $default;
        }
    }
}
