<?php

namespace App\Http\Controllers;

use App\Models\Manifest;
use App\Services\RouteGeocodingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DriverRouteMapController extends Controller
{
    public function resolve(Request $request, RouteGeocodingService $geocodingService): JsonResponse
    {
        $user = $request->user();
        $token = trim((string) $request->input('token', ''));

        if (! $user && $token === '') {
            return response()->json(['message' => 'Akses peta rute tidak diizinkan.'], 401);
        }

        if (! $user && $token !== '') {
            $hasValidManifest = Manifest::withoutGlobalScope('expedition')
                ->where('magic_link_token', $token)
                ->exists();

            if (! $hasValidManifest) {
                return response()->json(['message' => 'Token surat jalan tidak valid.'], 403);
            }
        }

        $validated = $request->validate([
            'stops' => 'required|array|min:1|max:60',
            'stops.*.stopKey' => 'required|string|max:120',
            'stops.*.kind' => 'required|in:pickup,delivery,warehouse_drop',
            'stops.*.entity_id' => 'nullable',
            'stops.*.lat' => 'nullable|numeric',
            'stops.*.lng' => 'nullable|numeric',
            'stops.*.maps_url' => 'nullable|string|max:1000',
            'stops.*.village' => 'nullable|string|max:255',
            'stops.*.district' => 'nullable|string|max:255',
            'stops.*.city' => 'nullable|string|max:255',
            'stops.*.province' => 'nullable|string|max:255',
            'stops.*.address' => 'nullable|string|max:1000',
            'driver_location' => 'nullable|array',
            'driver_location.lat' => 'nullable|numeric',
            'driver_location.lng' => 'nullable|numeric',
        ]);

        $resolvedStops = $geocodingService->resolveStops($validated['stops']);

        return response()->json([
            'stops' => $resolvedStops,
        ]);
    }
}
