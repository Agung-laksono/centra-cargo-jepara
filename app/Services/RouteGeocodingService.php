<?php

namespace App\Services;

use App\Models\Sender;
use App\Models\Shipment;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RouteGeocodingService
{
    private const NOMINATIM_USER_AGENT = 'JeparaCargoRoutePlanner/1.0 (https://cargo.monggomebel.com)';

    /**
     * Selesaikan koordinat untuk daftar titik rute secara hybrid:
     * 1) Koordinat tersimpan / ekstrak dari link Google Maps (exact)
     * 2) Fallback geocoding kelurahan/kecamatan/kota (area)
     *
     * @param  array<int, array<string, mixed>>  $stops
     * @return array<int, array<string, mixed>>
     */
    public function resolveStops(array $stops): array
    {
        $resolved = [];

        foreach ($stops as $stop) {
            $item = $this->resolveSingleStop($stop);
            $resolved[] = $item;
        }

        return $this->spreadOverlappingAreaMarkers($resolved);
    }

    /**
     * Ambil geometri jalur jalan dari OSRM untuk titik-titik berurutan yang memiliki koordinat.
     *
     * @param  array<int, array{lat: float, lng: float}>  $points
     * @return array{coordinates: array<int, array{0: float, 1: float}>, distance_meters: float|null, duration_seconds: float|null, source: string}|null
     */
    public function fetchRouteGeometry(array $points): ?array
    {
        $validPoints = array_values(array_filter($points, fn ($p) => isset($p['lat'], $p['lng']) && $this->isValidCoord((float) $p['lat'], (float) $p['lng'])));
        if (count($validPoints) < 2) {
            return null;
        }

        // Batas aman URL OSRM public (25 titik)
        $waypoints = array_slice($validPoints, 0, 25);
        $coordString = implode(';', array_map(fn ($p) => round((float) $p['lng'], 6).','.round((float) $p['lat'], 6), $waypoints));
        $cacheKey = 'osrm:route:v1:'.sha1($coordString);

        return Cache::remember($cacheKey, now()->addMinutes(30), function () use ($coordString) {
            try {
                $response = Http::withHeaders(['User-Agent' => self::NOMINATIM_USER_AGENT])
                    ->timeout(5)
                    ->get("https://router.project-osrm.org/route/v1/driving/{$coordString}", [
                        'overview' => 'full',
                        'geometries' => 'geojson',
                    ]);

                if (! $response->successful()) {
                    return null;
                }

                $route = $response->json('routes.0');
                $coords = $route['geometry']['coordinates'] ?? null;
                if (! is_array($coords) || count($coords) < 2) {
                    return null;
                }

                // Konversi GeoJSON [lng, lat] menjadi Leaflet [lat, lng]
                $latLngs = array_map(fn ($c) => [(float) $c[1], (float) $c[0]], $coords);

                return [
                    'coordinates' => $latLngs,
                    'distance_meters' => isset($route['distance']) ? (float) $route['distance'] : null,
                    'duration_seconds' => isset($route['duration']) ? (float) $route['duration'] : null,
                    'source' => 'osrm',
                ];
            } catch (\Throwable $e) {
                Log::debug('OSRM route fetch skipped: '.$e->getMessage());

                return null;
            }
        });
    }

    /**
     * Ekstrak [lat, lng] dari URL Google Maps (termasuk short link maps.app.goo.gl).
     *
     * @return array{lat: float, lng: float}|null
     */
    public function extractCoordinatesFromMapsUrl(?string $url): ?array
    {
        $url = trim((string) $url);
        if ($url === '' || ! str_starts_with(strtolower($url), 'http')) {
            return null;
        }

        if ($direct = $this->parseCoordsFromUrlString($url)) {
            return $direct;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $isShortLink = str_contains($host, 'goo.gl') || str_contains($host, 'g.co');
        if (! $isShortLink) {
            return null;
        }

        $cacheKey = 'maps_short_url:v1:'.sha1($url);
        $resolvedUrl = Cache::remember($cacheKey, now()->addDays(30), function () use ($url) {
            try {
                $response = Http::withHeaders(['User-Agent' => self::NOMINATIM_USER_AGENT])
                    ->withOptions(['allow_redirects' => ['max' => 5, 'track_redirects' => true]])
                    ->timeout(5)
                    ->get($url);

                $effective = (string) ($response->effectiveUri() ?? '');
                if ($effective !== '') {
                    return $effective;
                }

                $history = $response->header('X-Guzzle-Redirect-History');
                if (is_string($history) && $history !== '') {
                    $parts = array_map('trim', explode(',', $history));

                    return end($parts) ?: null;
                }
            } catch (\Throwable $e) {
                Log::debug('Maps short link resolve failed: '.$e->getMessage());
            }

            return null;
        });

        return is_string($resolvedUrl) ? $this->parseCoordsFromUrlString($resolvedUrl) : null;
    }

    /**
     * Fallback geocoding wilayah (kelurahan -> kecamatan -> kota -> provinsi) via Nominatim dengan cache permanen.
     *
     * @param  array<string, mixed>  $stop
     * @return array{lat: float, lng: float, area_level: string}|null
     */
    public function geocodeRegionFallback(array $stop): ?array
    {
        $village = $this->cleanRegionName($stop['village'] ?? null);
        $district = $this->cleanRegionName($stop['district'] ?? null);
        $city = $this->cleanRegionName($stop['city'] ?? null);
        $province = $this->cleanRegionName($stop['province'] ?? null);

        $candidates = [];
        if ($village && $district && $city) {
            $candidates[] = ['level' => 'kelurahan', 'query' => "{$village}, {$district}, {$city}, Indonesia"];
        }
        if ($district && $city) {
            $candidates[] = ['level' => 'kecamatan', 'query' => implode(', ', array_filter([$district, $city, $province, 'Indonesia']))];
        }
        if ($city) {
            $candidates[] = ['level' => 'kota', 'query' => implode(', ', array_filter([$city, $province, 'Indonesia']))];
        }
        if ($candidates === [] && filled($stop['address'] ?? null)) {
            $candidates[] = ['level' => 'alamat', 'query' => trim((string) $stop['address']).', Indonesia'];
        }

        foreach ($candidates as $candidate) {
            $query = $candidate['query'];
            $cacheKey = 'geo:nominatim:v1:'.sha1(mb_strtolower($query));

            $hit = Cache::get($cacheKey);
            if ($hit === 'NONE') {
                continue;
            }
            if (is_array($hit) && isset($hit['lat'], $hit['lng'])) {
                return [
                    'lat' => (float) $hit['lat'],
                    'lng' => (float) $hit['lng'],
                    'area_level' => $candidate['level'],
                ];
            }

            try {
                $response = Http::withHeaders([
                    'User-Agent' => self::NOMINATIM_USER_AGENT,
                    'Accept-Language' => 'id,en',
                ])
                    ->timeout(5)
                    ->get('https://nominatim.openstreetmap.org/search', [
                        'q' => $query,
                        'format' => 'json',
                        'limit' => 1,
                        'countrycodes' => 'id',
                    ]);

                if ($response->successful()) {
                    $first = $response->json('0');
                    if (is_array($first) && isset($first['lat'], $first['lon']) && $this->isValidCoord((float) $first['lat'], (float) $first['lon'])) {
                        $coords = [
                            'lat' => (float) $first['lat'],
                            'lng' => (float) $first['lon'],
                        ];
                        Cache::forever($cacheKey, $coords);

                        return [
                            'lat' => $coords['lat'],
                            'lng' => $coords['lng'],
                            'area_level' => $candidate['level'],
                        ];
                    }
                    Cache::put($cacheKey, 'NONE', now()->addDays(7));
                }
            } catch (\Throwable $e) {
                Log::debug('Nominatim geocode skipped: '.$e->getMessage());
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $stop
     * @return array<string, mixed>
     */
    protected function resolveSingleStop(array $stop): array
    {
        $stopKey = (string) ($stop['stopKey'] ?? '');
        $kind = (string) ($stop['kind'] ?? 'delivery');
        $entityId = $stop['entity_id'] ?? null;

        // 1. Koordinat langsung dari payload
        if (isset($stop['lat'], $stop['lng']) && is_numeric($stop['lat']) && is_numeric($stop['lng']) && $this->isValidCoord((float) $stop['lat'], (float) $stop['lng'])) {
            return [
                'stopKey' => $stopKey,
                'lat' => (float) $stop['lat'],
                'lng' => (float) $stop['lng'],
                'precision' => 'exact',
                'precision_label' => 'Pin Akurat',
            ];
        }

        // 2. Cek model database (koordinat tersimpan atau maps_url)
        $model = $this->findLocationModel($kind, $entityId);
        $mapsUrl = trim((string) ($stop['maps_url'] ?? ''));

        if ($model) {
            if ($model->latitude !== null && $model->longitude !== null && $this->isValidCoord((float) $model->latitude, (float) $model->longitude)) {
                return [
                    'stopKey' => $stopKey,
                    'lat' => (float) $model->latitude,
                    'lng' => (float) $model->longitude,
                    'precision' => 'exact',
                    'precision_label' => 'Pin Akurat',
                ];
            }

            if ($mapsUrl === '') {
                $mapsUrl = trim((string) ($kind === 'delivery' ? ($model->recipient_maps_url ?? '') : ($model->maps_url ?? '')));
            }
        }

        // 3. Ekstrak dari link Google Maps / Sharelok jika tersedia
        if ($mapsUrl !== '') {
            $extracted = $this->extractCoordinatesFromMapsUrl($mapsUrl);
            if ($extracted !== null) {
                if ($model) {
                    $model->forceFill([
                        'latitude' => $extracted['lat'],
                        'longitude' => $extracted['lng'],
                    ])->saveQuietly();
                }

                return [
                    'stopKey' => $stopKey,
                    'lat' => $extracted['lat'],
                    'lng' => $extracted['lng'],
                    'precision' => 'exact',
                    'precision_label' => 'Pin Sharelok',
                ];
            }
        }

        // 4. Fallback ke wilayah (kelurahan -> kecamatan -> kota)
        $area = $this->geocodeRegionFallback($stop);
        if ($area !== null) {
            $levelText = match ($area['area_level']) {
                'kelurahan' => 'Perkiraan Kelurahan',
                'kecamatan' => 'Perkiraan Kecamatan',
                'kota' => 'Perkiraan Kota/Kab',
                default => 'Perkiraan Wilayah',
            };

            return [
                'stopKey' => $stopKey,
                'lat' => $area['lat'],
                'lng' => $area['lng'],
                'precision' => 'area',
                'precision_label' => $levelText,
            ];
        }

        return [
            'stopKey' => $stopKey,
            'lat' => null,
            'lng' => null,
            'precision' => 'unresolved',
            'precision_label' => 'Lokasi belum ditemukan',
        ];
    }

    protected function findLocationModel(string $kind, mixed $entityId): Sender|Shipment|Warehouse|null
    {
        if (! is_numeric($entityId)) {
            return null;
        }

        $id = (int) $entityId;

        return match ($kind) {
            'pickup' => Sender::withoutGlobalScope('expedition')->find($id),
            'warehouse_drop' => Warehouse::withoutGlobalScope('expedition')->find($id),
            default => Shipment::withoutGlobalScope('expedition')->find($id),
        };
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    protected function parseCoordsFromUrlString(string $url): ?array
    {
        $decoded = urldecode($url);

        // Prioritas 1: koordinat pin sebenarnya (!3dLAT!4dLNG)
        if (preg_match('/!3d(-?\d+(?:\.\d+)?)!4d(-?\d+(?:\.\d+)?)/', $decoded, $m)) {
            $lat = (float) $m[1];
            $lng = (float) $m[2];
            if ($this->isValidCoord($lat, $lng)) {
                return ['lat' => $lat, 'lng' => $lng];
            }
        }

        // Prioritas 2: parameter query q=lat,lng / query=lat,lng / ll=lat,lng / center=lat,lng
        if (preg_match('/[?&](?:q|query|ll|center)=(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/', $decoded, $m)) {
            $lat = (float) $m[1];
            $lng = (float) $m[2];
            if ($this->isValidCoord($lat, $lng)) {
                return ['lat' => $lat, 'lng' => $lng];
            }
        }

        // Prioritas 3: @lat,lng di path Google Maps
        if (preg_match('/@(-?\d+\.\d+),(-?\d+\.\d+)/', $decoded, $m)) {
            $lat = (float) $m[1];
            $lng = (float) $m[2];
            if ($this->isValidCoord($lat, $lng)) {
                return ['lat' => $lat, 'lng' => $lng];
            }
        }

        return null;
    }

    /**
     * Geser sedikit marker perkiraan area yang jatuh di titik persis sama agar tetap bisa diklik terpisah.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    protected function spreadOverlappingAreaMarkers(array $items): array
    {
        $seen = [];

        foreach ($items as $idx => $item) {
            if (($item['lat'] ?? null) === null || ($item['lng'] ?? null) === null) {
                continue;
            }

            $key = round((float) $item['lat'], 5).','.round((float) $item['lng'], 5);
            $count = $seen[$key] ?? 0;
            $seen[$key] = $count + 1;

            if ($count > 0 && ($item['precision'] ?? '') === 'area') {
                $angle = ($count * 2 * M_PI) / 6;
                $radius = 0.0008 * (1 + floor(($count - 1) / 6));
                $items[$idx]['lat'] = round((float) $item['lat'] + ($radius * sin($angle)), 7);
                $items[$idx]['lng'] = round((float) $item['lng'] + ($radius * cos($angle)), 7);
            }
        }

        return $items;
    }

    protected function cleanRegionName(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['name'] ?? null;
        }
        $str = trim((string) $value);
        if ($str === '' || $str === '-') {
            return null;
        }

        return ucwords(mb_strtolower($str));
    }

    protected function isValidCoord(float $lat, float $lng): bool
    {
        return $lat >= -90 && $lat <= 90 && $lng >= -180 && $lng <= 180 && ($lat != 0.0 || $lng != 0.0);
    }
}
