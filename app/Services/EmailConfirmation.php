<?php

namespace App\Services;

use App\Models\User;
use App\Notifications\EmailConfirmationCode;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Proves an account's email address really exists and belongs to its owner:
 * a 6-digit code is emailed to it and the user types it back in Account settings.
 * Success sets users.email_verified_at; changing the email clears it again.
 */
class EmailConfirmation
{
    public const CODE_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    /** Emails a fresh code. Returns null when sent, or a message saying why not. */
    public function send(User $user): ?string
    {
        if ($user->hasVerifiedEmail()) {
            return 'Your email is already confirmed.';
        }

        $cooldown = "email-confirm-send:{$user->id}";
        if (RateLimiter::tooManyAttempts($cooldown, 1)) {
            return 'Please wait '.RateLimiter::availableIn($cooldown).' seconds before asking for another code.';
        }
        $hourly = "email-confirm-hour:{$user->id}";
        if (RateLimiter::tooManyAttempts($hourly, 5)) {
            return 'Too many codes requested. Try again in '.ceil(RateLimiter::availableIn($hourly) / 60).' minutes.';
        }

        $code = (string) random_int(100000, 999999);
        Cache::put($this->key($user), [
            'hash' => Hash::make($code),
            'email' => strtolower($user->email),
            'attempts' => 0,
        ], now()->addMinutes(self::CODE_MINUTES));

        try {
            // Sent right away (not queued): the user is waiting for it on the page.
            $user->notifyNow(new EmailConfirmationCode($code, self::CODE_MINUTES));
        } catch (\Throwable $e) {
            report($e);
            Cache::forget($this->key($user));

            return 'We could not send an email to '.$user->email.'. Check that the address is correct and try again.';
        }

        RateLimiter::hit($cooldown, self::RESEND_SECONDS);
        RateLimiter::hit($hourly, 3600);

        return null;
    }

    /** Checks a typed code. Returns null when the email is now confirmed, or a message saying why not. */
    public function confirm(User $user, string $code): ?string
    {
        $pending = Cache::get($this->key($user));

        if (! $pending || $pending['email'] !== strtolower($user->email)) {
            return 'That code has expired. Send a new one.';
        }
        if ($pending['attempts'] >= self::MAX_ATTEMPTS) {
            Cache::forget($this->key($user));

            return 'Too many wrong codes. Send a new one.';
        }
        if (! Hash::check(trim($code), $pending['hash'])) {
            $pending['attempts']++;
            Cache::put($this->key($user), $pending, now()->addMinutes(self::CODE_MINUTES));
            $left = self::MAX_ATTEMPTS - $pending['attempts'];

            return 'That code is not correct.'.($left > 0 ? " {$left} ".($left === 1 ? 'try' : 'tries').' left.' : ' Send a new one.');
        }

        Cache::forget($this->key($user));
        $user->markEmailAsVerified();

        return null;
    }

    public function hasPendingCode(User $user): bool
    {
        $pending = Cache::get($this->key($user));

        return $pending && $pending['email'] === strtolower($user->email);
    }

    /** The address changed: it has to be confirmed again. */
    public function reset(User $user): void
    {
        Cache::forget($this->key($user));
        $user->forceFill(['email_verified_at' => null])->save();
    }

    private function key(User $user): string
    {
        return "email-confirm:{$user->id}";
    }
}
