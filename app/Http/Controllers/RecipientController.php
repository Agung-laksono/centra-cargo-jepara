<?php

namespace App\Http\Controllers;

use App\Models\Recipient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecipientController extends Controller
{
    public function update(Request $request, Recipient $recipient): JsonResponse
    {
        $user = $request->user();
        if ($user?->expedition_id && $recipient->expedition_id && $recipient->expedition_id !== $user->expedition_id) {
            abort(403);
        }

        $validated = $request->validate([
            'recipient_name' => 'required|string|max:255',
            'recipient_phone' => 'required|string|max:50',
            'destination_province' => 'required|array',
            'destination_city' => 'required|array',
            'destination_district' => 'required|array',
            'destination_village' => 'nullable|string|max:255',
            'recipient_address' => 'nullable|string|max:1000',
            'recipient_maps_url' => 'nullable|string|max:1000',
        ]);

        $name = trim($validated['recipient_name']);
        $phone = trim($validated['recipient_phone']);
        $address = trim((string) ($validated['recipient_address'] ?? ''));

        $recipient->update([
            'name' => $name,
            'phone' => $phone,
            'normalized_phone' => Recipient::normalizePhone($phone),
            'address' => $address,
            'address_hash' => Recipient::computeAddressHash(
                $address,
                $validated['destination_district'],
                $validated['destination_city'],
            ),
            'maps_url' => filled($validated['recipient_maps_url'] ?? null) ? trim((string) $validated['recipient_maps_url']) : null,
            'destination_province' => $validated['destination_province'],
            'destination_city' => $validated['destination_city'],
            'destination_district' => $validated['destination_district'],
            'destination_village' => $validated['destination_village'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Data Master Penerima berhasil diperbarui.',
            'recipient' => $recipient->fresh()->toOptionArray(),
        ]);
    }
}
