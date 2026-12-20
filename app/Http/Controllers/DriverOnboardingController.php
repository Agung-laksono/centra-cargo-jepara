<?php

namespace App\Http\Controllers;

use App\Events\DriverBlockStatusUpdated;
use App\Events\DriverKycStatusUpdated;
use App\Events\IndependentDriverRegistered;
use App\Events\ManifestHandshaked;
use App\Events\PartnershipRequested;
use App\Events\PartnershipStatusUpdated;
use App\Models\Driver;
use App\Models\DriverExpedition;
use App\Models\DriverVehicle;
use App\Models\Expedition;
use App\Models\Koli;
use App\Models\Manifest;
use App\Models\ManifestReassignRequest;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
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

        $token = $this->parsePairingToken($request->query('token'));
        $expedition = $token !== '' ? $this->findExpeditionByToken($token) : null;

        return Inertia::render('Auth/RegisterDriver', [
            'pairingToken' => $expedition ? $expedition->partnership_token : ($token !== '' ? $token : null),
            'expedition' => $expedition ? [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
            ] : null,
        ]);
    }

    /**
     * Cari data ekspedisi tunggal berdasarkan kode/QR kemitraan (tanpa mengekspos daftar ekspedisi).
     */
    public function lookupExpedition(Request $request)
    {
        $request->validate([
            'token' => 'required|string|max:255',
        ]);

        $parsed = $this->parsePairingToken($request->query('token', $request->input('token')));
        $expedition = $parsed !== '' ? $this->findExpeditionByToken($parsed) : null;

        if (! $expedition) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode atau QR Ekspedisi tidak ditemukan atau sudah tidak berlaku.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'expedition' => [
                'id' => $expedition->id,
                'name' => $expedition->name,
                'phone' => $expedition->phone,
                'partnership_token' => $expedition->partnership_token,
                'theme_color' => $expedition->theme_color,
            ],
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
            'pairing_token' => 'nullable|string|max:255',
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

        $phoneVariants = $this->normalizePhoneVariants($request->phone);
        $cleanPhone = $phoneVariants['intl'] ?: preg_replace('/\D/', '', $request->phone);

        $email = $request->email;
        if (! $email) {
            $email = $cleanPhone.'@supir.cargo';
        }

        $existingUser = User::withoutGlobalScope('expedition')
            ->where(function ($q) use ($email, $phoneVariants, $request) {
                $q->where('email', $email)
                    ->orWhere('phone', $request->phone);
                foreach ($phoneVariants['all'] as $variant) {
                    $q->orWhere('phone', $variant);
                }
            })
            ->first();

        if ($existingUser) {
            $existingDriver = self::findDriverForUser($existingUser);
            if ($existingDriver && $existingDriver->isBlocked()) {
                $reason = $existingDriver->blocked_reason ? " Alasan: {$existingDriver->blocked_reason}" : '';

                return back()->withErrors(['phone' => "Akun dengan nomor HP ini sedang diblokir oleh admin.{$reason}"]);
            }

            return back()->withErrors(['phone' => 'Nomor HP atau email ini sudah terdaftar. Silakan langsung masuk.']);
        }

        $cleanNik = trim((string) $request->nik);
        $blockedDriver = Driver::withoutGlobalScope('expedition')
            ->where('is_blocked', true)
            ->where(function ($q) use ($cleanNik, $phoneVariants, $request) {
                $q->where('nik', $cleanNik)
                    ->orWhere('phone_number', $request->phone);
                foreach ($phoneVariants['all'] as $variant) {
                    $q->orWhere('phone_number', $variant);
                }
            })
            ->first();

        if ($blockedDriver) {
            $reason = $blockedDriver->blocked_reason ? " Alasan: {$blockedDriver->blocked_reason}" : '';

            return back()->withErrors([
                'nik' => "Data identitas / nomor HP ini tercatat sedang diblokir oleh admin.{$reason}",
            ]);
        }

        // Validasi kode/QR ekspedisi jika diisi
        $expedition = null;
        if ($request->filled('pairing_token')) {
            $parsedToken = $this->parsePairingToken($request->pairing_token);
            $expedition = $parsedToken !== '' ? $this->findExpeditionByToken($parsedToken) : null;

            if (! $expedition) {
                throw ValidationException::withMessages([
                    'pairing_token' => 'Kode atau QR Ekspedisi tidak ditemukan atau sudah tidak berlaku.',
                ]);
            }
        }

        $ktpPhotoPath = null;
        $selfiePhotoPath = null;
        $partnership = null;

        try {
            $result = DB::transaction(function () use ($request, $email, $expedition, &$ktpPhotoPath, &$selfiePhotoPath, &$partnership) {
                // Jangan langsung ikat expedition_id sebelum disetujui ekspedisi
                $user = User::create([
                    'name' => $request->name,
                    'email' => $email,
                    'phone' => $request->phone,
                    'password' => Hash::make($request->password),
                    'role' => $request->role,
                    'expedition_id' => null,
                ]);

                $ktpPhotoPath = $request->file('ktp_photo')->store('driver-kyc/ktp', 'public');
                $selfiePhotoPath = $request->file('selfie_photo')->store('driver-kyc/selfie', 'public');

                $driver = Driver::create([
                    'name' => $request->name,
                    'phone_number' => $request->phone,
                    'nik' => trim($request->nik),
                    'ktp_photo_path' => $ktpPhotoPath,
                    'selfie_photo_path' => $selfiePhotoPath,
                    'kyc_status' => 'PENDING',
                    'vehicle_name' => $request->vehicle_name,
                    'user_id' => $user->id,
                    'expedition_id' => null,
                ]);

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
                }

                return [$user, $driver];
            });
        } catch (\Throwable $e) {
            if ($ktpPhotoPath) {
                Storage::disk('public')->delete($ktpPhotoPath);
            }
            if ($selfiePhotoPath) {
                Storage::disk('public')->delete($selfiePhotoPath);
            }
            throw $e;
        }

        [$user, $driver] = $result;

        if ($expedition && $partnership) {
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
        } else {
            try {
                broadcast(new IndependentDriverRegistered($driver));
                app(FcmService::class)->sendToSuperAdmins(
                    'Verifikasi Supir Independen Baru',
                    "{$driver->name} ({$driver->vehicle_name}) mendaftar tanpa ekspedisi dan menunggu verifikasi Super Admin.",
                    ['url' => '/dashboard', 'type' => 'independent_driver_registered']
                );
            } catch (\Throwable $e) {
                Log::warning('Broadcast IndependentDriverRegistered failed: '.$e->getMessage());
            }
        }

        // Otomatis login supir
        Auth::login($user, remember: true);

        // Arahkan ke antarmuka operasional sesuai peran
        $redirectUrl = $user->role === 'DRIVER_PICKUP' ? '/supir/pickup' : '/supir/lintas';
        $successMessage = $expedition
            ? "Pendaftaran berhasil! Permohonan kemitraan telah dikirim ke {$expedition->name} dan sedang menunggu persetujuan."
            : 'Pendaftaran berhasil! Identitas (KYC) Anda sedang menunggu verifikasi Super Admin. Anda juga dapat scan QR Ekspedisi lewat menu Profil.';

        return redirect($redirectUrl)->with('success', $successMessage);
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
                'expedition_id' => $driver->expedition_id,
                'kyc_status' => $driver->kyc_status,
                'is_blocked' => (bool) $driver->is_blocked,
                'blocked_reason' => $driver->blocked_reason,
                'blocked_at' => $driver->blocked_at?->format('d/m/Y H:i'),
                'avatar_url' => $this->publicPhotoUrl($driver->avatar_path ?: $driver->selfie_photo_path),
                'ktp_photo_url' => $this->publicPhotoUrl($driver->ktp_photo_path),
                'selfie_photo_url' => $this->publicPhotoUrl($driver->selfie_photo_path ?: $driver->avatar_path),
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
                'expedition_id' => $user->expedition_id,
            ]);
        }

        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
        }

        $rawToken = $this->parsePairingToken($request->token);
        $expedition = $rawToken !== '' ? $this->findExpeditionByToken($rawToken) : null;

        if (! $expedition) {
            return response()->json([
                'status' => 'error',
                'message' => 'Kode atau QR Kemitraan tidak cocok atau sudah kadaluarsa (di-reset). Silakan minta QR terbaru di gudang ekspedisi.',
            ], 404);
        }

        if ($driver->kyc_status === 'REJECTED' && ! $driver->partnerships()->where('status', 'ACTIVE')->exists()) {
            $driver->update(['kyc_status' => 'PENDING']);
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

        $rawToken = $this->parsePairingToken($request->token);
        $user = Auth::user();

        $manifest = $this->resolveManifestByScanCode($rawToken);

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
                $user = User::withoutGlobalScope('expedition')->firstOrCreate(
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
                'expedition_id' => $user->expedition_id,
            ]);
        }

        // Cek kelayakan blokir, KYC, kemitraan & status manifest sebelum mengklaim surat jalan
        if ($eligibilityError = $this->validateDriverEligibilityForManifest($driver, $manifest)) {
            return $eligibilityError;
        }

        // Opsi 1 + 2: Jika surat jalan sudah ditugaskan ke supir lain, blokir ambil alih sepihak dan arahkan pengajuan ke Admin
        if ($manifest->driver_id && (int) $manifest->driver_id !== (int) $driver->id) {
            $existingDriver = $manifest->driver;
            $docName = $manifest->manifest_type === 'PICKUP' ? 'Surat Tugas Pickup' : 'Surat Jalan';
            $existingDriverName = $existingDriver?->name ?? 'Supir Lain';
            $existingVehicle = $existingDriver?->vehicle_name ?? 'Armada Terdaftar';
            $isInTransit = $manifest->status === 'IN_TRANSIT';

            $pendingRequest = ManifestReassignRequest::where('manifest_id', $manifest->id)
                ->where('to_driver_id', $driver->id)
                ->where('status', 'PENDING')
                ->latest('id')
                ->first();

            $message = $isInTransit
                ? "{$docName} #{$manifest->id} sedang aktif dijalankan oleh {$existingDriverName} ({$existingVehicle}). Pengambilan alih sepihak diblokir; pengalihan memerlukan persetujuan Admin Ekspedisi."
                : "{$docName} #{$manifest->id} sudah dijadwalkan untuk {$existingDriverName} ({$existingVehicle}). Ajukan permintaan pengalihan ke Admin Ekspedisi untuk mengambil alih tugas ini.";

            return response()->json([
                'status' => 'requires_admin_approval',
                'is_in_transit' => $isInTransit,
                'manifest_status' => $manifest->status,
                'message' => $message,
                'current_driver' => [
                    'id' => $existingDriver?->id,
                    'name' => $existingDriverName,
                    'vehicle_name' => $existingVehicle,
                ],
                'manifest' => [
                    'id' => $manifest->id,
                    'manifest_type' => $manifest->manifest_type,
                    'status' => $manifest->status,
                    'token' => $manifest->magic_link_token,
                ],
                'pending_request' => $pendingRequest ? [
                    'id' => $pendingRequest->id,
                    'status' => $pendingRequest->status,
                    'reason' => $pendingRequest->reason,
                    'created_at' => $pendingRequest->created_at?->format('d/m/Y H:i'),
                ] : null,
            ], 200);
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
        if (! $this->isExpeditionManager($user)) {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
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
        if (! $this->isExpeditionManager($user)) {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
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
        if (! $this->isExpeditionManager($user)) {
            return response()->json(['status' => 'error', 'message' => 'Akses ditolak.'], 403);
        }

        $expedition = $this->resolveExpeditionForUser($user, $request->query('expedition_id'));
        if (! $expedition) {
            return response()->json(['status' => 'error', 'message' => 'Ekspedisi tidak ditemukan.'], 404);
        }

        $partnerships = DriverExpedition::where('expedition_id', $expedition->id)
            ->with(['driver' => fn ($q) => $q->withoutGlobalScope('expedition'), 'user'])
            ->orderByRaw("CASE WHEN status = 'PENDING' THEN 1 WHEN status = 'ACTIVE' THEN 2 WHEN status = 'INACTIVE' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get()
            ->map(function ($p) {
                $driverName = $p->driver?->name ?? $p->user?->name ?? 'Supir Armada';
                $phone = $p->driver?->phone_number ?? $p->user?->phone ?? '-';
                $vehicle = $p->driver?->vehicle_name ?? 'Armada Standar';

                return [
                    'id' => $p->id,
                    'driver_id' => $p->driver_id,
                    'user_id' => $p->user_id,
                    'name' => $driverName,
                    'phone' => $phone,
                    'wa_url' => $this->formatWaUrl($phone),
                    'nik' => $p->driver?->nik,
                    'kyc_status' => $p->driver?->kyc_status ?? 'PENDING',
                    'ktp_photo_url' => $this->publicPhotoUrl($p->driver?->ktp_photo_path),
                    'selfie_photo_url' => $this->publicPhotoUrl($p->driver?->selfie_photo_path),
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
        if (! $this->isExpeditionManager($user)) {
            return response()->json(['status' => 'error', 'message' => 'Anda tidak memiliki hak akses untuk menyetujui kemitraan supir.'], 403);
        }

        $partnership = DriverExpedition::with([
            'driver' => fn ($q) => $q->withoutGlobalScope('expedition'),
            'user',
            'expedition',
        ])->findOrFail($id);

        // Pastikan user memiliki otoritas terhadap ekspedisi ini (Super Admin atau staf ekspedisi bersangkutan)
        $isAuthorized = $this->isSuperAdmin($user) || ($user->expedition_id !== null && (int) $user->expedition_id === (int) $partnership->expedition_id);
        if (! $isAuthorized) {
            return response()->json(['status' => 'error', 'message' => 'Anda tidak memiliki hak akses untuk ekspedisi ini.'], 403);
        }

        $newStatus = $request->input('status');
        $partnership->status = $newStatus;

        if ($newStatus === 'ACTIVE') {
            $partnership->partnered_at = now();
        }

        $partnership->save();

        if ($newStatus === 'ACTIVE') {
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
        } else {
            if ($newStatus === 'REJECTED' && $partnership->driver && $partnership->driver->kyc_status === 'PENDING') {
                $partnership->driver->update(['kyc_status' => 'REJECTED']);
            }

            // Sinkronkan expedition_id aktif supir: arahkan ke mitra aktif lain jika masih ada, atau kosongkan
            $fallbackPartnership = DriverExpedition::where('driver_id', $partnership->driver_id)
                ->where('status', 'ACTIVE')
                ->orderByDesc('partnered_at')
                ->first();
            $fallbackExpeditionId = $fallbackPartnership?->expedition_id;

            if ($partnership->user && (
                (int) $partnership->user->expedition_id === (int) $partnership->expedition_id
                || $fallbackExpeditionId === null
            )) {
                $partnership->user->update(['expedition_id' => $fallbackExpeditionId]);
            }
            if ($partnership->driver && (
                (int) $partnership->driver->expedition_id === (int) $partnership->expedition_id
                || $fallbackExpeditionId === null
            )) {
                $partnership->driver->update(['expedition_id' => $fallbackExpeditionId]);
            }
        }

        try {
            broadcast(new PartnershipStatusUpdated($partnership));
            if ($partnership->driver) {
                $expName = $partnership->expedition?->name ?? 'Ekspedisi';
                $msg = $newStatus === 'ACTIVE'
                    ? "Selamat! Kemitraan Anda dengan {$expName} telah disetujui."
                    : "Status kemitraan Anda dengan {$expName} diperbarui menjadi {$newStatus}.";
                $driverUrl = $partnership->role === 'DRIVER_PICKUP' ? '/supir/pickup' : '/supir/lintas';
                app(FcmService::class)->sendToDriver(
                    $partnership->driver,
                    'Status Kemitraan Diperbarui',
                    $msg,
                    ['url' => $driverUrl, 'type' => 'partnership_status']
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
     * Halaman khusus verifikasi data pendaftar supir, foto KTP, dan foto selfie.
     */
    public function verificationIndex(Request $request)
    {
        $user = Auth::user();
        if (! $user || ! $this->isExpeditionManager($user)) {
            abort(403, 'Anda tidak memiliki hak akses ke halaman verifikasi supir.');
        }

        $isSuperAdmin = $this->isSuperAdmin($user);

        if ($isSuperAdmin) {
            $drivers = Driver::withoutGlobalScope('expedition')
                ->with(['user', 'vehicles', 'partnerships.expedition'])
                ->where(function ($q) {
                    $q->whereNotNull('nik')
                        ->orWhereNotNull('ktp_photo_path')
                        ->orWhereNotNull('selfie_photo_path')
                        ->orWhereNull('expedition_id')
                        ->orWhereHas('partnerships');
                })
                ->orderByRaw("CASE WHEN kyc_status = 'PENDING' THEN 1 WHEN kyc_status = 'VERIFIED' THEN 2 WHEN kyc_status = 'REJECTED' THEN 3 ELSE 4 END")
                ->orderByDesc('created_at')
                ->get()
                ->map(function (Driver $driver) {
                    $phone = $driver->phone_number ?? $driver->user?->phone ?? '-';
                    $role = $driver->user?->role ?? 'DRIVER_LINTAS';
                    $partnerships = $driver->partnerships->map(fn ($p) => [
                        'id' => $p->id,
                        'expedition_id' => $p->expedition_id,
                        'expedition_name' => $p->expedition?->name ?? 'Ekspedisi',
                        'status' => $p->status,
                        'partnered_at' => $p->partnered_at ? $p->partnered_at->format('d/m/Y H:i') : null,
                    ])->values();

                    $isIndependent = $driver->expedition_id === null && $partnerships->isEmpty();
                    $primaryPartnership = $partnerships->first();

                    return [
                        'id' => $driver->id,
                        'driver_id' => $driver->id,
                        'partnership_id' => $primaryPartnership['id'] ?? null,
                        'is_independent' => $isIndependent,
                        'name' => $driver->name ?: ($driver->user?->name ?? 'Supir'),
                        'phone' => $phone,
                        'wa_url' => $this->formatWaUrl($phone),
                        'nik' => $driver->nik,
                        'kyc_status' => $driver->kyc_status ?? 'PENDING',
                        'is_blocked' => (bool) $driver->is_blocked,
                        'blocked_reason' => $driver->blocked_reason,
                        'blocked_at' => $driver->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
                        'partnership_status' => $primaryPartnership['status'] ?? null,
                        'effective_status' => $isIndependent
                            ? ($driver->kyc_status ?? 'PENDING')
                            : ($primaryPartnership['status'] ?? ($driver->kyc_status ?? 'PENDING')),
                        'ktp_photo_url' => $this->publicPhotoUrl($driver->ktp_photo_path),
                        'selfie_photo_url' => $this->publicPhotoUrl($driver->selfie_photo_path),
                        'vehicle_name' => $driver->vehicle_name ?? 'Armada Standar',
                        'vehicles' => $driver->vehicles->pluck('name')->values(),
                        'role' => $role,
                        'role_label' => $role === 'DRIVER_PICKUP' ? 'Supir Jemput (Lokal)' : 'Supir Pengantaran (Gudang / Konsumen)',
                        'expedition_name' => $isIndependent
                            ? 'Supir Independen (Agregator)'
                            : ($primaryPartnership['expedition_name'] ?? 'Ekspedisi'),
                        'partnerships' => $partnerships,
                        'created_at' => $driver->created_at ? $driver->created_at->format('d/m/Y H:i') : '-',
                        'created_at_human' => $driver->created_at ? $driver->created_at->diffForHumans() : '-',
                    ];
                })
                ->values();
        } else {
            $drivers = DriverExpedition::where('expedition_id', $user->expedition_id)
                ->with([
                    'driver' => fn ($q) => $q->withoutGlobalScope('expedition')->with('vehicles'),
                    'user',
                    'expedition',
                ])
                ->orderByRaw("CASE WHEN status = 'PENDING' THEN 1 WHEN status = 'ACTIVE' THEN 2 WHEN status = 'INACTIVE' THEN 3 ELSE 4 END")
                ->orderByDesc('created_at')
                ->get()
                ->map(function (DriverExpedition $p) {
                    $driver = $p->driver;
                    $phone = $driver?->phone_number ?? $p->user?->phone ?? '-';
                    $role = $p->role ?: ($p->user?->role ?? 'DRIVER_LINTAS');

                    return [
                        'id' => $p->id,
                        'driver_id' => $p->driver_id,
                        'partnership_id' => $p->id,
                        'is_independent' => false,
                        'name' => $driver?->name ?? $p->user?->name ?? 'Supir Armada',
                        'phone' => $phone,
                        'wa_url' => $this->formatWaUrl($phone),
                        'nik' => $driver?->nik,
                        'kyc_status' => $driver?->kyc_status ?? 'PENDING',
                        'is_blocked' => (bool) ($driver?->is_blocked ?? false),
                        'blocked_reason' => $driver?->blocked_reason,
                        'blocked_at' => $driver?->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
                        'partnership_status' => $p->status,
                        'effective_status' => $p->status,
                        'ktp_photo_url' => $this->publicPhotoUrl($driver?->ktp_photo_path),
                        'selfie_photo_url' => $this->publicPhotoUrl($driver?->selfie_photo_path),
                        'vehicle_name' => $driver?->vehicle_name ?? 'Armada Standar',
                        'vehicles' => $driver ? $driver->vehicles->pluck('name')->values() : [],
                        'role' => $role,
                        'role_label' => $role === 'DRIVER_PICKUP' ? 'Supir Jemput (Lokal)' : 'Supir Pengantaran (Gudang / Konsumen)',
                        'expedition_name' => $p->expedition?->name ?? 'Ekspedisi',
                        'partnerships' => [[
                            'id' => $p->id,
                            'expedition_id' => $p->expedition_id,
                            'expedition_name' => $p->expedition?->name ?? 'Ekspedisi',
                            'status' => $p->status,
                            'partnered_at' => $p->partnered_at ? $p->partnered_at->format('d/m/Y H:i') : null,
                        ]],
                        'created_at' => $p->created_at ? $p->created_at->format('d/m/Y H:i') : '-',
                        'created_at_human' => $p->created_at ? $p->created_at->diffForHumans() : '-',
                    ];
                })
                ->values();
        }

        return Inertia::render('DriverVerification', [
            'drivers' => $drivers,
            'isSuperAdmin' => $isSuperAdmin,
        ]);
    }

    /**
     * Daftar supir independen (belum terafiliasi dengan ekspedisi manapun) khusus Super Admin.
     */
    public function getIndependentDrivers(Request $request)
    {
        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }
        if (! $this->isSuperAdmin($user)) {
            return response()->json(['status' => 'error', 'message' => 'Hanya Super Admin yang berhak mengelola supir independen.'], 403);
        }

        $drivers = Driver::withoutGlobalScope('expedition')
            ->with('user')
            ->whereNull('expedition_id')
            ->whereDoesntHave('partnerships')
            ->orderByRaw("CASE WHEN kyc_status = 'PENDING' THEN 1 WHEN kyc_status = 'VERIFIED' THEN 2 WHEN kyc_status = 'REJECTED' THEN 3 ELSE 4 END")
            ->orderByDesc('created_at')
            ->get()
            ->map(function (Driver $driver) {
                $phone = $driver->phone_number ?? $driver->user?->phone ?? '-';
                $role = $driver->user?->role ?? 'DRIVER_LINTAS';

                return [
                    'id' => $driver->id,
                    'driver_id' => $driver->id,
                    'user_id' => $driver->user_id,
                    'name' => $driver->name ?: ($driver->user?->name ?? 'Supir Independen'),
                    'phone' => $phone,
                    'wa_url' => $this->formatWaUrl($phone),
                    'nik' => $driver->nik,
                    'kyc_status' => $driver->kyc_status ?? 'PENDING',
                    'is_blocked' => (bool) $driver->is_blocked,
                    'blocked_reason' => $driver->blocked_reason,
                    'blocked_at' => $driver->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
                    'ktp_photo_url' => $this->publicPhotoUrl($driver->ktp_photo_path),
                    'selfie_photo_url' => $this->publicPhotoUrl($driver->selfie_photo_path),
                    'vehicle_name' => $driver->vehicle_name ?? 'Armada Standar',
                    'role' => $role,
                    'role_label' => $role === 'DRIVER_PICKUP' ? 'Supir Jemput (Lokal)' : 'Supir Pengantaran (Gudang / Konsumen)',
                    'status' => $driver->kyc_status ?? 'PENDING',
                    'created_at' => $driver->created_at ? $driver->created_at->format('d/m/Y H:i') : '-',
                    'created_at_human' => $driver->created_at ? $driver->created_at->diffForHumans() : '-',
                ];
            });

        return response()->json([
            'status' => 'success',
            'drivers' => $drivers,
            'stats' => [
                'total' => $drivers->count(),
                'pending_count' => $drivers->where('kyc_status', 'PENDING')->count(),
                'verified_count' => $drivers->where('kyc_status', 'VERIFIED')->count(),
                'rejected_count' => $drivers->where('kyc_status', 'REJECTED')->count(),
            ],
        ]);
    }

    /**
     * Verifikasi atau tolak KYC supir independen oleh Super Admin.
     */
    public function updateIndependentDriverStatus(Request $request, int $driverId)
    {
        $request->validate([
            'status' => 'required|in:VERIFIED,REJECTED,PENDING',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }
        if (! $this->isSuperAdmin($user)) {
            return response()->json(['status' => 'error', 'message' => 'Hanya Super Admin yang berhak menyetujui supir independen.'], 403);
        }

        $driver = Driver::withoutGlobalScope('expedition')
            ->with('user')
            ->findOrFail($driverId);

        if ($driver->expedition_id !== null || $driver->partnerships()->exists()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Supir ini sudah terafiliasi dengan ekspedisi. Kelola statusnya melalui menu kemitraan ekspedisi terkait.',
            ], 422);
        }

        $newStatus = $request->input('status');
        $driver->kyc_status = $newStatus;
        $driver->save();

        try {
            broadcast(new DriverKycStatusUpdated($driver));
            $driverRole = $driver->user?->role ?? 'DRIVER_LINTAS';
            $driverUrl = $driverRole === 'DRIVER_PICKUP' ? '/supir/pickup' : '/supir/lintas';
            $msg = match ($newStatus) {
                'VERIFIED' => 'Selamat! Identitas (KYC) Anda telah diverifikasi oleh Super Admin.',
                'REJECTED' => 'Verifikasi identitas (KYC) Anda ditolak oleh Super Admin.',
                default => 'Status verifikasi identitas (KYC) Anda dikembalikan ke Menunggu Verifikasi.',
            };
            app(FcmService::class)->sendToDriver(
                $driver,
                'Status Verifikasi Akun Supir',
                $msg,
                ['url' => $driverUrl, 'type' => 'driver_kyc_updated']
            );
        } catch (\Throwable $e) {
            Log::warning('Broadcast DriverKycStatusUpdated failed: '.$e->getMessage());
        }

        $labels = [
            'VERIFIED' => 'diverifikasi (aktif)',
            'REJECTED' => 'ditolak verifikasinya',
            'PENDING' => 'dikembalikan ke status menunggu verifikasi',
        ];

        return response()->json([
            'status' => 'success',
            'message' => "Supir independen {$driver->name} berhasil {$labels[$newStatus]}.",
            'driver' => [
                'id' => $driver->id,
                'kyc_status' => $driver->kyc_status,
            ],
        ]);
    }

    /**
     * Blokir atau buka blokir akun supir secara global (khusus Super Admin).
     */
    public function toggleDriverBlock(Request $request, int $driverId)
    {
        $request->validate([
            'is_blocked' => 'required|boolean',
            'reason' => 'nullable|string|max:500',
        ], [
            'reason.max' => 'Alasan blokir maksimal 500 karakter.',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }
        if (! $this->isSuperAdmin($user)) {
            return response()->json(['status' => 'error', 'message' => 'Hanya Super Admin yang berhak memblokir atau membuka blokir supir.'], 403);
        }

        $driver = Driver::withoutGlobalScope('expedition')
            ->with('user')
            ->findOrFail($driverId);

        $shouldBlock = $request->boolean('is_blocked');
        $reason = trim((string) $request->input('reason', ''));

        $driver->is_blocked = $shouldBlock;
        $driver->blocked_at = $shouldBlock ? now() : null;
        $driver->blocked_reason = $shouldBlock ? ($reason !== '' ? $reason : null) : null;
        $driver->blocked_by = $shouldBlock ? $user->id : null;
        $driver->save();

        try {
            broadcast(new DriverBlockStatusUpdated($driver));
            $driverRole = $driver->user?->role ?? 'DRIVER_LINTAS';
            $driverUrl = $driverRole === 'DRIVER_PICKUP' ? '/supir/pickup' : '/supir/lintas';
            $notifTitle = $shouldBlock ? 'Akun Supir Diblokir' : 'Pemblokiran Akun Dibuka';
            $notifMsg = $shouldBlock
                ? ($driver->blocked_reason
                    ? "Akun supir Anda diblokir oleh admin: {$driver->blocked_reason}"
                    : 'Akun supir Anda sementara diblokir oleh pengelola platform.')
                : 'Pemblokiran akun supir Anda telah dibuka. Anda dapat kembali bertugas.';

            app(FcmService::class)->sendToDriver(
                $driver,
                $notifTitle,
                $notifMsg,
                ['url' => $driverUrl, 'type' => 'driver_block_updated']
            );
        } catch (\Throwable $e) {
            Log::warning('Broadcast DriverBlockStatusUpdated failed: '.$e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'message' => $shouldBlock
                ? "Akun supir {$driver->name} berhasil diblokir."
                : "Pemblokiran akun supir {$driver->name} berhasil dibuka.",
            'driver' => [
                'id' => $driver->id,
                'is_blocked' => (bool) $driver->is_blocked,
                'blocked_reason' => $driver->blocked_reason,
                'blocked_at' => $driver->blocked_at ? $driver->blocked_at->format('d/m/Y H:i') : null,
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
        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
        }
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
        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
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
        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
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

    /**
     * Unggah & perbarui foto profil supir dengan optimasi ukuran ringan.
     */
    public function updateProfileAvatar(Request $request)
    {
        $request->validate([
            'avatar' => 'required|image|mimes:jpeg,png,jpg,webp|max:5120',
        ], [
            'avatar.required' => 'Pilih foto profil terlebih dahulu.',
            'avatar.image' => 'Berkas harus berupa gambar.',
            'avatar.mimes' => 'Format gambar harus JPG, PNG, atau WebP.',
            'avatar.max' => 'Ukuran gambar maksimal 5 MB.',
        ]);

        $user = Auth::user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Sesi tidak sah.'], 401);
        }

        $driver = $this->resolveOrCreateDriver($user);
        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
        }

        $uploadedFile = $request->file('avatar');
        $storedPath = $this->storeCompressedAvatar($uploadedFile, $driver->id);

        if ($driver->avatar_path && $driver->avatar_path !== $storedPath) {
            Storage::disk('public')->delete($driver->avatar_path);
        }

        $driver->update(['avatar_path' => $storedPath]);
        $avatarUrl = $this->publicPhotoUrl($storedPath);
        $user->update(['avatar_url' => $avatarUrl]);

        return response()->json([
            'status' => 'success',
            'message' => 'Foto profil berhasil diperbarui.',
            'avatar_url' => $avatarUrl,
        ]);
    }

    /**
     * Kompres dan simpan avatar berukuran ringan (maks 400x400 WebP/JPEG) di disk public.
     */
    protected function storeCompressedAvatar(\Illuminate\Http\UploadedFile $file, int $driverId): string
    {
        $raw = @file_get_contents($file->getRealPath());
        if ($raw === false || ! function_exists('imagecreatefromstring')) {
            return $file->store('avatars', 'public');
        }

        $src = @imagecreatefromstring($raw);
        if (! $src) {
            return $file->store('avatars', 'public');
        }

        // Perbaiki orientasi EXIF bila foto berasal dari kamera HP (JPEG)
        if (function_exists('exif_read_data')) {
            try {
                $exif = @exif_read_data($file->getRealPath());
                $orientation = (int) ($exif['Orientation'] ?? 1);
                if ($orientation === 3) {
                    $src = imagerotate($src, 180, 0) ?: $src;
                } elseif ($orientation === 6) {
                    $src = imagerotate($src, -90, 0) ?: $src;
                } elseif ($orientation === 8) {
                    $src = imagerotate($src, 90, 0) ?: $src;
                }
            } catch (\Throwable) {
            }
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW <= 0 || $srcH <= 0) {
            imagedestroy($src);

            return $file->store('avatars', 'public');
        }

        // Crop persegi di tengah dan perkecil ke maksimal 400x400 agar ringan
        $cropSize = min($srcW, $srcH);
        $srcX = (int) floor(($srcW - $cropSize) / 2);
        $srcY = (int) floor(($srcH - $cropSize) / 2);
        $targetSize = min($cropSize, 400);

        $dst = imagecreatetruecolor($targetSize, $targetSize);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 255, 255, 255, 127);
        imagefilledrectangle($dst, 0, 0, $targetSize, $targetSize, $transparent);
        imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $targetSize, $targetSize, $cropSize, $cropSize);

        ob_start();
        $ext = 'jpg';
        if (function_exists('imagewebp')) {
            $ok = imagewebp($dst, null, 75);
            if ($ok) {
                $ext = 'webp';
            }
        }
        if ($ext === 'jpg') {
            $whiteBg = imagecreatetruecolor($targetSize, $targetSize);
            $white = imagecolorallocate($whiteBg, 255, 255, 255);
            imagefilledrectangle($whiteBg, 0, 0, $targetSize, $targetSize, $white);
            imagecopy($whiteBg, $dst, 0, 0, 0, 0, $targetSize, $targetSize);
            imagejpeg($whiteBg, null, 75);
            imagedestroy($whiteBg);
        }
        $encoded = ob_get_clean();

        imagedestroy($src);
        imagedestroy($dst);

        if (! $encoded) {
            return $file->store('avatars', 'public');
        }

        $path = 'avatars/driver-'.$driverId.'-'.Str::random(10).'.'.$ext;
        Storage::disk('public')->put($path, $encoded);

        return $path;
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
     * Cari profil Driver milik User tanpa fallback nama longgar.
     */
    public static function findDriverForUser(User $user): ?Driver
    {
        $driver = Driver::withoutGlobalScope('expedition')
            ->where('user_id', $user->id)
            ->first();

        if ($driver) {
            return $driver;
        }

        if ($user->phone) {
            $variants = self::buildPhoneVariants($user->phone)['all'];

            return Driver::withoutGlobalScope('expedition')
                ->where(function ($q) use ($user, $variants) {
                    $q->where('phone_number', $user->phone);
                    foreach ($variants as $variant) {
                        $q->orWhere('phone_number', $variant);
                    }
                })
                ->first();
        }

        return null;
    }

    /**
     * Ambil daftar supir yang layak ditugaskan (KYC terverifikasi atau legacy internal & kemitraan aktif).
     *
     * @return Collection<int, Driver>
     */
    public static function getAssignableDriversForUser(?User $user)
    {
        $query = Driver::withoutGlobalScope('expedition')
            ->with('vehicles')
            ->where('is_blocked', false)
            ->where(function ($q) {
                $q->where('kyc_status', 'VERIFIED')
                    ->orWhere(function ($legacy) {
                        $legacy->where('kyc_status', '!=', 'REJECTED')
                            ->whereNull('nik')
                            ->whereNotNull('expedition_id');
                    });
            });

        if ($user && $user->expedition_id !== null) {
            $expId = (int) $user->expedition_id;
            $query->where(function ($scope) use ($expId) {
                $scope->where('expedition_id', $expId)
                    ->orWhereHas('partnerships', function ($p) use ($expId) {
                        $p->where('expedition_id', $expId)
                            ->where('status', 'ACTIVE');
                    });
            });
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Helper untuk menemukan data driver terkait user saat ini.
     */
    /**
     * Temukan manifest dari token magic link, ID numerik, format MANIFEST-XX, barcode koli, atau resi.
     */
    public function resolveManifestByScanCode(string $rawInput): ?Manifest
    {
        $rawToken = $this->parsePairingToken($rawInput);
        if ($rawToken === '') {
            return null;
        }

        $manifestId = null;
        if (ctype_digit($rawToken)) {
            $manifestId = (int) $rawToken;
        } elseif (preg_match('/^(?:MNF|PICKUP|MANIFEST)-(\d+)$/i', $rawToken, $matches)) {
            $manifestId = (int) $matches[1];
        }

        $manifest = Manifest::withoutGlobalScope('expedition')
            ->with(['expedition', 'driver' => fn ($q) => $q->withoutGlobalScope('expedition')->with('user')])
            ->where(function ($q) use ($rawToken, $manifestId) {
                $q->where('magic_link_token', $rawToken);
                if ($manifestId !== null) {
                    $q->orWhere('id', $manifestId);
                }
            })
            ->first();

        if (! $manifest) {
            $koli = Koli::withoutGlobalScope('expedition')
                ->where('barcode_id', $rawToken)
                ->orWhereHas('shipment', function ($q) use ($rawToken) {
                    $q->withoutGlobalScope('expedition')->where('tracking_number', $rawToken);
                })
                ->first();

            if ($koli) {
                $manifest = $koli->manifests()
                    ->withoutGlobalScope('expedition')
                    ->with(['expedition', 'driver' => fn ($q) => $q->withoutGlobalScope('expedition')->with('user')])
                    ->whereNotIn('status', ['SELESAI', 'COMPLETED', 'CANCELLED'])
                    ->latest('id')
                    ->first();
            }
        }

        return $manifest;
    }

    /**
     * Validasi kelayakan supir (blokir, KYC, kemitraan aktif) dan status manifest sebelum klaim / pengajuan pengalihan.
     */
    public function validateDriverEligibilityForManifest(Driver $driver, Manifest $manifest): ?JsonResponse
    {
        if ($driver->isBlocked()) {
            return $this->blockedDriverResponse($driver);
        }

        if ($driver->kyc_status === 'REJECTED') {
            return response()->json([
                'status' => 'error',
                'message' => 'Verifikasi identitas (KYC) akun Anda ditolak. Silakan hubungi admin atau ajukan ulang kemitraan.',
            ], 403);
        }

        $existingPartnership = $manifest->expedition_id
            ? DriverExpedition::where('driver_id', $driver->id)
                ->where('expedition_id', $manifest->expedition_id)
                ->first()
            : null;

        if ($existingPartnership && $existingPartnership->status !== 'ACTIVE') {
            $expName = $manifest->expedition?->name ?? 'ekspedisi';
            $statusMsg = match ($existingPartnership->status) {
                'PENDING' => "Permohonan kemitraan Anda di {$expName} masih menunggu persetujuan admin gudang.",
                'REJECTED' => "Permohonan kemitraan Anda di {$expName} ditolak.",
                'INACTIVE' => "Kemitraan Anda di {$expName} sedang dinonaktifkan oleh admin gudang.",
                default => "Status kemitraan Anda di {$expName} belum aktif.",
            };

            return response()->json([
                'status' => 'error',
                'message' => $statusMsg,
            ], 403);
        }

        $requiresKycApproval = filled($driver->nik) || filled($driver->ktp_photo_path) || $driver->expedition_id === null;
        if ($requiresKycApproval && $driver->kyc_status !== 'VERIFIED') {
            return response()->json([
                'status' => 'error',
                'message' => 'Akun Anda masih menunggu verifikasi identitas (KYC) sebelum dapat mengambil surat tugas.',
            ], 403);
        }

        if ($manifest->expedition_id && ! $existingPartnership && (int) $driver->expedition_id !== (int) $manifest->expedition_id) {
            $expName = $manifest->expedition?->name ?? 'ekspedisi pemilik surat jalan';

            return response()->json([
                'status' => 'error',
                'message' => "Anda belum bermitra aktif dengan {$expName}. Scan QR kemitraan ekspedisi tersebut di menu Profil terlebih dahulu.",
            ], 403);
        }

        if ($manifest->status === 'SELESAI' || $manifest->status === 'COMPLETED' || $manifest->status === 'CANCELLED') {
            return response()->json([
                'status' => 'error',
                'message' => 'Surat Jalan #'.$manifest->id.' sudah selesai atau dibatalkan.',
            ], 422);
        }

        return null;
    }

    protected function resolveDriver(User $user): ?Driver
    {
        return self::findDriverForUser($user);
    }

    protected function parsePairingToken(?string $raw): string
    {
        $rawToken = trim((string) $raw);
        if ($rawToken !== '' && str_contains($rawToken, 'token=')) {
            $parsedUrl = parse_url($rawToken);
            parse_str($parsedUrl['query'] ?? '', $query);
            $rawToken = trim((string) ($query['token'] ?? $rawToken));
        }

        return $rawToken;
    }

    protected function findExpeditionByToken(string $rawToken): ?Expedition
    {
        return Expedition::where(function ($q) use ($rawToken) {
            $q->where('partnership_token', $rawToken)
                ->orWhere('partnership_token', strtoupper($rawToken))
                ->orWhere('receipt_code', strtoupper($rawToken));

            if (ctype_digit($rawToken)) {
                $q->orWhere('id', (int) $rawToken);
            }
        })->first();
    }

    /**
     * @return array{intl: string, local: string, all: array<int, string>}
     */
    protected function normalizePhoneVariants(?string $phone): array
    {
        return self::buildPhoneVariants($phone);
    }

    /**
     * @return array{intl: string, local: string, all: array<int, string>}
     */
    public static function buildPhoneVariants(?string $phone): array
    {
        $raw = trim((string) $phone);
        $digits = preg_replace('/\D/', '', $raw) ?: '';
        $intl = $digits;
        $local = $digits;

        if ($digits !== '') {
            if (str_starts_with($digits, '0')) {
                $intl = '62'.substr($digits, 1);
                $local = $digits;
            } elseif (str_starts_with($digits, '62')) {
                $intl = $digits;
                $local = '0'.substr($digits, 2);
            }
        }

        $all = array_values(array_unique(array_filter([$raw, $digits, $intl, $local])));

        return [
            'intl' => $intl,
            'local' => $local,
            'all' => $all,
        ];
    }

    protected function isSuperAdmin(?User $user): bool
    {
        return $user !== null
            && $user->expedition_id === null
            && in_array($user->role, ['ADMIN', 'SUPER_ADMIN', 'OWNER'], true);
    }

    protected function isExpeditionManager(?User $user): bool
    {
        return $user !== null
            && ! in_array($user->role, ['DRIVER_PICKUP', 'DRIVER_LINTAS'], true);
    }

    protected function formatWaUrl(?string $phone): ?string
    {
        $cleanPhone = preg_replace('/\D/', '', (string) $phone);
        if (! $cleanPhone) {
            return null;
        }
        if (str_starts_with($cleanPhone, '0')) {
            $cleanPhone = '62'.substr($cleanPhone, 1);
        }

        return "https://wa.me/{$cleanPhone}";
    }

    protected function publicPhotoUrl(?string $path): ?string
    {
        return self::resolvePublicPhotoUrl($path);
    }

    public static function resolvePublicPhotoUrl(?string $path): ?string
    {
        $clean = trim((string) $path);
        if ($clean === '') {
            return null;
        }

        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://') || str_starts_with($clean, '/storage/')) {
            return $clean;
        }

        return '/storage/'.ltrim($clean, '/');
    }

    protected function blockedDriverResponse(Driver $driver)
    {
        $reason = $driver->blocked_reason ? " Alasan: {$driver->blocked_reason}" : '';

        return response()->json([
            'status' => 'error',
            'is_blocked' => true,
            'blocked_reason' => $driver->blocked_reason,
            'message' => "Akun supir Anda sedang diblokir oleh admin.{$reason}",
        ], 403);
    }
}
