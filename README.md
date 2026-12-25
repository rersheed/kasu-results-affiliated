# KASU Affiliated Colleges Result Processing

A standalone Laravel 12 + React (Inertia) system for Kaduna State University's Institute of Education.
It covers result processing for affiliated diploma colleges: college onboarding, student registration,
course registration (core automatic, electives by college, carry-overs automatic), score entry in seven
ways, GPA/CGPA calculation, submit/return/approve workflow, amendments, and signed result sheets
(screen, print, PDF, Excel) with QR verification.

## Requirements
- PHP 8.2+ with extensions: gd, zip, mbstring, xml, pdo_mysql (or pdo_sqlite), fileinfo
- Composer, Node 18+ (only to rebuild the frontend; `public/build` is already included)
- MySQL 5.7+/MariaDB 10.3+ (production) or SQLite (local)

## Local setup
```bash
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite            # or set DB_* for MySQL in .env
php artisan migrate --seed                # base data only (sessions, grading, codes, super admin)
# or: php artisan migrate --seed --seeder=DemoSeeder   (sample colleges, students and results)
php artisan storage:link
npm install && npm run build              # only if you change the frontend
php artisan serve
```

## Deploying on cPanel (shared hosting)
1. Upload the project (without `node_modules`) to a folder above `public_html`, e.g. `~/kasu-results`.
2. Point the domain/subdomain document root to `~/kasu-results/public`
   (or copy `public/*` into `public_html` and fix the two paths in `index.php`).
3. Create a MySQL database and user in cPanel, then in `.env` set `DB_CONNECTION=mysql`, `DB_HOST`,
   `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`, `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`.
4. In cPanel Terminal: `composer install --no-dev -o`, `php artisan key:generate`,
   `php artisan migrate --seed --force`, `php artisan storage:link`, `php artisan optimize`.
5. Set mail settings (`MAIL_*`) so college logins are emailed. Without them, the password is still shown
   once on screen to the admin who created the account.
6. Log in as `superadmin@kasu.edu.ng` / `password`. You must choose a new password and set up two-step
   login before anything else.
7. Add the cron job for backups and clean-up (see "Backups" below), then run
   `php artisan app:security-check` and fix every FAIL.

### Updating a live server without Terminal
Upload the new files, then add a **one-time** cron job in cPanel › Cron Jobs (e.g. 5 minutes from now)
and delete it once it has run:

```bash
(cd ~/kasu-results && /usr/local/bin/php artisan migrate --force && /usr/local/bin/php artisan students:generate-matric && /usr/local/bin/php artisan optimize:clear) >> ~/kasu-results/storage/logs/update.log 2>&1
```

`migrate --force` runs only the migrations not yet run, so it is safe to repeat. Check
`storage/logs/update.log` afterwards. Use the PHP path your host shows in cPanel (often `/usr/local/bin/php`
or `/opt/cpanel/ea-php83/root/usr/bin/php`).

## Logins (demo data)
All demo passwords are `password`. The super admin and KASU admins are asked to set up two-step login at
their first sign-in (scan the QR code with Google or Microsoft Authenticator). `DemoSeeder` refuses to run
when `APP_ENV=production`.

| Role | Email |
| --- | --- |
| Super admin | superadmin@kasu.edu.ng |
| KASU result admin | admin@kasu.edu.ng |
| Second KASU admin (approves amendments, settles double entry) | admin2@kasu.edu.ng |
| KASU result officer | officer@kasu.edu.ng |
| College admin, Unity College (full 4-semester class) | college@unitycollege.example |
| College admin, Crescent College (new class) | college@crescent.example |
| College result officer, Crescent College (two Diploma 1 first-semester courses) | officer@crescent.example |

College names and people in the demo data are invented. The demo officer's courses are in Crescent's
2025/2026 first semester, which the demo has already submitted to KASU, so they open read-only; give the
officer second-semester courses under My college › Result officers to try score entry.

