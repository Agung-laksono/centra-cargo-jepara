<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate using email or WhatsApp / phone number.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $identifier = trim((string) $this->string('email'));
        $password = (string) $this->input('password');
        $remember = $this->boolean('remember');

        $authenticated = false;

        if (str_contains($identifier, '@')) {
            $authenticated = Auth::attempt(['email' => $identifier, 'password' => $password], $remember);
        } else {
            $digits = preg_replace('/\D/', '', $identifier);
            $candidates = array_values(array_unique(array_filter([
                $identifier,
                $digits,
                str_starts_with($digits, '0') ? '62'.substr($digits, 1) : null,
                str_starts_with($digits, '62') ? '0'.substr($digits, 2) : null,
            ])));

            $matchedUsers = User::whereIn('phone', $candidates)
                ->orWhereIn('email', array_filter([
                    $identifier,
                    $digits ? $digits.'@supir.cargo' : null,
                    str_starts_with($digits, '0') ? '62'.substr($digits, 1).'@supir.cargo' : null,
                ]))
                ->get();

            foreach ($matchedUsers as $candidateUser) {
                if (Auth::attempt(['id' => $candidateUser->id, 'password' => $password], $remember)) {
                    $authenticated = true;
                    break;
                }
            }
        }

        if (! $authenticated) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'email' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('email')).'|'.$this->ip());
    }
}
