@php
    $fmt = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $byPos = collect($signatories)->groupBy('position');
    $landscape = $r['paper'][1] === 'landscape';
@endphp
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $r['filename'] }}</title>
<style>
    @page { margin: 200px 26px 128px 26px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 8px; color: #111; }
    header { position: fixed; top: -186px; left: 0; right: 0; height: 180px; text-align: center; }
    header img.logo { height: 58px; }
    header .uni { font-size: 15px; font-weight: bold; letter-spacing: 0.5px; margin-top: 3px; }
    header .college { font-size: 10.5px; margin-top: 1px; }
    header .inst { font-size: 10.5px; font-weight: bold; }
    header .school { font-size: 12.5px; font-weight: bold; margin-top: 4px; color: #14532d; }
    header .prog { font-size: 10px; margin-top: 1px; }
    header .title { font-size: 10.5px; font-weight: bold; margin-top: 4px; text-transform: uppercase; border-top: 1px solid #14532d; border-bottom: 1px solid #14532d; padding: 3px 0; }
    footer { position: fixed; bottom: -116px; left: 0; right: 0; height: 104px; }
    .sigs td { vertical-align: bottom; text-align: center; font-size: 7.5px; padding: 0 8px; }
    .sigs img { height: 30px; }
    .sigs .line { border-top: 1px solid #333; margin-top: 2px; padding-top: 2px; font-weight: bold; font-size: 8px; }
    .qr { text-align: right; font-size: 6.5px; color: #444; }
    .qr img { width: 58px; height: 58px; }
    .note { font-size: 6.5px; color: #555; text-align: center; margin-top: 3px; }
    .wm-logo { position: fixed; top: 22%; left: 0; right: 0; text-align: center; }
    .wm-logo img { width: {{ $landscape ? '300px' : '340px' }}; }
    .wm { position: fixed; top: 34%; left: 0; right: 0; text-align: center; font-size: 110px; font-weight: bold; color: #b91c1c; opacity: 0.10; transform: rotate(-28deg); }
    table.grid { width: 100%; border-collapse: collapse; }
    table.grid th, table.grid td { border: 0.6px solid #555; padding: 2px 3px; }
    table.grid th { background: #e8f0ea; font-size: 7px; }
    table.grid td.n, table.grid th.n { text-align: center; }
    table.grid tr { page-break-inside: avoid; }
    .muted { color: #555; }
    .bold { font-weight: bold; }
    .meta td { padding: 2px 6px 2px 0; font-size: 9px; }
    .cards td { border: 0.6px solid #888; padding: 6px; text-align: center; font-size: 9px; }
    .cards .big { font-size: 15px; font-weight: bold; }
    .key { font-size: 7px; color: #444; margin-top: 4px; }
</style>
</head>
<body>
<header>
    @if (is_file($h['logo_path']))<img class="logo" src="{{ $h['logo_path'] }}">@endif
    <div class="uni">{{ strtoupper($h['university']) }}</div>
    <div class="college">{{ $h['college'] }}</div>
    <div class="inst">{{ $h['institute'] }}</div>
    <div class="school">{{ $h['school'] }}</div>
    <div class="prog">{{ $h['programme'] }}</div>
    <div class="title">{{ $h['title'] }}{{ $r['view'] !== 'broadsheet' ? ' — '.\App\Http\Controllers\ResultController::VIEWS[$r['view']] : '' }}</div>
</header>

<footer>
    <table width="100%"><tr>
        <td width="82%">
            <table class="sigs" width="100%"><tr>
                @foreach (['left', 'center', 'right'] as $pos)
                    <td width="33%">
                        @foreach ($byPos[$pos] ?? [] as $s)
                            @if ($s['signature_path'] && is_file($s['signature_path']))<img src="{{ $s['signature_path'] }}"><br>@else<br><br><br>@endif
                            <div class="line">{{ $s['name'] }}</div>
                            <div>{{ $s['title'] }}</div>
                            <div class="muted">Date: ____________</div>
                        @endforeach
                    </td>
                @endforeach
            </tr></table>
            <div class="note">{{ $footer }}</div>
        </td>
        <td width="18%" class="qr">
            <img src="{{ $qr }}"><br>
            Scan to verify<br>{{ $reference }}<br>Printed {{ $printedAt }}
        </td>
    </tr></table>
</footer>

@if (is_file($h['watermark_path']))<div class="wm-logo"><img src="{{ $h['watermark_path'] }}" style="{{ $h['watermark_faded'] ? '' : 'opacity: 0.08;' }}"></div>@endif
@if ($r['isDraft'])<div class="wm">DRAFT</div>@endif

<main>
@switch($r['view'])
@case('broadsheet')
    <table class="grid">
        <thead>
            <tr>
                <th class="n" rowspan="2">S/N</th><th rowspan="2">Matric No.</th><th rowspan="2">Name</th>
                @foreach ($d['courses'] as $c)<th class="n">{{ $c['code'] }}</th>@endforeach
                <th class="n" colspan="4">Current semester</th><th class="n" colspan="4">Cumulative</th><th rowspan="2">Remark</th>
            </tr>
            <tr>
                @foreach ($d['courses'] as $c)<th class="n">{{ $c['credit_units'] }} CU{{ $c['type'] === 'elective' ? ' (E)' : '' }}</th>@endforeach
                <th class="n">TCR</th><th class="n">TCE</th><th class="n">TWP</th><th class="n">GPA</th>
                <th class="n">CTCR</th><th class="n">CTCE</th><th class="n">CTWP</th><th class="n">CGPA</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($d['rows'] as $i => $row)
            @php $res = $row['result'] ?? []; @endphp
            <tr>
                <td class="n">{{ $i + 1 }}</td>
                <td style="white-space:nowrap">{{ $row['student']['reg_no'] }}</td>
                <td style="white-space:nowrap">{{ $row['student']['name'] }}</td>
                @foreach ($d['courses'] as $c)
                    @php $cell = $row['cells'][$c['id']] ?? null; @endphp
                    <td class="n" style="white-space:nowrap">@if (! $cell)<span class="muted">–</span>@elseif ($cell['code']){{ $cell['code'] }}@elseif ($cell['total'] !== null){{ $fmt($cell['total']) }} <b>{{ $cell['grade'] }}</b>@endif{{ $cell && $cell['carry'] ? '*' : '' }}</td>
                @endforeach
                <td class="n">{{ $res['tcr'] ?? '' }}</td><td class="n">{{ $res['tce'] ?? '' }}</td><td class="n">{{ isset($res['twp']) ? $fmt($res['twp']) : '' }}</td><td class="n bold">{{ isset($res['gpa']) ? number_format($res['gpa'], 2) : '' }}</td>
                <td class="n">{{ $res['ctcr'] ?? '' }}</td><td class="n">{{ $res['ctce'] ?? '' }}</td><td class="n">{{ isset($res['ctwp']) ? $fmt($res['ctwp']) : '' }}</td><td class="n bold">{{ isset($res['cgpa']) ? number_format($res['cgpa'], 2) : '' }}</td>
                <td>{{ $res['remark'] ?? '' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="key">Key: score and grade per course; * carry-over course; (E) elective; – not registered. TCR total credits registered, TCE total credits earned, TWP total weighted points; C = cumulative. Remark: Pass, or the courses to carry over.</div>
    @break

@case('summary')
    <table class="cards" width="100%"><tr>
        <td><div class="big">{{ $d['students'] }}</div>Students</td>
        <td><div class="big">{{ $d['passed_all'] }}</div>Passed all courses</td>
        <td><div class="big">{{ $d['with_carry_overs'] }}</div>With carry-overs</td>
        <td><div class="big">{{ $d['highest_gpa'] !== null ? number_format($d['highest_gpa'], 2) : '–' }}</div>Highest GPA</td>
        <td><div class="big">{{ $d['lowest_gpa'] !== null ? number_format($d['lowest_gpa'], 2) : '–' }}</div>Lowest GPA</td>
        <td><div class="big">{{ $d['average_gpa'] ?? '–' }}</div>Average GPA</td>
    </tr></table>
    <br>
    <table class="grid">
        <thead><tr><th>Course</th><th>Title</th><th class="n">CU</th><th class="n">Registered</th><th class="n">Scored</th><th class="n">Passed</th><th class="n">Pass rate</th><th>Grade distribution</th></tr></thead>
        <tbody>
        @foreach ($d['courses'] as $c)
            <tr><td>{{ $c['code'] }}</td><td>{{ $c['title'] }}</td><td class="n">{{ $c['credit_units'] }}</td><td class="n">{{ $c['registered'] }}</td><td class="n">{{ $c['scored'] }}</td><td class="n">{{ $c['passed'] }}</td><td class="n">{{ $c['pass_rate'] !== null ? $c['pass_rate'].'%' : '–' }}</td>
                <td>{{ collect($c['distribution'])->sortKeys()->map(fn ($n, $g) => "$g: $n")->implode('   ') }}</td></tr>
        @endforeach
        </tbody>
    </table>
    @break

@case('statement')
    <table class="meta">
        <tr><td class="bold">Name:</td><td>{{ $d['student']['full_name'] }}</td><td class="bold">Matric No.:</td><td>{{ $d['student']['reg_no'] }}</td></tr>
        <tr><td class="bold">Level:</td><td>Diploma {{ $d['level'] }}</td><td class="bold">Sex:</td><td>{{ $d['student']['sex'] }}</td></tr>
    </table><br>
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Course</th><th>Title</th><th class="n">CU</th>@if ($mode === 'split')<th class="n">CA</th><th class="n">Exam</th>@endif<th class="n">Total</th><th class="n">Grade</th><th class="n">GP</th><th class="n">Weighted</th></tr></thead>
        <tbody>
        @foreach ($d['courses'] as $i => $c)
            <tr><td class="n">{{ $i + 1 }}</td><td>{{ $c['code'] }}{{ $c['carry'] ? ' *' : '' }}</td><td>{{ $c['title'] }}</td><td class="n">{{ $c['credit_units'] }}</td>
                @if ($mode === 'split')<td class="n">{{ $fmt($c['ca']) }}</td><td class="n">{{ $fmt($c['exam']) }}</td>@endif
                <td class="n">{{ $fmt($c['total']) }}</td><td class="n bold">{{ $c['code_special'] ?: $c['grade'] }}</td><td class="n">{{ $fmt($c['grade_point']) }}</td><td class="n">{{ $fmt($c['weighted']) }}</td></tr>
        @endforeach
        </tbody>
    </table><br>
    @if ($res = $d['result'])
    <table class="grid" style="width:70%">
        <tr><th>TCR</th><th>TCE</th><th>TWP</th><th>GPA</th><th>CTCR</th><th>CTCE</th><th>CTWP</th><th>CGPA</th></tr>
        <tr><td class="n">{{ $res['tcr'] }}</td><td class="n">{{ $res['tce'] }}</td><td class="n">{{ $fmt($res['twp']) }}</td><td class="n bold">{{ number_format($res['gpa'], 2) }}</td><td class="n">{{ $res['ctcr'] }}</td><td class="n">{{ $res['ctce'] }}</td><td class="n">{{ $fmt($res['ctwp']) }}</td><td class="n bold">{{ number_format($res['cgpa'], 2) }}</td></tr>
    </table>
    <p class="bold">Remark: {{ $res['remark'] }}</p>
    @endif
    <div class="key">* carry-over course.</div>
    @break

@case('final')
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Matric No.</th><th>Name</th><th class="n">Total units</th><th class="n">Units passed</th><th class="n">Weighted points</th><th class="n">Final CGPA</th><th>Class of diploma</th><th>Status</th><th>Outstanding</th></tr></thead>
        <tbody>
        @foreach ($d['rows'] as $i => $row)
            <tr><td class="n">{{ $i + 1 }}</td><td>{{ $row['student']['reg_no'] }}</td><td>{{ $row['student']['name'] }}</td><td class="n">{{ $row['ctcr'] }}</td><td class="n">{{ $row['ctce'] }}</td><td class="n">{{ $fmt($row['ctwp']) }}</td><td class="n bold">{{ $row['cgpa'] !== null ? number_format($row['cgpa'], 2) : '' }}</td><td>{{ $row['class'] }}</td><td>{{ ucfirst($row['status']) }}</td><td>{{ implode(', ', $row['outstanding']) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <p><b>Graduated:</b> {{ $d['graduated'] }} &nbsp; <b>Spillover:</b> {{ $d['spillover'] }} &nbsp; @foreach ($d['by_class'] as $cls => $n)<b>{{ $cls }}:</b> {{ $n }} &nbsp; @endforeach</p>
    @break

@case('course')
    <p class="bold" style="font-size:10px">{{ $d['course']['code'] }} — {{ $d['course']['title'] }} ({{ $d['course']['credit_units'] }} credit units)</p>
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Matric No.</th><th>Name</th>@if ($mode === 'split')<th class="n">CA</th><th class="n">Exam</th>@endif<th class="n">Total</th><th class="n">Grade</th></tr></thead>
        <tbody>
        @foreach ($d['rows'] as $i => $row)
            <tr><td class="n">{{ $i + 1 }}</td><td>{{ $row['reg_no'] }}</td><td>{{ $row['name'] }}{{ $row['carry'] ? ' *' : '' }}</td>@if ($mode === 'split')<td class="n">{{ $fmt($row['ca']) }}</td><td class="n">{{ $fmt($row['exam']) }}</td>@endif<td class="n">{{ $fmt($row['total']) }}</td><td class="n bold">{{ $row['grade'] }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <p><b>Grade distribution:</b> @foreach (collect($d['distribution'])->sortKeys() as $g => $n){{ $g }}: {{ $n }} &nbsp; @endforeach &nbsp; <b>Average score:</b> {{ $d['average'] ?? '–' }}</p>
    @break
@endswitch
</main>
</body>
</html>