## Roles
| Role | Added by | Can do |
| --- | --- | --- |
| Super admin | (seeded) | Everything, plus Users & roles, backups and the Help page |
| KASU result admin | Super admin | Setup (colleges, programmes, curricula, sessions, grading, signatories, settings), enable or block result entry, enter any semester (including Diploma 2, Second Semester), return and approve results, amendments |
| KASU result officer | Super admin | Enter scores, limited to the colleges and courses on their duties; view results |
| College admin | KASU admin (with the college) | Their college only: profile, students, course registration, result officers, enter scores for any course, submit semesters 1–3 |
| College result officer | The college admin (no KASU approval) | Their college only: enter scores for the courses assigned to them in the session (by course, by student, broadsheet grid, Excel upload); view students, broadsheets and results, print and download. Cannot submit, register or edit students, change course registration, edit the college profile, manage users or request amendments |

Every score change is in the audit log with the name of the person who made it.

## Where things are
- `app/Services/ResultCalculator.php` — GPA, CGPA, carry-overs, remarks, graduation
- `app/Services/SemesterPlanner.php` — who enters which semester, upload order, locks
- `app/Services/ScoreService.php` — score validation, CA/exam, special codes, audit
- `app/Services/ExcelService.php` — templates and uploads (students, per course, per semester)
- `app/Services/SchoolOfficers.php` — college result officers and their course assignments
- `app/Models/ResultEntryPermission.php` — result entry enabled or blocked per college per session
- `app/Services/Imports/` — Excel imports for bulk records (shared engine `Importer.php`, one class per record type)
- `app/Services/ResultSheet.php` + `resources/views/pdf/result.blade.php` — result views and PDF
- `resources/js/Pages` — React screens; `resources/js/Components/ScoreGrid.jsx` — score grid

## Curricula and intakes
Courses belong to a **curriculum**: a programme's core and elective courses for all four semesters
(D1 S1, D1 S2, D2 S1, D2 S2) plus elective-unit rules. Each **intake** (the class that entered a
programme in a session) is mapped to one curriculum and its students follow it from Diploma 1 to the end.
So in one session, Diploma 2 can be on an older curriculum and Diploma 1 on a newer one.

- **Setup › Curricula**: list per programme (status, intakes, students). New, Copy (all four semesters and
  elective rules into a draft), Edit, Activate, Retire. A draft can be changed freely. Once students have
  registrations, used courses can only have their title and credit units changed (GPA/CGPA are
  recalculated) and cannot be removed; a new core course can optionally be registered for existing
  students of the curriculum. Retired curricula are read-only. Every change is in the audit log.
