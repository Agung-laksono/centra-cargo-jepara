<?php

namespace App\Http\Controllers;

use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class WarehouseController extends Controller
{
    public function index()
    {
        $warehouses = Warehouse::all();

        return Inertia::render('Settings/Warehouses', [
            'warehouses' => $warehouses,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'nullable|in:MAIN,DROP',
            'city' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:255',
            'maps_url' => 'nullable|url|max:1000',
        ]);

        $requestedType = $validated['type'] ?? null;

        $warehouse = DB::transaction(function () use ($validated, $requestedType) {
            if ($requestedType === Warehouse::TYPE_MAIN) {
                Warehouse::where('type', Warehouse::TYPE_MAIN)
                    ->update(['type' => Warehouse::TYPE_DROP]);
            }

            return Warehouse::create($validated);
        });

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Gudang berhasil ditambahkan.',
                'warehouse' => $warehouse,
            ]);
        }

        return back()->with('success', 'Gudang berhasil ditambahkan.')->with('new_warehouse', $warehouse);
    }

    public function update(Request $request, Warehouse $warehouse)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'nullable|in:MAIN,DROP',
            'city' => 'required|string|max:255',
            'address' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:255',
            'maps_url' => 'nullable|url|max:1000',
        ]);

        DB::transaction(function () use ($warehouse, $validated) {
            if (($validated['type'] ?? null) === Warehouse::TYPE_MAIN) {
                Warehouse::where('id', '!=', $warehouse->id)
                    ->where('type', Warehouse::TYPE_MAIN)
                    ->update(['type' => Warehouse::TYPE_DROP]);
            }

            $warehouse->update($validated);
        });

        return back()->with('success', 'Gudang berhasil diperbarui.');
    }

    public function destroy(Warehouse $warehouse)
    {
        $warehouse->delete();

        return back()->with('success', 'Gudang berhasil dihapus.');
    }
}
