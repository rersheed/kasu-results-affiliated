<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Document verification</title>
<link rel="icon" href="/favicon.ico">
<style>
 body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f6f4;margin:0;color:#1f2937}
 .card{max-width:560px;margin:48px auto;background:#fff;border-radius:12px;box-shadow:0 1px 3px rgba(0,0,0,.08);overflow:hidden}
 .top{padding:20px 24px;background:#14532d;color:#fff}.top h1{margin:0;font-size:18px}.top p{margin:4px 0 0;opacity:.85;font-size:13px}
 .body{padding:24px}.ok{color:#166534;background:#dcfce7;border-radius:8px;padding:10px 14px;font-weight:600}
 .bad{color:#991b1b;background:#fee2e2;border-radius:8px;padding:10px 14px;font-weight:600}.draft{color:#92400e;background:#fef3c7;border-radius:8px;padding:10px 14px;font-weight:600;margin-top:10px}
 dl{display:grid;grid-template-columns:140px 1fr;gap:8px 12px;font-size:14px;margin-top:18px}dt{color:#6b7280}
</style>
</head>
<body>
<div class="card">
  <div class="top" style="display:flex;align-items:center;gap:14px"><img src="/images/kasu-logo.png" alt="" style="height:52px;background:#fff;border-radius:8px;padding:4px"><div><h1>{{ \App\Models\Setting::get('university_name') }}</h1><p>{{ \App\Models\Setting::get('institute_name') }} · Document verification</p></div></div>
  <div class="body">
  @if ($print)
    <div class="ok">This result sheet was issued by the result portal.</div>
    @if ($print->is_draft)<div class="draft">It was printed as a DRAFT, before approval. It is not a final result.</div>@endif
    <dl>
      <dt>Reference</dt><dd>{{ $print->reference_no }}</dd>
      <dt>Document</dt><dd>{{ $print->summary }}</dd>
      <dt>Printed on</dt><dd>{{ $print->created_at->format('d M Y, H:i') }}</dd>
      <dt>Printed by</dt><dd>{{ $printedBy ?? '—' }}</dd>
    </dl>
  @elseif ($letter)
    @if ($letter->isRevoked())
      <div class="bad">Revoked. This letter was withdrawn by KASU on {{ $letter->revoked_at->format('d M Y') }} and is no longer valid.</div>
    @else
      <div class="ok">Valid. This letter was issued by the result portal.</div>
    @endif
    <dl>
      <dt>Letter</dt><dd>{{ $letter->type_label }}{{ ! empty($letter->snapshot['reissued']) ? ' (re-issued)' : '' }}</dd>
      <dt>Reference</dt><dd>{{ $letter->reference }}</dd>
      <dt>Student</dt><dd>{{ $letter->snapshot['name'] ?? $letter->student?->full_name }}</dd>
      <dt>Matric number</dt><dd>{{ $letter->snapshot['matric'] ?? $letter->student?->number }}</dd>
      <dt>College</dt><dd>{{ $letter->snapshot['college'] ?? $letter->student?->school?->name }}</dd>
      <dt>Programme</dt><dd>{{ $letter->snapshot['programme'] ?? '' }}</dd>
      @if ($letter->type === 'twc')<dt>CGPA / class</dt><dd>{{ $letter->snapshot['cgpa'] ?? '' }} · {{ $letter->snapshot['class'] ?? '' }}</dd>@endif
      <dt>Date issued</dt><dd>{{ $letter->created_at->format('d M Y') }}</dd>
      <dt>Status</dt><dd>{{ $letter->isRevoked() ? 'Revoked' : 'Valid' }}</dd>
    </dl>
  @else
    <div class="bad">No result sheet or letter matches this code. The document may be forged.</div>
  @endif
  </div>
</div>
</body>
</html>