- **Setup › Intake mapping**: programme × entry session → curriculum. Creating a session maps the new intake
  to the previous intake's curriculum by default (you can choose another or leave it unmapped). Colleges
  cannot register new students for an unmapped intake ("No curriculum is set for the 2026/2027 intake of
  DPE. Ask KASU to assign one.").
- **Student page**: shows the student's curriculum; KASU can change it for a transferred or repeating
  student (reason required, audit logged; existing registrations and scores are not touched).
- **Who can change curricula**: super admin, KASU admins, and KASU officers given the *Manage curriculum*
  duty in Users & roles. Colleges and other officers can only view the curriculum of their students.
- **Course registration** groups a class by curriculum when it mixes curricula (e.g. spillovers). On
  broadsheets each course is one column; when two curricula have different courses with the same code,
  the column is labelled with its curriculum, e.g. `EDU 211 (2024)`, also in Excel templates.

Upgrading an existing installation: **back up the database first**, then `php artisan migrate --force`.
The migration turns each programme's course structure of a session into a curriculum named
`<PROG> <session> curriculum`, maps that session's intake to it and sets each student's curriculum from
their entry session. Course ids and registrations do not change, so stored results stay exactly the same.
Students who entered in a session without a course structure get no curriculum until their intake is mapped.

Demo data: DPE has `DPE 2024 Curriculum` (2024/2025 intake) and `DPE 2025 Curriculum` (2025/2026 intake: a
copy with EDU 113 revised and the new elective PES 217); DIS has one curriculum for both intakes.

## Excel imports (bulk records)
Wherever many records may be entered there are **Download template** and **Upload Excel** buttons next to
the Add button. The flow is always: download the template → fill it in Excel → upload → **preview** →
**Save** → summary. Nothing is saved until Save is pressed.

| Records | Where | Who | Matched by |
|---|---|---|---|
| Colleges (with first admin login) | Setup › Colleges | KASU admins | college code |
| Programmes | Setup › Programmes | KASU admins | programme code |
| Courses of a curriculum | Curriculum page | KASU admins, *Manage curriculum* | course code in that curriculum |
| Intake → curriculum | Setup › Intake mapping | KASU admins, *Manage curriculum* | programme + intake session |
| KASU staff users and duties | Users & roles | Super admin | email |
| College users | College profile | College admin (if extra users are allowed) | email |
| Result officers and their courses | My college › Result officers | College admin | email + programme (all rows must be correct, or nothing is saved) |
| Electives of a class | Course registration | College admin, KASU admins | matric no (old "Reg no" files still work) |
| Student details | Students › Update details | College admin, KASU admins | matric no (old "Reg no" files still work) |
| Grading bands of a session | Grading | KASU admins | grade (the file is the whole scale) |

- **Templates** have a title and instructions, a bold frozen heading row, one example row and Excel
  dropdowns for fixed values (level, semester, core/elective, role, sex, Yes/No, programme code, session).
  The allowed values are on a hidden "Lists" sheet. Most imports can also be downloaded **filled with the
  current records** (e.g. the current course list of a curriculum), so you edit the last version instead
  of retyping it; electives and student details always come filled in.
- **Preview** shows each row as Create, Update (with old → new values), No change, or Error with the reason
  in plain words ("Programme code DPX does not exist", "Duplicate of row 7", "Email already used by another
  account"). Rows with errors are skipped; the rest can be saved. The same file uploaded again shows
  everything as No change.
- **Saving** checks every row again inside one database transaction, with the same permissions and
  validation rules as the single Add/Edit form, and records an `upload_batches` row and an audit log entry
  (plus the usual per-record entries for courses, intakes, users, students and grading). Where the single
  form asks for the password again (courses, intakes, users, grading), saving the import does too.
- **Rules kept from the screens**: courses with registrations only change title and credit units (GPA and
  CGPA are recalculated); the optional *Remove courses not in this file* lists what it would remove in the
  preview and never removes a course in use. Electives with scores stay registered; elective-unit limits
  show warnings. Student details: only changed cells are saved, the name + date of birth duplicate check
  applies, and reg no, programme and entry session cannot change. Grading bands must not overlap and must
  cover 0–100.
- **New logins** (colleges, staff, college users) get a temporary password that must be changed at first
  login. They are shown once after saving, with a **Download logins (.xlsx)** link that works once and
  expires after 10 minutes. The passwords are never written to the database, the upload batch or the audit
  log; for the download they are kept encrypted in the cache only, for at most 10 minutes. New college
  admins are also emailed, as with the single form.
- Files: .xlsx, .xls or .csv up to 10 MB, stored outside `public/` and deleted after 30 days. Text that
  would start an Excel formula (`=`, `+`, `-`, `@`) is written with a leading quote.

## College result officers
A college admin opens **My college › Result officers**, presses **Add officer**, and ticks the courses the
officer may enter scores for. The officer can sign in at once; the temporary password is shown once on
screen and emailed, and must be changed at first sign-in. The admin can edit, deactivate, reactivate and
reset the password of the college's officers (another college's admin cannot).

- **Assignments** are a course code in a programme, **per session**, so they can change each year and stay
  valid when the programme's curriculum changes. **Copy last session's assignments** fills a new session
  from the previous one. The Excel template does the same in bulk (one row per officer and programme).
- **What officers see:** score pages list only their courses for entry. The broadsheet grid and the
  by-student page show every course, with the others read-only. The server refuses any other course with
  403, including the Excel upload (per course) and paste. In a per-semester upload, columns of other
  courses are reported as errors and not read.
- **What officers cannot do:** submit a semester, register or edit students, change course registration,
  edit the college profile, manage users or request amendments. These menu items are hidden and the routes
  return 403.

## Result entry control
KASU admins decide which colleges may enter results, per college **per session** (enabled, by whom, when,
and an optional note such as "Fees paid, documents complete").

- **New sessions:** every college starts **blocked** in a new session, and so does a new college for the
  current and later sessions, until a KASU admin enables it. When this feature was installed, every
  existing college was enabled for every existing session.
- **Where:** the **Colleges** page has a *Result entry* column for the chosen session (Enabled in green,
  Blocked in grey) with Enable/Block, a filter, and a bulk action for the selected colleges. The Approvals
  page shows the same status next to each college. The KASU dashboard counts *Colleges blocked from result
  entry* and links to the filtered list.
- **Each change** asks for the password and is written to the audit log. A reason typed when blocking is
  shown to the college.
- **While blocked**, the college admin and officers can still sign in, view everything, register students
  and do course registration. Nobody at the college can enter, change, upload or submit scores for that
  session. The server checks every write path (grid and paste saves, Excel uploads at preview and at save,
  submit); double entry is KASU-only. A banner on the college dashboard and score pages says "Result entry
  for 2025/2026 is not yet enabled by KASU. Contact the Institute of Education.", followed by the reason.
- **KASU's own entry** of Diploma 2, Second Semester is not affected. Enabling the college again lets entry
  continue from where it stopped; nothing is deleted.

## Matric numbers
Every student gets a matric number automatically, added one at a time or by Excel upload:
`KASU/DE/QSE/IIS/25/1001` = `KASU/DE` / programme code / college code / entry session (start year
2025 → `25`) / serial.

- **Counters:** one per programme + college + entry session (`matric_sequences`), starting at 1001. A
  number is never reused, even when a student is deleted, and the serial keeps counting past 9999 (10000).
  Numbers are taken inside a transaction with the counter row locked, and `students.matric_no` is unique,
  so two uploads at the same time cannot get the same number. In an Excel upload, rows are numbered in
  file order.
- **Existing numbers:** the student template has an optional "Matric number (leave blank)" column. Fill
  it only for a student who already has a number: it must match the format of that student's programme,
  college and entry session and be unused; the counter then moves past it.
- **Corrections:** colleges cannot change a matric number. A KASU admin can correct one on the student's
  page (reason required, password confirmation, audit log).
- **Missing codes:** if the programme or the college has no code, adding students is refused with a
  message asking a KASU admin to set it.
- **Older students:** students registered before matric numbers keep their old registration number
  (`reg_no`) until they get one. Run `php artisan students:generate-matric`, or press **Generate missing
  matric numbers** under Administration › Settings: students without a number get one in the order they
  were added; students who have a number are not touched. Score pastes and Excel uploads accept either
  number, and old templates headed "Reg no" still work.
- The matric number replaces the registration number on result sheets, statements of result,
  broadsheets, Excel exports and letters.

## Letters (admission and To Whom It May Concern)
PDF only (streamed; no Excel or editable copy). Same header as the result sheets (KASU logo, university,
Institute of Education, faded logo watermark, page footer), a reference number such as
`KASU/IOE/ADM/2026/000123` or `KASU/IOE/TWC/2026/000045`, the Director's signature (the signatory whose
title matches the "Signed by" setting, latest session) and a QR code that opens `/verify/...`, which shows
the letter type, student, date issued and **Valid** or **Revoked**.

