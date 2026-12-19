<?php

namespace App\Http\Controllers;

use App\Events\ManifestHandshaked;
use App\Events\PartnershipRequested;
use App\Events\PartnershipStatusUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\DriverVehicle;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;

class DriverOnboardingController extends Controller
{
    /**
     * Tampilkan formulir pendaftaran mandiri supir.
     */
    public function create(Request $request)
    {
        if (Auth::check()) {
            return redirect()->route('dashboard');
        }

        $token = $request->query('token');
        $expedition = null;
        if ($token) {
            $expedition = Expedition::where('partnership_token', $token)->first();
        }

        return Inertia::render('Auth/RegisterDriver', [
            'pairingToken' => $token,
            'expedition' => $expedition ? [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
            ] : null,
        ]);
    }

    /**
     * Simpan pendaftaran supir baru secara mandiri.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'required|string|max:25',
            'nik' => 'required|string|max:32',
            'ktp_photo' => 'required|image|max:5120',
            'selfie_photo' => 'required|image|max:5120',
            'vehicle_name' => 'required|string|max:255',
            'extra_vehicles' => 'nullable|array',
            'extra_vehicles.*' => 'nullable|string|max:255',
            'role' => 'required|in:DRIVER_LINTAS,DRIVER_PICKUP',
            'password' => 'required|string|min:6|confirmed',
            'pairing_token' => 'nullable|string',
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'phone.required' => 'Nomor WhatsApp / HP wajib diisi.',
            'nik.required' => 'NIK / Nomor KTP wajib diisi.',
            'ktp_photo.required' => 'Foto KTP / SIM wajib diambil.',
            'ktp_photo.image' => 'File KTP harus berupa gambar.',
            'ktp_photo.max' => 'Ukuran foto KTP maksimal 5 MB.',
            'selfie_photo.required' => 'Foto selfie memegang KTP / SIM wajib diambil.',
            'selfie_photo.image' => 'File selfie pegang KTP harus berupa gambar.',
            'selfie_photo.max' => 'Ukuran foto selfie pegang KTP maksimal 5 MB.',
            'vehicle_name.required' => 'Jenis & nomor plat armada wajib diisi.',
            'password.min' => 'Kata sandi / PIN minimal 6 karakter.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        $cleanPhone = preg_replace('/\D/', '', $request->phone);
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '62'.substr($cleanPhone, 1);
        }

        $email = $request->email;
        if (! $email) {
            $email = $cleanPhone.'@supir.cargo';
        }

        // Cek apakah nomor atau email sudah terdaftar di users
        $existingUser = User::where('email', $email)
            ->orWhere('phone', $request->phone)
            ->orWhere('phone', $cleanPhone)
            ->first();

        if ($existingUser) {
            return back()->withErrors(['phone' => 'Nomor HP atau email ini sudah terdaftar. Silakan langsung masuk.']);
        }

        // Cari ekspedisi jika menyertakan token pairing
        $expedition = null;
        if ($request->filled('pairing_token')) {
            $expedition = Expedition::where('partnership_token', $request->pairing_token)->first();
        }

        // Buat user akun login
        $user = User::create([
            'name' => $request->name,
            'email' => $email,
            'phone' => $request->phone,
            'password' => Hash::make($request->password),
            'role' => $request->role,
            'expedition_id' => $expedition?->id,
        ]);

        $ktpPhotoPath = $request->file('ktp_photo')->store('driver-kyc/ktp', 'public');
        $selfiePhotoPath = $request->file('selfie_photo')->store('driver-kyc/selfie', 'public');

        // Buat data profil driver
        $driver = Driver::create([
            'name' => $request->name,
            'phone_number' => $request->phone,
            'nik' => trim($request->nik),
            'ktp_photo_path' => $ktpPhotoPath,
            'selfie_photo_path' => $selfiePhotoPath,
            'kyc_status' => 'PENDING',
            'vehicle_name' => $request->vehicle_name,
            'user_id' => $user->id,
            'expedition_id' => $expedition?->id,
        ]);

        // Simpan armada utama & armada tambahan jika ada
        DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'name' => trim($request->vehicle_name),
            'is_active' => true,
        ]);

        foreach ((array) $request->input('extra_vehicles', []) as $extraName) {
            $trimmed = trim((string) $extraName);
            if ($trimmed !== '' && $trimmed !== trim($request->vehicle_name)) {
                DriverVehicle::create([
                    'driver_id' => $driver->id,
                    'user_id' => $user->id,
                    'name' => $trimmed,
                    'is_active' => false,
                ]);
            }
        }

        // Buat relasi kemitraan jika mendaftar lewat pairing token ekspedisi (Menunggu persetujuan gudang)
        if ($expedition) {
            $partnership = DriverExpedition::create([
                'driver_id' => $driver->id,
                'user_id' => $user->id,
                'expedition_id' => $expedition->id,
                'role' => $user->role,
                'status' => 'PENDING',
                'handshake_code' => $expedition->partnership_token,
                'partnered_at' => null,
            ]);

            try {
                broadcast(new PartnershipRequested($partnership));
                app(FcmService::class)->sendToExpeditionAdmins(
                    $expedition->id,
                    'Permohonan Kemitraan Baru',
                    "{$driver->name} ({$driver->vehicle_name}) mengajukan kemitraan supir.",
                    ['url' => '/dashboard', 'type' => 'partnership_requested']
                );
            } catch (\Throwable $e) {
                Log::warning('Broadcast PartnershipRequested failed: '.$e->getMessage());
            }
        }

        // Otomatis login supir
        Auth::login($user, remember: true);

        // Arahkan ke antarmuka operasional sesuai peran
        $redirectUrl = $user->role === 'DRIVER_PICKUP' ? '/supir/pickup' : '/supir/lintas';

        return redirect($redirectUrl)->with('success', 'Pendaftaran mandiri berhasil! Permohonan kemitraan dikirim ke '.($expedition ? $expedition->name : 'pusat').'.');
    }

    /**
     * Ambil daftar ekspedisi mitra untuk supir yang sedang aktif.
     */
    public function getPartnerships(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['partnerships' => []], 401);
        }

        $driver = $this->resolveDriver($user);
        if (! $driver) {
            return response()->json(['partnerships' => [], 'vehicles' => []]);
        }

        $driver->syncInitialVehicle();

        $partnerships = $driver->partnerExpeditions()
            ->select(
                'expeditions.id',
                'expeditions.name',
                'expeditions.phone',
                'expeditions.address',
                'expeditions.theme_color',
                'driver_expeditions.id as partnership_id',
                'driver_expeditions.partnered_at',
                'driver_expeditions.status'
            )
            ->get();

        return response()->json([
            'driver' => [
                'id' => $driver->id,
                'name' => $driver->name,
                'vehicle_name' => $driver->vehicle_name,
                'phone' => $driver->phone_number,
                'nik' => $driver->nik,
                'kyc_status' => $driver->kyc_status,
                'ktp_photo_url' => $driver->ktp_photo_path ? Storage::disk('public')->url($driver->ktp_photo_path) : null,
                'selfie_photo_url' => $driver->selfie_photo_path ? Storage::disk('public')->url($driver->selfie_photo_path) : null,
            ],
            'vehicles' => $driver->vehicles()->get(['id', 'name', 'is_active']),
            'partnerships' => $partnerships,
        ]);
    }

    /**
     * Handshake scan: hubungkan supir dengan ekspedisi via scan QR / token.
     */
    public function connectHandshake(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah. Silakan masuk terlebih dahulu.'], 401);
        }

        $driver = $this->resolveDriver($user);
        if (! $driver) {
            $driver = Driver::create([
                'name' => $user->name,
                'phone_number' => $user->phone,
                'vehicle_name' => 'Armada '.$user->name,
                'user_id' => $user->id,
            ]);
        }

        // Parsing token (bisa berupa teks kode raw 'EXP-XXXX' atau URL utuh '...token=EXP-XXXX')
        $rawToken = trim($request->token);
        if (str_contains($rawToken, 'token=')) {
            $parsedUrl = parse_url($rawToken);
            parse_str($parsedUrl['query'] ?? '', $query);
            $rawToken = $query['token'] ?? $rawToken;
        }

        $expedition = Expedition::where('partnership_token', $rawToken)
            ->orWhere('partnership_token', strtoupper($rawToken))
            ->orWhere('receipt_code', strtoupper($rawToken))
            ->orWhere('id', is_numeric($rawToken) ? (int) $rawToken : -1)
            ->first();

        if (! $expedition) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode atau QR Kemitraan tidak cocok atau sudah kadaluarsa (di-reset). Silakan minta QR terbaru di gudang ekspedisi.',
            ], 404);
        }

        // Cek apakah sudah pernah bermitra
        $existing = DriverExpedition::where('driver_id', $driver->id)
            ->where('expedition_id', $expedition->id)
            ->first();

        if ($existing) {
            if ($existing->status === 'ACTIVE') {
                return response()->json([
                    'status' => 'success',
                    'message' => 'Armada Anda sudah terdaftar sebagai mitra aktif di '.$expedition->name.'.',
                    'expedition' => $expedition,
                ]);
            }

            if ($existing->status === 'PENDING') {
                return response()->json([
                    'status' => 'pending',
                    'message' => 'Permohonan kemitraan Anda masih menunggu persetujuan dari petugas gudang '.$expedition->name.'.',
                    'expedition' => $expedition,
                ]);
            }

            // Jika status REJECTED atau INACTIVE, ajukan ulang ke status PENDING
            $existing->update([
                'status' => 'PENDING',
                'handshake_code' => $expedition->partnership_token,
                'updated_at' => now(),
            ]);

            try {
                broadcast(new PartnershipRequested($existing));
                app(FcmService::class)->sendToExpeditionAdmins(
                    $expedition->id,
                    'Permohonan Kemitraan Supir',
                    "{$driver->name} ({$driver->vehicle_name}) mengajukan ulang kemitraan.",
                    ['url' => '/dashboard', 'type' => 'partnership_requested']
                );
            } catch (\Throwable $e) {
                Log::warning('Broadcast PartnershipRequested failed: '.$e->getMessage());
            }

            return response()->json([
                'status' => 'pending',
                'message' => 'Permohonan kemitraan berhasil diajukan ulang ke gudang '.$expedition->name.'. Menunggu persetujuan staf.',
                'expedition' => $expedition,
            ]);
        }

        // Buat relasi kemitraan baru dengan status PENDING
        $partnership = DriverExpedition::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'expedition_id' => $expedition->id,
            'role' => $user->role ?: 'DRIVER_LINTAS',
            'status' => 'PENDING',
            'handshake_code' => $expedition->partnership_token,
            'partnered_at' => null,
        ]);

        try {
            broadcast(new PartnershipRequested($partnership));
            app(FcmService::class)->sendToExpeditionAdmins(
                $expedition->id,
                'Permohonan Kemitraan Baru',
                "{$driver->name} ({$driver->vehicle_name}) mengajukan kemitraan supir.",
                ['url' => '/dashboard', 'type' => 'partnership_requested']
            );
        } catch (\Throwable $e) {
            Log::warning('Broadcast PartnershipRequested failed: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'pending',
            'message' => 'Permohonan kemitraan terkirim ke '.$expedition->name.'! Menunggu verifikasi dan persetujuan staf gudang.',
            'expedition' => [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
                'theme_color' => $expedition->theme_color,
            ],
        ]);
    }

    /**
     * Handshake Manifest: Supir mengambil / mengklaim surat jalan (manifest) via scan QR atau kode.
     */
    public function claimManifest(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $rawToken = trim($request->token);
        if (str_contains($rawToken, 'token=')) {
            $parsedUrl = parse_url($rawToken);
            parse_str($parsedUrl['query'] ?? '', $query);
            $rawToken = $query['token'] ?? $rawToken;
        }

        $user = Auth::user();

        // Cari manifest berdasarkan token asli, ID numerik, atau prefix MNF- / PICKUP-
        $cleanId = preg_replace('/\D/', '', $rawToken);
        $manifest = Manifest::with(['expedition', 'driver.user'])
            ->where('magic_link_token', $rawToken)
            ->orWhere('id', is_numeric($rawToken) ? (int) $rawToken : ($cleanId ? (int) $cleanId : -1))
            ->first();

        // Jika belum ketemu, cek apakah supir men-scan barcode koli atau nomor resi yang tertera di surat jalan
        if (! $manifest) {
            $koli = Koli::where('barcode_id', $rawToken)
                ->orWhereHas('shipment', function ($q) use ($rawToken) {
                    $q->where('tracking_number', $rawToken);
                })->first();

            if ($koli) {
                $manifest = $koli->manifests()
                    ->with(['expedition', 'driver.user'])
                    ->whereNotIn('status', ['SELESAI', 'COMPLETED', 'CANCELLED'])
                    ->latest('id')
                    ->first();
            }
        }

        if (! $manifest) {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan (Manifest) tidak ditemukan. Pastikan QR code atau kode yang di-scan sesuai.',
            ], 404);
        }

        // Jika user belum login, coba hubungkan dari supir yang ada pada manifest
        if (! $user && $manifest->driver) {
            $user = $manifest->driver->user;
            if (! $user && $manifest->driver->phone_number) {
                $cleanPhone = preg_replace('/\D/', '', $manifest->driver->phone_number);
                $email = ($cleanPhone ?: 'driver'.$manifest->driver->id).'@supir.cargo';
                $user = User::firstOrCreate(
                    ['email' => $email],
                    [
                        'name' => $manifest->driver->name,
                        'phone' => $manifest->driver->phone_number,
                        'password' => Hash::make(Str::random(16)),
                        'role' => $manifest->manifest_type === 'PICKUP' ? 'DRIVER_PICKUP' : 'DRIVER_LINTAS',
                        'expedition_id' => $manifest->expedition_id,
                    ]
                );
                $manifest->driver->update(['user_id' => $user->id]);
            }
            if ($user) {
                Auth::login($user, remember: true);
            }
        }

        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah. Silakan masuk terlebih dahulu.'], 401);
        }

        $driver = $this->resolveDriver($user);
        if (! $driver) {
            $driver = Driver::create([
                'name' => $user->name,
                'phone_number' => $user->phone,
                'vehicle_name' => 'Armada '.$user->name,
                'user_id' => $user->id,
            ]);
        }

        if ($manifest->status === 'SELESAI' || $manifest->status === 'COMPLETED' || $manifest->status === 'CANCELLED') {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan #'.$manifest->id.' sudah selesai atau dibatalkan.',
            ], 422);
        }

        // Cek apakah manifest ini sebelumnya sudah ditugaskan ke supir lain
        if ($manifest->driver_id && $manifest->driver_id !== $driver->id) {
            $existingDriver = $manifest->driver;
            $forceReassign = $request->boolean('force_reassign');

            if (! $forceReassign) {
                $docName = $manifest->manifest_type === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
                $existingDriverName = $existingDriver?->name ?? 'Supir Lain';
                $existingVehicle = $existingDriver?->vehicle_name ?? 'Armada Terdaftar';

                return response()->json([
                    'status' => 'confirm_reassign',
                    'message' => "{$docName} #{$manifest->id} sebelumnya ditugaskan ke {$existingDriverName} ({$existingVehicle}). Apakah Anda ingin mengambil alih tugas ini?",
                    'current_driver' => [
                        'name' => $existingDriverName,
                        'vehicle_name' => $existingVehicle,
                    ],
                    'manifest' => [
                        'id' => $manifest->id,
                        'manifest_type' => $manifest->manifest_type,
                        'token' => $manifest->magic_link_token,
                    ],
                ], 200);
            }
        }

        // Pasangkan supir dengan manifest ini (Handshake!)
        $driver->syncInitialVehicle();
        $manifest->driver_id = $driver->id;
        if (blank($manifest->vehicle_name)) {
            $manifest->vehicle_name = $driver->vehicle_name;
        }
        if (in_array($manifest->status, ['DRAFT', 'PREPARING', 'PENDING', 'STANDBY'])) {
            $manifest->status = 'IN_TRANSIT';
        }
        $manifest->save();

        // Broadcast event real-time handshake ke gudang / dashboard
        try {
            broadcast(new ManifestHandshaked($manifest->fresh(['driver', 'expedition'])));
            if ($manifest->expedition_id) {
                app(FcmService::class)->sendToExpeditionAdmins(
                    $manifest->expedition_id,
                    'Surat Jalan Diterima Supir',
                    "Surat Jalan #{$manifest->id} diterima oleh {$driver->name}.",
                    ['url' => '/manifest', 'type' => 'manifest_handshaked']
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Broadcast ManifestHandshaked failed: '.$e->getMessage());
        }

        // Pastikan relasi kemitraan supir dengan ekspedisi pemilik surat jalan ini otomatis terhubung/aktif
        if ($manifest->expedition_id) {
            DriverExpedition::firstOrCreate(
                [
                    'driver_id' => $driver->id,
                    'expedition_id' => $manifest->expedition_id,
                ],
                [
                    'user_id' => $user->id,
                    'role' => $manifest->manifest_type === 'PICKUP' ? 'DRIVER_PICKUP' : 'DRIVER_LINTAS',
                    'status' => 'ACTIVE',
                    'partnered_at' => now(),
                ]
            );
        }

        $redirectUrl = $manifest->manifest_type === 'PICKUP'
            ? '/supir/pickup?token='.$manifest->magic_link_token
            : '/supir/lintas?token='.$manifest->magic_link_token;

        $expeditionName = $manifest->expedition?->name ?? 'Gudang Ekspedisi';

        return response()->json([
            'status' => 'success',
            'message' => "Surat Jalan #{$manifest->id} berhasil diambil dari {$expeditionName}! Membuka daftar muatan...",
            'redirect_url' => $redirectUrl,
            'manifest' => [
                'id' => $manifest->id,
                'status' => $manifest->status,
                'manifest_type' => $manifest->manifest_type,
                'expedition_name' => $expeditionName,
                'token' => $manifest->magic_link_token,
            ],
        ]);
    }

    /**
     * Dapatkan data QR Kemitraan ekspedisi dan ringkasan permohonan supir.
     */
    public function getExpeditionQr(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error'], 401);
        }

        $expedition = $this->resolveExpeditionForUser($user, $request->query('expedition_id'));

        if (! $expedition) {
            return response()->json(['status' => 'error', 'message' => 'Data ekspedisi tidak ditemukan.'], 404);
        }

        // Buat token jika belum ada
        if (! $expedition->partnership_token) {
            $expedition->partnership_token = 'EXP-'.strtoupper(Str::random(8));
            $expedition->save();
        }

        $qrValue = route('register.driver', ['token' => $expedition->partnership_token]);

        $pendingCount = DriverExpedition::where('expedition_id', $expedition->id)->where('status', 'PENDING')->count();
        $activeCount = DriverExpedition::where('expedition_id', $expedition->id)->where('status', 'ACTIVE')->count();

        return response()->json([
            'status' => 'success',
            'expedition' => [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
                'partnership_token' => $expedition->partnership_token,
                'qr_value' => $qrValue,
            ],
            'stats' => [
                'pending_count' => $pendingCount,
                'active_count' => $activeCount,
            ],
        ]);
    }

    /**
     * Perbarui / Reset Kode QR Kemitraan ekspedisi.
     * Kode lama tidak bisa lagi di-scan, sedangkan supir yang sudah terhubung tetap aman.
     */
    public function resetExpeditionQr(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }

        $expedition = $this->resolveExpeditionForUser($user, $request->input('expedition_id'));
        if (! $expedition) {
            return response()->json(['status' => 'error', 'message' => 'Ekspedisi tidak ditemukan.'], 404);
        }

        // Buat token baru yang unik
        do {
            $newToken = 'EXP-'.strtoupper(Str::random(8));
        } while (Expedition::where('partnership_token', $newToken)->exists());

        $expedition->partnership_token = $newToken;
        $expedition->save();

        $qrValue = route('register.driver', ['token' => $expedition->partnership_token]);

        return response()->json([
            'status' => 'success',
            'message' => 'Kode QR Kemitraan berhasil diperbarui! QR atau poster lama tidak dapat digunakan lagi oleh pendaftar baru.',
            'expedition' => [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
                'partnership_token' => $expedition->partnership_token,
                'qr_value' => $qrValue,
            ],
        ]);
    }

    /**
     * Ambil daftar permohonan kemitraan supir (Pending, Aktif, Ditolak).
     */
    public function getPartnerRequests(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }

        $expedition = $this->resolveExpeditionForUser($user, $request->query('expedition_id'));
        if (! $expedition) {
            return response()->json(['status' => 'error', 'message' => 'Ekspedisi tidak ditemukan.'], 404);
        }

        $partnerships = DriverExpedition::where('expedition_id', $expedition->id)
            ->with(['driver', 'user'])
            ->orderByRaw("CASE WHEN status = 'PENDING' THEN 1 WHEN status = 'ACTIVE' THEN 2 WHEN status = 'INACTIVE' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($p) {
                $driverName = $p->driver?->name ?? $p->user?->name ?? 'Supir Armada';
                $phone = $p->driver?->phone_number ?? $p->user?->phone ?? '-';
                $vehicle = $p->driver?->vehicle_name ?? 'Armada Standar';

                // Format wa link jika ada nomor
                $cleanPhone = preg_replace('/\D/', '', $phone);
                if (str_starts_with($cleanPhone, '0')) {
                    $cleanPhone = '62'.substr($cleanPhone, 1);
                }
                $waUrl = $cleanPhone ? "https://wa.me/{$cleanPhone}" : null;

                return [
                    'id' => $p->id,
                    'driver_id' => $p->driver_id,
                    'user_id' => $p->user_id,
                    'name' => $driverName,
                    'phone' => $phone,
                    'wa_url' => $waUrl,
                    'nik' => $p->driver?->nik,
                    'kyc_status' => $p->driver?->kyc_status ?? 'PENDING',
                    'ktp_photo_url' => $p->driver?->ktp_photo_path ? Storage::disk('public')->url($p->driver->ktp_photo_path) : null,
                    'selfie_photo_url' => $p->driver?->selfie_photo_path ? Storage::disk('public')->url($p->driver->selfie_photo_path) : null,
                    'vehicle_name' => $vehicle,
                    'role' => $p->role,
                    'role_label' => $p->role === 'DRIVER_PICKUP' ? 'Supir Jemput (Lokal)' : 'Supir Pengantaran (Gudang / Konsumen)',
                    'status' => $p->status,
                    'created_at' => $p->created_at ? $p->created_at->format('d/m/Y H:i') : '-',
                    'created_at_human' => $p->created_at ? $p->created_at->diffForHumans() : '-',
                    'partnered_at' => $p->partnered_at ? $p->partnered_at->format('d/m/Y H:i') : null,
                ];
            });

        $pendingCount = $partnerships->where('status', 'PENDING')->count();
        $activeCount = $partnerships->where('status', 'ACTIVE')->count();

        return response()->json([
            'status' => 'success',
            'expedition' => [
                'id' => $expedition->id,
                'name' => $expedition->name,
            ],
            'requests' => $partnerships,
            'stats' => [
                'total' => $partnerships->count(),
                'pending_count' => $pendingCount,
                'active_count' => $activeCount,
            ],
        ]);
    }

    /**
     * Setujui (Approve), Tolak (Reject), atau Nonaktifkan (Inactive) kemitraan supir.
     */
    public function updatePartnerStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'required|in:ACTIVE,REJECTED,INACTIVE,PENDING',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }

        $partnership = DriverExpedition::with(['driver', 'user', 'expedition'])->findOrFail($id);

        // Pastikan user memiliki otoritas terhadap ekspedisi ini (Super Admin atau staf ekspedisi bersangkutan)
        $isAuthorized = ($user->expedition_id === null) || ($user->expedition_id === $partnership->expedition_id);
        if (! $isAuthorized) {
            return response()->json(['status' => 'error', 'message' => 'Anda tidak memiliki hak akses untuk ekspedisi ini.'], 403);
        }

        $newStatus = $request->input('status');
        $partnership->status = $newStatus;

        if ($newStatus === 'ACTIVE') {
            $partnership->partnered_at = now();

            // Set default expedition supir jika belum punya
            if ($partnership->user && ! $partnership->user->expedition_id) {
                $partnership->user->update(['expedition_id' => $partnership->expedition_id]);
            }
            if ($partnership->driver) {
                $driverUpdates = ['kyc_status' => 'VERIFIED'];
                if (! $partnership->driver->expedition_id) {
                    $driverUpdates['expedition_id'] = $partnership->expedition_id;
                }
                $partnership->driver->update($driverUpdates);
            }
        } elseif ($newStatus === 'REJECTED' && $partnership->driver && $partnership->driver->kyc_status === 'PENDING') {
            $partnership->driver->update(['kyc_status' => 'REJECTED']);
        }

        $partnership->save();

        try {
            broadcast(new PartnershipStatusUpdated($partnership));
            if ($partnership->driver) {
                $expName = $partnership->expedition?->name ?? 'Ekspedisi';
                $msg = $newStatus === 'ACTIVE'
                    ? "Selamat! Kemitraan Anda dengan {$expName} telah disetujui."
                    : "Status kemitraan Anda dengan {$expName} diperbarui menjadi {$newStatus}.";
                app(FcmService::class)->sendToDriver(
                    $partnership->driver,
                    'Status Kemitraan Diperbarui',
                    $msg,
                    ['url' => '/dashboard', 'type' => 'partnership_status']
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Broadcast PartnershipStatusUpdated failed: '.$e->getMessage());
        }

        $statusLabels = [
            'ACTIVE' => 'disetujui sebagai mitra aktif',
            'REJECTED' => 'ditolak permohonan kemitraannya',
            'INACTIVE' => 'dinonaktifkan kemitraannya',
            'PENDING' => 'dikembalikan ke status permohonan',
        ];

        $driverName = $partnership->driver?->name ?? 'Supir';

        return response()->json([
            'status' => 'success',
            'message' => "Supir {$driverName} berhasil {$statusLabels[$newStatus]}.",
            'partnership' => [
                'id' => $partnership->id,
                'status' => $partnership->status,
                'partnered_at' => $partnership->partnered_at ? $partnership->partnered_at->format('d/m/Y H:i') : null,
            ],
        ]);
    }

    /**
     * Helper untuk menentukan objek ekspedisi yang dikelola oleh user saat ini.
     */
    protected function resolveExpeditionForUser(User $user, $requestedExpeditionId = null): ?Expedition
    {
        if ($user->expedition) {
            return $user->expedition;
        }

        if ($requestedExpeditionId) {
            return Expedition::find($requestedExpeditionId);
        }

        if ($user->expedition_id === null) {
            // Jika Super Admin tanpa parameter khusus, kembalikan ekspedisi pertama
            return Expedition::first();
        }

        return null;
    }

    /**
     * Daftar semua armada milik supir yang sedang login.
     */
    public function getVehicles(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['vehicles' => []], 401);
        }

        $driver = $this->resolveOrCreateDriver($user);
        $driver->syncInitialVehicle();

        return response()->json([
            'vehicle_name' => $driver->vehicle_name,
            'vehicles' => $driver->vehicles()->get(['id', 'name', 'is_active']),
        ]);
    }

    /**
     * Tambah armada baru untuk supir yang sedang login.
     */
    public function storeVehicle(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'set_active' => 'nullable|boolean',
        ], [
            'name.required' => 'Nama atau plat nomor armada wajib diisi.',
        ]);

        $user = Auth::user();
        $driver = $this->resolveOrCreateDriver($user);
        $driver->syncInitialVehicle();

        $shouldActivate = $request->boolean('set_active', true) || $driver->vehicles()->count() === 0;

        if ($shouldActivate) {
            $driver->vehicles()->update(['is_active' => false]);
        }

        $vehicle = DriverVehicle::create([
            'driver_id' => $driver->id,
            'user_id' => $user->id,
            'name' => trim($request->name),
            'is_active' => $shouldActivate,
        ]);

        if ($shouldActivate) {
            $driver->update(['vehicle_name' => $vehicle->name]);
        }

        return response()->json([
            'status' => 'success',
            'message' => "Armada {$vehicle->name} berhasil ditambahkan.",
            'vehicle_name' => $driver->fresh()->vehicle_name,
            'vehicles' => $driver->vehicles()->get(['id', 'name', 'is_active']),
        ]);
    }

    /**
     * Pilih salah satu armada sebagai armada aktif yang sedang dipakai.
     */
    public function activateVehicle(Request $request, int $id)
    {
        $user = Auth::user();
        $driver = $this->resolveDriver($user);

        if (! $driver) {
            return response()->json(['status' => 'error', 'message' => 'Profil supir tidak ditemukan.'], 404);
        }

        $vehicle = DriverVehicle::where('driver_id', $driver->id)->findOrFail($id);

        $driver->vehicles()->update(['is_active' => false]);
        $vehicle->update(['is_active' => true]);
        $driver->update(['vehicle_name' => $vehicle->name]);

        return response()->json([
            'status' => 'success',
            'message' => "Armada aktif diganti ke {$vehicle->name}.",
            'vehicle_name' => $vehicle->name,
            'vehicles' => $driver->vehicles()->get(['id', 'name', 'is_active']),
        ]);
    }

    /**
     * Hapus armada milik supir (minimal tersisa 1 armada).
     */
    public function destroyVehicle(Request $request, int $id)
    {
        $user = Auth::user();
        $driver = $this->resolveDriver($user);

        if (! $driver) {
            return response()->json(['status' => 'error', 'message' => 'Profil supir tidak ditemukan.'], 404);
        }

        $driver->syncInitialVehicle();
        $vehiclesCount = $driver->vehicles()->count();
        if ($vehiclesCount <= 1) {
            return response()->json([
                'status' => 'error',
                'message' => 'Minimal harus ada 1 armada yang terdaftar.',
            ], 422);
        }

        $vehicle = DriverVehicle::where('driver_id', $driver->id)->findOrFail($id);
        $wasActive = $vehicle->is_active;
        $vehicleName = $vehicle->name;
        $vehicle->delete();

        if ($wasActive) {
            $nextActive = $driver->vehicles()->first();
            if ($nextActive) {
                $nextActive->update(['is_active' => true]);
                $driver->update(['vehicle_name' => $nextActive->name]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => "Armada {$vehicleName} berhasil dihapus.",
            'vehicle_name' => $driver->fresh()->vehicle_name,
            'vehicles' => $driver->vehicles()->get(['id', 'name', 'is_active']),
        ]);
    }

    protected function resolveOrCreateDriver(User $user): Driver
    {
        $driver = $this->resolveDriver($user);
        if ($driver) {
            return $driver;
        }

        return Driver::create([
            'name' => $user->name,
            'phone_number' => $user->phone,
            'vehicle_name' => 'Armada '.$user->name,
            'user_id' => $user->id,
            'expedition_id' => $user->expedition_id,
        ]);
    }

    /**
     * Helper untuk menemukan data driver terkait user saat ini.
     */
    protected function resolveDriver(User $user): ?Driver
    {
        if ($user->driver) {
            return $user->driver;
        }

        return Driver::where(function ($q) use ($user) {
            $q->where('user_id', $user->id);
            if ($user->phone) {
                $q->orWhere('phone_number', $user->phone);
            }
            $q->orWhere('name', 'like', "%{$user->name}%");
        })->first();
    }
}
