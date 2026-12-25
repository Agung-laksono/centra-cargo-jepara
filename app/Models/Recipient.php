<?php

namespace App\Models;

use App\Traits\BelongsToExpedition;
use Illuminate\Database\Eloquent\Model;

class Recipient extends Model
{
    use BelongsToExpedition;

    protected $guarded = [];

    protected $casts = [
        'destination_province' => 'array',
        'destination_city' => 'array',
        'destination_district' => 'array',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    public function shipments()
    {
        return $this->hasMany(Shipment::class);
    }

    public static function normalizePhone(?string $phone): string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($digits, '62')) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
    }

    public static function computeAddressHash(?string $address, mixed $district = null, mixed $city = null): string
    {
        $addrNorm = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower((string) $address)));

        if ($addrNorm === '') {
            $distName = is_array($district) ? ($district['name'] ?? '') : (string) $district;
            $cityName = is_array($city) ? ($city['name'] ?? '') : (string) $city;
            $addrNorm = mb_strtolower(trim("{$distName} {$cityName}"));
        }

        return sha1($addrNorm);
    }

    /**
     * Format konsisten untuk UI BuatResi & pencarian penerima.
     *
     * @return array<string, mixed>
     */
    public function toOptionArray(): array
    {
        return [
            'id' => $this->id,
            'recipient_id' => $this->id,
            'recipient_name' => $this->name,
            'recipient_phone' => $this->phone,
            'recipient_address' => $this->address,
            'recipient_maps_url' => $this->maps_url,
            'destination_province' => $this->destination_province,
            'destination_city' => $this->destination_city,
            'destination_district' => $this->destination_district,
            'destination_village' => $this->destination_village,
        ];
    }
}