- **KASU control:** *Letters enabled* is a per-college switch (starts **off**) on the Affiliated colleges
  page, with Enable/Disable buttons and a bulk action; password confirmation and audit log. KASU admins can
  always generate both letters for any student.
- **Who:** college admins only (not result officers), and only when their college's letters are enabled.
- **Admission letter:** any registered student of the college.
- **To Whom It May Concern:** only when Diploma 1 S1 and S2 and Diploma 2 S1 and S2 are all approved, no
  amendment is pending and the student has no outstanding courses (graduated). Until then the button is
  disabled with the reason ("Available when all four semesters are approved."). It states the CGPA and
  class of diploma and that it is issued pending the award of the certificate.
- **Certificate issued:** a KASU admin marks it per student (date and by whom). After that the college can
  no longer generate the To Whom It May Concern letter; KASU still can, marked **Re-issued**.
- **Records:** every letter is stored (`letters`: type, student, reference, generated by, date, downloads).
  Downloading the same letter again gives the same reference. KASU can revoke a letter (reason required);
  verification then shows "Revoked" and the next download gets a new reference.
- **Where:** Students › **Letters** (college sidebar when enabled, KASU sidebar): list with filters
  (college, programme, entry session, status), a button for each letter, and one merged PDF for a whole
  programme and entry session (one letter per page). The buttons are also on the student's page.
