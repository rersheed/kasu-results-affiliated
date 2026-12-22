<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Support\Media;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SettingController extends Controller
{
    public function index()
    {
        $all = Setting::allValues();

        return Inertia::render('Admin/Settings/Index', [
            'settings' => $all,
            'logo_url' => Media::url($all['logo_path']),
        ]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'university_name' => 'required|string|max:200',
            'college_name' => 'required|string|max:200',
            'institute_name' => 'required|string|max:200',
            'footer_note' => 'nullable|string|max:300',
            'watermark_text' => 'nullable|string|max:40',
            'score_mode' => 'required|in:split,total',
            'ca_max' => 'required|numeric|min:0|max:100',
            'exam_max' => 'required|numeric|min:0|max:100',
            'carry_over_rule' => 'required|in:both,replace',
            'probation_cgpa' => 'nullable|numeric|min:0|max:5',
            'reg_no_format' => ['required', 'string', 'max:80', 'regex:/\{SEQ\}/'],
            'double_entry_required' => 'boolean',
            'school_sees_sem4_before_approval' => 'boolean',
            'logo' => 'nullable|image|mimes:png,jpg,jpeg|max:2048',
        ], ['reg_no_format.regex' => 'The format must include {SEQ}.']);
        if ($data['score_mode'] === 'split' && (float) $data['ca_max'] + (float) $data['exam_max'] != 100) {
            return back()->withErrors(['ca_max' => 'CA and exam maximums must add up to 100.']);
        }
        $before = Setting::allValues();
        foreach (collect($data)->except('logo') as $k => $v) {
            Setting::put($k, is_bool($v) ? ($v ? '1' : '0') : $v);
        }
        if ($request->hasFile('logo')) {
            Setting::put('logo_path', Media::store($request->file('logo'), 'branding', 'logo'));
        }
        if ($before['carry_over_rule'] !== $data['carry_over_rule'] || (string) $before['probation_cgpa'] !== (string) ($data['probation_cgpa'] ?? '')) {
            \App\Services\ResultCalculator::recomputeStudents(\App\Models\Student::pluck('id'));
        }
        AuditLog::record('settings.updated', 'settings', null, $before, Setting::allValues());

        return back()->with('success', 'Settings saved.');
    }
}
