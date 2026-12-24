<?php

namespace App\Services\Imports;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** The list of Excel imports, and the one-time download of logins created by an import. */
class Imports
{
    public const TYPES = [
        'schools' => SchoolImport::class,
        'programmes' => ProgrammeImport::class,
        'courses' => CourseImport::class,
        'intakes' => IntakeImport::class,
        'staff' => StaffImport::class,
        'school-users' => SchoolUserImport::class,
        'school-officers' => SchoolOfficerImport::class,
        'electives' => ElectiveImport::class,
        'students' => StudentUpdateImport::class,
        'grading' => GradingImport::class,
    ];

    /** Minutes a logins download link stays valid (it also stops working after the first download). */
    public const LOGINS_TTL = 10;

    public static function make(string $type, User $user, array $input): Importer
    {
        $class = self::TYPES[$type] ?? abort(404);
        $context = Validator::make($input, $class::contextRules())->validate();

        return new $class($user, array_intersect_key($context, $class::contextRules()));
    }

    /**
     * Keep new logins for one download: encrypted, in the cache only, for at most 10 minutes.
     * They are never written to the database, the upload batch or the audit log.
     */
    public static function rememberLogins(User $user, array $logins): ?string
    {
        if (! $logins) {
            return null;
        }
        $token = Str::random(48);
        Cache::put('import-logins:'.$token, Crypt::encryptString(json_encode(['user_id' => $user->id, 'logins' => $logins])), now()->addMinutes(self::LOGINS_TTL));

        return $token;
    }

    /** Take the logins out of the cache (first use only). */
    public static function takeLogins(User $user, string $token): ?array
    {
        $key = 'import-logins:'.$token;
        $value = Cache::get($key);
        if (! $value) {
            return null;
        }
        $data = json_decode(Crypt::decryptString($value), true);
        if ((int) ($data['user_id'] ?? 0) !== (int) $user->id) {
            return null;
        }
        Cache::forget($key);

        return $data['logins'];
    }
}
