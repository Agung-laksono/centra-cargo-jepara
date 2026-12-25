<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(Request $request): Response
    {
        if ($request->query('mode') === 'app') {
            return $this->createDriver($request);
        }

        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
            'mode' => $request->query('mode'),
            'users' => User::with('expedition:id,name')->get(['id', 'email', 'name', 'role', 'expedition_id']),
        ]);
    }

    /**
     * Display the dedicated mobile driver login view.
     */
    public function createDriver(Request $request): Response
    {
        return Inertia::render('Auth/LoginDriver', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        $user = Auth::user();
        if ($user) {
            if ($user->isWarehouseStaff()) {
                $user->loadMissing('warehouse');

                return redirect()->intended(
                    $user->isDropWarehouseStaff()
                        ? route('inbound.drop', absolute: false)
                        : route('inbound', absolute: false)
                );
            } elseif ($user->role === 'KEUANGAN') {
                return redirect()->intended(route('finance.index', absolute: false));
            } elseif ($user->role === 'DRIVER_PICKUP') {
                return redirect()->intended('/supir/pickup');
            } elseif ($user->role === 'DRIVER_LINTAS') {
                return redirect()->intended('/supir/lintas');
            }
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        $isMobileLogout = $request->boolean('mobile')
            || str_contains((string) $request->headers->get('referer'), '/supir');

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'status' => 'success',
                'redirect_url' => $isMobileLogout
                    ? route('login', ['mode' => 'app'])
                    : url('/'),
            ]);
        }

        if ($isMobileLogout) {
            return redirect()->route('login', ['mode' => 'app']);
        }

        return redirect('/');
    }
}
