<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = ['key', 'value'];

    public const DEFAULTS = [
        'university_name' => 'Kaduna State University',
        'college_name' => 'College of Education',
        'institute_name' => 'Institute of Education',
        'logo_path' => null,
        'footer_note' => 'This result is not valid without the signatures of the authorised officers.',
        'watermark_text' => 'KASU',
        'score_mode' => 'split', // split (CA + exam) or total
        'ca_max' => '40',
        'exam_max' => '60',
        'carry_over_rule' => 'both', // both or replace
        'probation_cgpa' => '',
        'reg_no_format' => 'KASU/IOE/{SCHOOL}/{YEAR}/{SEQ}',
        'double_entry_required' => '0',
        'school_sees_sem4_before_approval' => '0',
    ];

    public static function get(string $key, $default = null)
    {
        $all = static::allValues();

        return $all[$key] ?? $default ?? (static::DEFAULTS[$key] ?? null);
    }

    public static function allValues(): array
    {
        return Cache::remember('settings.all', 300, function () {
            return array_merge(static::DEFAULTS, static::query()->pluck('value', 'key')->all());
        });
    }

    public static function put(string $key, $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget('settings.all');
    }
}
