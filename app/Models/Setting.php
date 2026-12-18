<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class Setting extends Model
{
    use HasFactory, \App\Traits\BelongsToExpedition;

    public const UPLOADED_APK_DISK = 'public';

    public const UPLOADED_APK_PATH = 'downloads/jepara-cargo.apk';

    protected $fillable = [
        'key',
        'value',
        'expedition_id'
    ];

    /**
     * Resolve the local downloadable APK path, prioritizing admin-uploaded builds over the repo default.
     */
    public static function resolveDownloadableApkPath(): ?string
    {
        try {
            if (Storage::disk(self::UPLOADED_APK_DISK)->exists(self::UPLOADED_APK_PATH)) {
                return Storage::disk(self::UPLOADED_APK_DISK)->path(self::UPLOADED_APK_PATH);
            }
        } catch (\Throwable) {
            // Fall through to bundled public file if storage disk is unavailable.
        }

        $builtinPath = public_path('downloads/jepara-cargo.apk');

        return file_exists($builtinPath) ? $builtinPath : null;
    }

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

    /**
     * Persist a global platform setting value (expedition_id = null).
     */
    public static function setPlatformValue(string $key, ?string $value): void
    {
        $existing = static::withoutGlobalScope('expedition')
            ->whereNull('expedition_id')
            ->where('key', $key)
            ->first();

        if ($existing) {
            $existing->update(['value' => $value]);

            return;
        }

        static::withoutGlobalScope('expedition')->create([
            'key' => $key,
            'value' => $value,
            'expedition_id' => null,
        ]);
    }
}