- **Wording:** Letters › *Letter wording* (KASU admins): headings and text with placeholders `{name}`,
  `{matric}`, `{programme}`, `{college}`, `{session}` (entry session), `{entry_session}`,
  `{final_session}`, `{cgpa}`, `{class}`, `{date}`. Default text is built in.

## Help page
**Help** is the last item in the sidebar for every role. It shows demo videos, a FAQ and a contact line.

- **Videos** (`help_videos`): title, description, audience, YouTube video id, duration text, order and
  shown/hidden. KASU staff see `kasu` and `all` videos, college admins and college result officers `school` and `all`; the super admin
  sees everything. Two videos are added by the migration with no link yet ("Video coming soon").
- The **super admin** manages the list on the Help page itself (**Manage videos**: add, edit, reorder,
  hide). Any YouTube link form works (youtu.be/…, youtube.com/watch?v=…, /shorts/…); only the video id is
  stored and links to other sites are refused. Videos are embedded from `www.youtube-nocookie.com`.
- **FAQ** (`help_faqs`) works the same way (**Manage FAQ**); eight questions are added by the migrations (including "How do I add a result officer?" and "Why can't my college enter results?").
  The **contact line** ("For help contact: …") is a setting the super admin edits on the page.
- **Viewing records** (`help_video_views`): the YouTube IFrame API sends small events per user and video
  (play, progress at most every 15 seconds while playing, pause, end). Stored: first and last opened,
  number of plays, furthest second watched, and completed when 90% is reached. Users see a **Watched**
  tick on completed videos.
- **Viewing report** (super admin tab): per video, people who played it, completed it and total plays,
  by role and (for college videos) by college, plus who in the audience has not watched yet. **Export to
  Excel** gives the same as four sheets.
- **Content-Security-Policy**: YouTube frames (`frame-src https://www.youtube-nocookie.com
  https://www.youtube.com`) and the IFrame API scripts (`https://www.youtube.com/iframe_api` and the
  player script under `https://www.youtube.com/s/player/`) are allowed **only on the Help page**; every
  other page sends `frame-src 'none'`.

## Settings to confirm with KASU
All of these are editable in the app (Settings, Grading): grading bands, CGPA bands for classes of diploma,
how retaken courses count (both attempts or replace), probation CGPA, CA and exam maximums, college name,
signatories (the Director signs letters), the wording of admission and To Whom It May Concern letters, and
whether colleges see semester-4 results before approval.

## Security

### Signing in
- **Two-step login (TOTP).** Required for super admins and KASU admins; KASU officers and college admins can
  turn it on under *My account*. After the password, users with two-step login must enter the 6-digit code
  before any other page. Users who must have it but have not set it up go to the setup page first.
  Setup gives 8 one-time recovery codes. They are shown once and stored hashed; each works once, and a used
  authenticator code cannot be replayed. The secret is stored encrypted (it needs `APP_KEY`; do not
  change the key, or everyone must set up two-step login again). Code attempts are limited to 5 a minute.
  A super admin can reset someone's two-step login (lost phone) from *Users & roles*; this is audit logged.
- **Passwords:** at least 10 characters with letters and numbers. In production they are also checked
  against known data breaches (haveibeenpwned, k-anonymity: only the first 5 characters of the hash are sent).
  This applies to the forced first-login change, *My account* and password reset.
- **Failed logins** are written to the audit log with the email tried, IP and browser (never the
  password), and so are successful logins. **10 failed logins within 60 minutes lock the account for
  30 minutes** ("Too many attempts. Try again later."), and the super admins get one email per lock. An
  admin password reset clears the lock. Laravel's own limit of 5 attempts a minute also applies.
- Login and *Forgot password* show the same message whether or not the email exists.

### Sessions
- `SESSION_DRIVER=database`, `SESSION_LIFETIME=30` minutes, HTTP-only, SameSite=lax.
  `SESSION_SECURE_COOKIE=true` needs HTTPS (docker-compose sets it to false for local http).
- *My account* lists where you are signed in and has **Log out other devices** (asks for the password).
- Deactivating a user, or an admin resetting their password or two-step login, ends all their sessions.

