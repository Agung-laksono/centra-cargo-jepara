<?php

namespace App\Http\Controllers;

use App\Models\Sender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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
}
