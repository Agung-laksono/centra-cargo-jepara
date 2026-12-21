<?php

namespace App\Http\Controllers;

use App\Events\FinanceUpdated;
use App\Models\Sender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class SenderController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'business_name' => 'required|string|max:255',
            'owner_name' => 'nullable|string|max:255',
            'phone' => 'required|string|max:50',
            'address' => 'nullable|string|max:1000',
            'province' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'district' => 'nullable|string|max:255',
            'village' => 'nullable|string|max:255',
            'maps_url' => 'nullable|string|max:500',
            'bank_name' => 'nullable|string|max:100',
            'bank_account_number' => 'nullable|string|max:100',
            'bank_account_name' => 'nullable|string|max:255',
        ]);

        $sender = Sender::create($validated);

        return back()->with([
            'success' => 'Data Pengirim berhasil ditambahkan!',
            'created_sender' => [
                'id' => $sender->id,
                'business_name' => $sender->business_name,
                'phone' => $sender->phone,
            ],
        ]);
    }

    public function updateBank(Request $request, Sender $sender): RedirectResponse
    {
        $validated = $request->validate([
            'bank_name' => 'nullable|string|max:100',
            'bank_account_number' => 'nullable|string|max:100',
            'bank_account_name' => 'nullable|string|max:255',
        ]);

        $sender->update($validated);

        try {
            broadcast(new FinanceUpdated('bank_updated', $sender->expedition_id ?? auth()->user()?->expedition_id, "Rekening {$sender->business_name} diperbarui."));
        } catch (\Throwable $e) {
            Log::warning('Broadcast FinanceUpdated (updateBank) failed: '.$e->getMessage());
        }

        return back()->with('success', "Data rekening pengirim {$sender->business_name} berhasil diperbarui.");
    }
}