### Password confirmation before sensitive actions
These actions ask for the password again (once every 15 minutes, `AUTH_PASSWORD_TIMEOUT=900` seconds):
approve or return results, request or decide amendments, settle double-entry differences, grading,
settings, signatories, creating or editing users (college result officers too), resetting logins,
enabling or blocking result entry, curricula and intake mapping,
changing a student's curriculum, two-step login changes, and backup downloads. A modal asks for the
password and then the action continues. Pages opened by a link (backup download) use the full
*Confirm password* page and then continue.

### Headers, uploads, downloads
- Every web response sends `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`,
  `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` (no camera, microphone or
  location), and in production `Strict-Transport-Security`. There is also a Content-Security-Policy with a
  new nonce per request (scripts run only from the site itself or with that nonce). When `APP_ENV=local`
  the Vite dev server (`localhost:5173`) is allowed too.
- Uploaded images (signatures, logos) are decoded and re-encoded with GD as PNG or JPEG. Anything else is
  refused. They are served by `/media/...` (only the signatures, branding and school-logos folders) and
  never straight from `public/storage`.
- Uploaded Excel files are stored outside `public/` and deleted 30 days after upload (`uploads:prune`, daily).
- Excel downloads: a text cell starting with `=`, `+`, `-`, `@`, a tab or a carriage return gets a
  leading `'`, so a value such as `=HYPERLINK(...)` is shown as text and never runs. Numbers stay numbers.
- Rate limits: `/verify/{token}` 30 a minute per IP, `/media/*` 120 a minute per IP, and score saves and
  uploads 60 a minute per user.
- Record ids stay numeric. Every page and action checks that the user may see that college, class or
  student (colleges always get their own `school_id`).

### Audit log
Entries cannot be changed or deleted through the app: the model throws on update or delete, and there is no
screen to do it. On MySQL/MariaDB you can enforce this in the database too, by giving the app's database
user only SELECT and INSERT on `audit_logs`.
MySQL cannot take a right away from one table when it was granted for the whole database, so the grants
are per table. Run these as root, with your database and user names:

```sql
-- 1. Remove the database-wide grant.
REVOKE ALL PRIVILEGES ON kasu_results.* FROM 'kasu'@'localhost';

-- 2. Generate full rights on every table except audit_logs; run the statements this prints.
SELECT CONCAT('GRANT SELECT, INSERT, UPDATE, DELETE ON kasu_results.`', table_name, '` TO ''kasu''@''localhost'';')
FROM information_schema.tables WHERE table_schema = 'kasu_results' AND table_name <> 'audit_logs';

-- 3. The audit log: read and add only. (UPDATE of user_id only, so deleting a user can still set it to NULL.)
GRANT SELECT, INSERT ON kasu_results.audit_logs TO 'kasu'@'localhost';
GRANT UPDATE (user_id) ON kasu_results.audit_logs TO 'kasu'@'localhost';
FLUSH PRIVILEGES;
```

After this, run migrations (`php artisan migrate`) with an admin database user, because the app user can
no longer create or alter tables. Re-run step 2 after a migration adds a table.

### Backups
`spatie/laravel-backup` backs up the database and `storage/app/public` (signatures, logos) every day at
01:30 to `storage/app/backups` (not under `public/`). It keeps 14 daily and 8 weekly backups. If a backup
or its clean-up fails, the super admins get an email. Super admins can list and download backups under
*Administration › Backups* (asks for the password; downloads are audit logged).

The schedule needs one cron job. In cPanel, open *Cron Jobs* and add a job that runs **every minute**:

```
* * * * * cd /home/USER/kasu-results && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Use the PHP path your host gives (e.g. `/opt/cpanel/ea-php83/root/usr/bin/php`). The database dump needs
`mysqldump`. If it is not on the PATH, set `dump.dump_binary_path` for the connection in `config/database.php`.
Test it once with `php artisan backup:run`, and copy backups off the server now and then.

### Production check
```bash
php artisan app:security-check
```
This prints PASS/FAIL for: APP_DEBUG off, APP_ENV production, APP_KEY set, HTTPS APP_URL, secure session
cookie, `public/` as the document root (`.env`, logs and `composer.json` not reachable over HTTP), demo users
absent, super admin has two-step login and no default password, last backup under 26 hours old, and
`composer audit` clean. It exits with an error if any check fails. `--skip-http` and `--skip-composer`
skip the slow checks.

## Tests
```bash
php artisan test     # 218 tests, 2561 assertions
```
