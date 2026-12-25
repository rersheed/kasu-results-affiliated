<?php

use App\Http\Controllers\Admin;
use App\Http\Controllers\AmendmentController;
use App\Http\Controllers\ApprovalController;
use App\Http\Controllers\Auth\ForcePasswordController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DoubleEntryController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\LetterController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ResultController;
use App\Http\Controllers\School\OfficerController as SchoolOfficerController;
use App\Http\Controllers\School\ProfileController as SchoolProfileController;
use App\Http\Controllers\ScoreController;
use App\Http\Controllers\StudentController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check() ? redirect()->route('dashboard') : redirect()->route('login'));
Route::get('/verify/{token}', [ResultController::class, 'verify'])->middleware('throttle:verify')->name('verify');
// Uploaded images (signatures, logos), served without the public/storage symlink. Public, like the
// symlinked folder was: the login page shows the logo, and file names are random.
Route::get('/media/{path}', MediaController::class)->where('path', '.*')->middleware('throttle:media')->name('media');

Route::middleware('auth')->group(function () {
    Route::get('/change-password', [ForcePasswordController::class, 'edit'])->name('password.force');
    Route::put('/change-password', [ForcePasswordController::class, 'update'])->name('password.force.update');

    // Two-step login (TOTP). The EnsureTwoFactor middleware lets these through before the code is entered.
    Route::prefix('two-factor')->name('two-factor.')->group(function () {
        Route::get('setup', [TwoFactorController::class, 'setup'])->name('setup');
        Route::post('setup', [TwoFactorController::class, 'confirm'])->name('confirm');
        Route::get('recovery-codes', [TwoFactorController::class, 'recovery'])->name('recovery');
        Route::get('challenge', [TwoFactorController::class, 'challenge'])->name('challenge');
        Route::post('challenge', [TwoFactorController::class, 'verify'])->name('verify');
        Route::post('recovery-codes', [TwoFactorController::class, 'regenerate'])->middleware('confirm.password')->name('regenerate');
        Route::delete('/', [TwoFactorController::class, 'disable'])->middleware('confirm.password')->name('disable');
    });

    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    // Help: demo videos, FAQ and contact (all roles); the super admin manages it and sees the viewing report.
    Route::get('help', [HelpController::class, 'index'])->name('help.index');
    Route::post('help/videos/{video}/event', [HelpController::class, 'event'])->middleware('throttle:help-events')->name('help.event');
    Route::middleware('role:super_admin')->prefix('help')->name('help.')->group(function () {
        Route::post('videos', [HelpController::class, 'storeVideo'])->name('videos.store');
        Route::put('videos/{video}', [HelpController::class, 'updateVideo'])->name('videos.update');
        Route::post('videos-order', [HelpController::class, 'reorderVideos'])->name('videos.reorder');
        Route::post('faqs', [HelpController::class, 'storeFaq'])->name('faqs.store');
        Route::put('faqs/{faq}', [HelpController::class, 'updateFaq'])->name('faqs.update');
        Route::post('faqs-order', [HelpController::class, 'reorderFaqs'])->name('faqs.reorder');
        Route::put('contact', [HelpController::class, 'updateContact'])->middleware('confirm.password')->name('contact');
        Route::get('report.xlsx', [HelpController::class, 'export'])->name('report.export');
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/logout-other-devices', [ProfileController::class, 'logoutOtherDevices'])->middleware('throttle:6,1')->name('profile.logout-others');

    // KASU admin setup
    Route::middleware('role:super_admin,kasu_admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('schools', [Admin\SchoolController::class, 'index'])->name('schools.index');
        Route::post('schools', [Admin\SchoolController::class, 'store'])->name('schools.store');
        Route::put('schools/{school}', [Admin\SchoolController::class, 'update'])->name('schools.update');
        Route::post('schools/{school}/reset-login', [Admin\SchoolController::class, 'resetLogin'])->middleware('confirm.password')->name('schools.reset');
        // Enable or block result entry for one or more schools in a session (asks for the password).
        Route::post('result-entry', [Admin\ResultEntryController::class, 'update'])->middleware('confirm.password')->name('result-entry.update');
        // Letters: which colleges may generate them, revoking, certificate flag, wording (all ask for the password).
        Route::middleware('confirm.password')->group(function () {
            Route::post('letters/switch', [Admin\LetterSwitchController::class, 'update'])->name('letters.switch');
            Route::post('letters/{letter}/revoke', [LetterController::class, 'revoke'])->name('letters.revoke');
            Route::post('students/{student}/certificate', [LetterController::class, 'certificate'])->name('students.certificate');
            Route::put('letters/wording', [LetterController::class, 'updateWording'])->name('letters.wording.update');
            // Matric numbers: only KASU corrects one, or fills in the missing ones.
            Route::put('students/{student}/matric', [Admin\MatricController::class, 'update'])->name('students.matric');
            Route::post('students/generate-matric', [Admin\MatricController::class, 'generateMissing'])->name('students.generate-matric');
        });
        Route::get('letters/wording', [LetterController::class, 'wording'])->name('letters.wording');

        Route::get('programmes', [Admin\ProgrammeController::class, 'index'])->name('programmes.index');
        Route::post('programmes', [Admin\ProgrammeController::class, 'store'])->name('programmes.store');
        Route::put('programmes/{programme}', [Admin\ProgrammeController::class, 'update'])->name('programmes.update');
        Route::delete('programmes/{programme}', [Admin\ProgrammeController::class, 'destroy'])->name('programmes.destroy');


        Route::get('sessions', [Admin\SessionController::class, 'index'])->name('sessions.index');
        Route::post('sessions', [Admin\SessionController::class, 'store'])->name('sessions.store');
        Route::put('sessions/{session}', [Admin\SessionController::class, 'update'])->name('sessions.update');

        Route::get('grading', [Admin\GradingController::class, 'index'])->name('grading.index');
        // Sensitive changes ask for the password again (15-minute window).
        Route::middleware('confirm.password')->group(function () {
            Route::put('grading/{session}', [Admin\GradingController::class, 'updateScale'])->name('grading.scale');
            Route::put('class-bands', [Admin\GradingController::class, 'updateClassBands'])->name('grading.classes');
            Route::put('special-codes', [Admin\GradingController::class, 'updateCodes'])->name('grading.codes');

            Route::post('signatories/{session}', [Admin\SignatoryController::class, 'store'])->middleware('throttle:uploads')->name('signatories.store');
            Route::post('signatories/{session}/copy', [Admin\SignatoryController::class, 'copy'])->name('signatories.copy');
            Route::post('signatory/{signatory}', [Admin\SignatoryController::class, 'update'])->middleware('throttle:uploads')->name('signatories.update');
            Route::delete('signatory/{signatory}', [Admin\SignatoryController::class, 'destroy'])->name('signatories.destroy');

            Route::post('settings', [Admin\SettingController::class, 'update'])->middleware('throttle:uploads')->name('settings.update');
        });
        Route::get('signatories', [Admin\SignatoryController::class, 'index'])->name('signatories.index');
        Route::get('settings', [Admin\SettingController::class, 'index'])->name('settings.index');
        Route::get('audit', [Admin\AuditController::class, 'index'])->name('audit.index');
    });

    // Curricula: KASU staff can view; KASU admins and users with the manage_curriculum duty change them.
    Route::prefix('admin')->name('admin.')->group(function () {
        Route::get('curricula', [Admin\CurriculumController::class, 'index'])->name('curricula.index');
        Route::get('intakes', [Admin\CurriculumController::class, 'intakes'])->name('intakes.index');
        Route::middleware(['can:manage-curriculum', 'confirm.password'])->group(function () {
            Route::post('curricula', [Admin\CurriculumController::class, 'store'])->name('curricula.store');
            Route::put('curricula/{curriculum}', [Admin\CurriculumController::class, 'update'])->name('curricula.update');
            Route::delete('curricula/{curriculum}', [Admin\CurriculumController::class, 'destroy'])->name('curricula.destroy');
            Route::post('curricula/{curriculum}/copy', [Admin\CurriculumController::class, 'copy'])->name('curricula.copy');
            Route::post('curricula/{curriculum}/status', [Admin\CurriculumController::class, 'setStatus'])->name('curricula.status');
            Route::post('curricula/{curriculum}/courses', [Admin\CurriculumController::class, 'storeCourse'])->name('curricula.courses.store');
            Route::put('curricula/{curriculum}/courses/{course}', [Admin\CurriculumController::class, 'updateCourse'])->name('curricula.courses.update');
            Route::delete('curricula/{curriculum}/courses/{course}', [Admin\CurriculumController::class, 'destroyCourse'])->name('curricula.courses.destroy');
            Route::put('curricula/{curriculum}/elective-rules', [Admin\CurriculumController::class, 'saveRules'])->name('curricula.rules');
            Route::put('intakes', [Admin\CurriculumController::class, 'saveIntake'])->name('intakes.save');
        });
    });
    // Read-only view of one curriculum, also for schools whose students follow it.
    Route::get('curricula/{curriculum}', [Admin\CurriculumController::class, 'show'])->name('curricula.show');

    Route::middleware('role:super_admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('users', [Admin\UserController::class, 'index'])->name('users.index');
        Route::middleware('confirm.password')->group(function () {
            Route::post('users', [Admin\UserController::class, 'store'])->name('users.store');
            Route::put('users/{user}', [Admin\UserController::class, 'update'])->name('users.update');
            Route::post('users/{user}/reset-password', [Admin\UserController::class, 'resetPassword'])->name('users.reset');
            Route::post('users/{user}/reset-two-factor', [TwoFactorController::class, 'reset'])->name('users.reset-2fa');
        });

        Route::get('backups', [Admin\BackupController::class, 'index'])->name('backups.index');
        Route::get('backups/download', [Admin\BackupController::class, 'download'])->middleware('confirm.password')->name('backups.download');
    });

    // School profile
    Route::middleware('role:school_admin')->prefix('school')->name('school.')->group(function () {
        Route::get('profile', [SchoolProfileController::class, 'show'])->name('profile');
        Route::post('profile', [SchoolProfileController::class, 'update'])->middleware('throttle:uploads')->name('profile.update');
        Route::post('users', [SchoolProfileController::class, 'addUser'])->name('users.store');
        Route::post('users/{user}/toggle', [SchoolProfileController::class, 'toggleUser'])->name('users.toggle');

        // Result officers: added by the school admin, assigned courses per session.
        Route::get('officers', [SchoolOfficerController::class, 'index'])->name('officers.index');
        Route::post('officers/copy', [SchoolOfficerController::class, 'copy'])->name('officers.copy');
        Route::middleware('confirm.password')->group(function () {
            Route::post('officers', [SchoolOfficerController::class, 'store'])->name('officers.store');
            Route::put('officers/{user}', [SchoolOfficerController::class, 'update'])->name('officers.update');
            Route::post('officers/{user}/reset-password', [SchoolOfficerController::class, 'resetPassword'])->name('officers.reset');
        });
        Route::post('officers/{user}/toggle', [SchoolOfficerController::class, 'toggle'])->name('officers.toggle');
    });

    // Students
    // Excel imports for bulk records. Each importer checks its own permission (same as the single form)
    // and asks for the password again on save where that form does.
    $importTypes = implode('|', array_keys(\App\Services\Imports\Imports::TYPES));
    Route::get('imports/{type}/template', [ImportController::class, 'template'])->where('type', $importTypes)->name('imports.template');
    Route::post('imports/{type}/preview', [ImportController::class, 'preview'])->where('type', $importTypes)->middleware('throttle:uploads')->name('imports.preview');
    Route::post('imports/batch/{batch}/commit', [ImportController::class, 'commit'])->middleware('throttle:uploads')->name('imports.commit');
    Route::post('imports/batch/{batch}/discard', [ImportController::class, 'discard'])->name('imports.discard');
    Route::get('imports/logins/{token}', [ImportController::class, 'logins'])->where('token', '[A-Za-z0-9]{48}')->name('imports.logins');

    Route::get('students', [StudentController::class, 'index'])->name('students.index');
    Route::post('students', [StudentController::class, 'store'])->name('students.store');
    Route::get('students/template', [StudentController::class, 'template'])->name('students.template');
    Route::post('students/upload', [StudentController::class, 'uploadPreview'])->middleware('throttle:uploads')->name('students.upload');
    Route::post('students/upload/{batch}/commit', [StudentController::class, 'uploadCommit'])->middleware('throttle:uploads')->name('students.upload.commit');
    Route::post('students/promote', [StudentController::class, 'promote'])->name('students.promote');
    Route::get('students/electives', [StudentController::class, 'electives'])->name('students.electives');
    Route::post('students/electives', [StudentController::class, 'saveElectives'])->name('students.electives.save');
    Route::get('students/{student}', [StudentController::class, 'show'])->name('students.show');
    Route::put('students/{student}', [StudentController::class, 'update'])->name('students.update');
    Route::post('students/{student}/status', [StudentController::class, 'setStatus'])->name('students.status');
    Route::post('students/{student}/curriculum', [StudentController::class, 'changeCurriculum'])->middleware('confirm.password')->name('students.curriculum');

    // Letters (PDF only): college admins when KASU has enabled them, KASU admins always.
    Route::get('letters', [LetterController::class, 'index'])->name('letters.index');
    Route::get('letters/bulk', [LetterController::class, 'bulk'])->name('letters.bulk');
    Route::get('letters/{student}/{type}', [LetterController::class, 'show'])->whereIn('type', ['admission', 'twc'])->name('letters.show');

    // Score entry
    Route::get('scores/course', [ScoreController::class, 'byCourse'])->name('scores.course');
    Route::get('scores/student', [ScoreController::class, 'byStudent'])->name('scores.student');
    Route::get('scores/broadsheet', [ScoreController::class, 'broadsheet'])->name('scores.broadsheet');
    Route::get('scores/upload', [ScoreController::class, 'upload'])->name('scores.upload');
    Route::post('scores/save', [ScoreController::class, 'save'])->middleware('throttle:uploads')->name('scores.save');
    Route::post('scores/paste', [ScoreController::class, 'paste'])->middleware('throttle:uploads')->name('scores.paste');
    Route::get('scores/template/{type}', [ScoreController::class, 'template'])->whereIn('type', ['course', 'semester'])->name('scores.template');
    Route::post('scores/upload/{type}', [ScoreController::class, 'uploadPreview'])->middleware('throttle:uploads')->whereIn('type', ['course', 'semester'])->name('scores.upload.preview');
    Route::post('scores/upload-batch/{batch}/commit', [ScoreController::class, 'uploadCommit'])->middleware('throttle:uploads')->name('scores.upload.commit');
    Route::post('scores/upload-batch/{batch}/discard', [ScoreController::class, 'discard'])->name('scores.upload.discard');
    Route::get('scores/double', [DoubleEntryController::class, 'index'])->name('scores.double');
    Route::post('scores/double', [DoubleEntryController::class, 'save'])->middleware('throttle:uploads')->name('scores.double.save');
    Route::post('scores/double/accept', [DoubleEntryController::class, 'acceptMatches'])->name('scores.double.accept');
    Route::post('scores/double/resolve', [DoubleEntryController::class, 'resolve'])->middleware('confirm.password')->name('scores.double.resolve');

    // Approvals and amendments
    Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals.index');
    Route::post('approvals/submit', [ApprovalController::class, 'submit'])->name('approvals.submit');
    Route::post('approvals/return', [ApprovalController::class, 'returnBatch'])->middleware('confirm.password')->name('approvals.return');
    Route::post('approvals/approve', [ApprovalController::class, 'approve'])->middleware('confirm.password')->name('approvals.approve');
    Route::post('approvals/recalculate', [ApprovalController::class, 'recalculate'])->name('approvals.recalculate');
    Route::get('amendments', [AmendmentController::class, 'index'])->name('amendments.index');
    Route::post('amendments', [AmendmentController::class, 'store'])->middleware('confirm.password')->name('amendments.store');
    Route::post('amendments/{amendment}/decide', [AmendmentController::class, 'decide'])->middleware('confirm.password')->name('amendments.decide');

    // Results
    Route::get('results', [ResultController::class, 'index'])->name('results.index');
    Route::get('results/pdf', [ResultController::class, 'pdf'])->name('results.pdf');
    Route::get('results/excel', [ResultController::class, 'excel'])->name('results.excel');
});

require __DIR__.'/auth.php';
