<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 150px 56px 110px 56px; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #111; line-height: 1.55; }
    header { position: fixed; top: -136px; left: 0; right: 0; height: 130px; text-align: center; }
    header img.logo { height: 62px; }
    header .uni { font-size: 16px; font-weight: bold; letter-spacing: 0.5px; margin-top: 3px; }
    header .inst { font-size: 12px; font-weight: bold; color: #14532d; }
    header .rule { border-bottom: 2px solid #14532d; margin-top: 6px; }
    footer { position: fixed; bottom: -96px; left: 0; right: 0; height: 80px; font-size: 7.5px; color: #555; text-align: center; border-top: 0.6px solid #999; padding-top: 4px; }
    .wm-logo { position: fixed; top: 24%; left: 0; right: 0; text-align: center; }
    .wm-logo img { width: 360px; }
    .page { page-break-after: always; }
    .page:last-child { page-break-after: auto; }
    .meta { width: 100%; font-size: 10px; }
    .meta td { vertical-align: top; }
    .subject { text-align: center; font-weight: bold; font-size: 12px; text-decoration: underline; margin: 18px 0 12px; }
    .facts td { padding: 1px 10px 1px 0; font-size: 10px; }
    .facts td.k { color: #444; width: 120px; }
    p { margin: 0 0 10px; text-align: justify; }
    .sign { margin-top: 26px; }
    .sign img { height: 42px; }
    .sign .name { font-weight: bold; border-top: 1px solid #333; display: inline-block; padding-top: 2px; min-width: 180px; }
    .qr { text-align: center; font-size: 7px; color: #444; }
    .qr img { width: 78px; height: 78px; }
    .stamp { color: #b91c1c; font-weight: bold; font-size: 10px; letter-spacing: 1px; }
</style>
</head>
<body>
<header>
    @if (is_file($h['logo_path']))<img class="logo" src="{{ $h['logo_path'] }}">@endif
    <div class="uni">{{ strtoupper($h['university']) }}</div>
    <div class="inst">{{ $h['institute'] }}</div>
    <div class="rule"></div>
</header>
<footer>{{ $footer }}</footer>
@if (is_file($h['watermark_path']))<div class="wm-logo"><img src="{{ $h['watermark_path'] }}" style="{{ $h['watermark_faded'] ? '' : 'opacity: 0.08;' }}"></div>@endif

@foreach ($pages as $pg)
    @php($f = $pg['facts'])
    <div class="page">
        <table class="meta"><tr>
            <td>
                <div><b>Ref:</b> {{ $pg['letter']->reference }}</div>
                <div><b>Date:</b> {{ $f['date'] ?? '' }}</div>
                @if (! empty($f['reissued']))<div class="stamp">RE-ISSUED</div>@endif
            </td>
            <td class="qr" width="110"><img src="{{ $pg['qr'] }}"><br>Scan to verify</td>
        </tr></table>

        @if ($pg['letter']->type === 'admission')
            <div style="margin-top:8px">{{ $f['name'] }}<br>{{ $f['college'] }}</div>
        @endif

        <div class="subject">{{ $pg['subject'] }}</div>

        <table class="facts">
            <tr><td class="k">Name</td><td><b>{{ $f['name'] }}</b></td></tr>
            <tr><td class="k">Matric number</td><td>{{ $f['matric'] }}</td></tr>
            <tr><td class="k">College</td><td>{{ $f['college'] }}</td></tr>
            <tr><td class="k">Programme</td><td>{{ $f['programme'] }}</td></tr>
            @if ($pg['letter']->type === 'admission')
                <tr><td class="k">Entry session</td><td>{{ $f['entry_session'] }}</td></tr>
            @else
                <tr><td class="k">Sessions</td><td>{{ $f['entry_session'] }} to {{ $f['final_session'] }}</td></tr>
                <tr><td class="k">CGPA</td><td>{{ $f['cgpa'] }}</td></tr>
                <tr><td class="k">Class of diploma</td><td>{{ $f['class'] }}</td></tr>
            @endif
        </table>
        <div style="height:12px"></div>

        @foreach ($pg['paragraphs'] as $para)
            <p>{{ $para }}</p>
        @endforeach

        <div class="sign">
            @if ($director['signature_path'] && is_file($director['signature_path']))<img src="{{ $director['signature_path'] }}"><br>@else<br><br><br>@endif
            <span class="name">{{ $director['name'] }}</span><br>
            {{ $director['title'] }}
        </div>
    </div>
@endforeach
</body>
</html>
