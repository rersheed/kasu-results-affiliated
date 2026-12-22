<?php

namespace App\Services;

use App\Models\User;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** Time-based one-time codes (Google / Microsoft Authenticator) and one-time recovery codes. */
class TwoFactor
{
    public const RECOVERY_CODES = 8;

    protected static function engine(): Google2FA
    {
        return new Google2FA;
    }

    public static function newSecret(): string
    {
        return static::engine()->generateSecretKey(32);
    }

    public static function otpauthUrl(User $user, string $secret): string
    {
        return static::engine()->getQRCodeUrl(config('app.name', 'KASU Results'), $user->email, $secret);
    }

    /** QR code as a data: URI (allowed by the CSP img-src). */
    public static function qrDataUri(string $text): string
    {
        $options = new QROptions(['outputBase64' => true, 'svgAddXmlHeader' => false, 'eccLevel' => 'M', 'scale' => 6]);

        return (new QRCode($options))->render($text);
    }

    protected static function clean(string $code): string
    {
        return preg_replace('/\D/', '', $code);
    }

    /** Check a code against a secret that is not saved yet (during setup). */
    public static function verifyFor(string $secret, string $code): bool
    {
        $code = static::clean($code);

        return strlen($code) === 6 && static::engine()->verifyKey($secret, $code, 1);
    }

    /** Check a code of a user; each code (time step) works only once. */
    public static function verify(User $user, string $code): bool
    {
        $code = static::clean($code);
        if (strlen($code) !== 6 || ! $user->hasTwoFactor()) {
            return false;
        }
        $step = static::engine()->verifyKeyNewer($user->two_factor_secret, $code, $user->two_factor_last_timestep, 1);
        if ($step === false) {
            return false;
        }
        $user->forceFill(['two_factor_last_timestep' => $step === true ? static::engine()->getTimestamp() : $step])->save();

        return true;
    }

    /** New recovery codes: returns the plain codes (shown once) and saves only their hashes. */
    public static function newRecoveryCodes(User $user): array
    {
        $plain = collect(range(1, self::RECOVERY_CODES))->map(fn () => Str::upper(Str::random(5).'-'.Str::random(5)))->all();
        $user->forceFill(['two_factor_recovery_codes' => array_map(fn ($c) => Hash::make($c), $plain)])->save();

        return $plain;
    }

    /** Use a recovery code: valid codes are removed, so each works once. */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $code = Str::upper(trim($code));
        $hashes = $user->two_factor_recovery_codes ?? [];
        foreach ($hashes as $i => $hash) {
            if (Hash::check($code, $hash)) {
                unset($hashes[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                return true;
            }
        }

        return false;
    }

    public static function enable(User $user, string $secret): array
    {
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => now(), 'two_factor_last_timestep' => static::engine()->getTimestamp()])->save();

        return static::newRecoveryCodes($user);
    }

    public static function disable(User $user): void
    {
        $user->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'two_factor_last_timestep' => null])->save();
    }
}
