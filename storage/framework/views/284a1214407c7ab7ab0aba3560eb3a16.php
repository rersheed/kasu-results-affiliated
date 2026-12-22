<?php
    $fmt = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
    $byPos = collect($signatories)->groupBy('position');
    $landscape = $r['paper'][1] === 'landscape';
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title><?php echo e($r['filename']); ?></title>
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
    .wm-logo img { width: <?php echo e($landscape ? '300px' : '340px'); ?>; }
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
    <?php if(is_file($h['logo_path'])): ?><img class="logo" src="<?php echo e($h['logo_path']); ?>"><?php endif; ?>
    <div class="uni"><?php echo e(strtoupper($h['university'])); ?></div>
    <div class="college"><?php echo e($h['college']); ?></div>
    <div class="inst"><?php echo e($h['institute']); ?></div>
    <div class="school"><?php echo e($h['school']); ?></div>
    <div class="prog"><?php echo e($h['programme']); ?></div>
    <div class="title"><?php echo e($h['title']); ?><?php echo e($r['view'] !== 'broadsheet' ? ' — '.\App\Http\Controllers\ResultController::VIEWS[$r['view']] : ''); ?></div>
</header>

<footer>
    <table width="100%"><tr>
        <td width="82%">
            <table class="sigs" width="100%"><tr>
                <?php $__currentLoopData = ['left', 'center', 'right']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $pos): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <td width="33%">
                        <?php $__currentLoopData = $byPos[$pos] ?? []; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $s): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                            <?php if($s['signature_path'] && is_file($s['signature_path'])): ?><img src="<?php echo e($s['signature_path']); ?>"><br><?php else: ?><br><br><br><?php endif; ?>
                            <div class="line"><?php echo e($s['name']); ?></div>
                            <div><?php echo e($s['title']); ?></div>
                            <div class="muted">Date: ____________</div>
                        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                    </td>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
            </tr></table>
            <div class="note"><?php echo e($footer); ?></div>
        </td>
        <td width="18%" class="qr">
            <img src="<?php echo e($qr); ?>"><br>
            Scan to verify<br><?php echo e($reference); ?><br>Printed <?php echo e($printedAt); ?>

        </td>
    </tr></table>
</footer>

<?php if(is_file($h['watermark_path'])): ?><div class="wm-logo"><img src="<?php echo e($h['watermark_path']); ?>" style="<?php echo e($h['watermark_faded'] ? '' : 'opacity: 0.08;'); ?>"></div><?php endif; ?>
<?php if($r['isDraft']): ?><div class="wm">DRAFT</div><?php endif; ?>

<main>
<?php switch($r['view']):
case ('broadsheet'): ?>
    <table class="grid">
        <thead>
            <tr>
                <th class="n" rowspan="2">S/N</th><th rowspan="2">Reg. No.</th><th rowspan="2">Name</th>
                <?php $__currentLoopData = $d['courses']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><th class="n"><?php echo e($c['code']); ?></th><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                <th class="n" colspan="4">Current semester</th><th class="n" colspan="4">Cumulative</th><th rowspan="2">Remark</th>
            </tr>
            <tr>
                <?php $__currentLoopData = $d['courses']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><th class="n"><?php echo e($c['credit_units']); ?> CU<?php echo e($c['type'] === 'elective' ? ' (E)' : ''); ?></th><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                <th class="n">TCR</th><th class="n">TCE</th><th class="n">TWP</th><th class="n">GPA</th>
                <th class="n">CTCR</th><th class="n">CTCE</th><th class="n">CTWP</th><th class="n">CGPA</th>
            </tr>
        </thead>
        <tbody>
        <?php $__currentLoopData = $d['rows']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $i => $row): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <?php $res = $row['result'] ?? []; ?>
            <tr>
                <td class="n"><?php echo e($i + 1); ?></td>
                <td style="white-space:nowrap"><?php echo e($row['student']['reg_no']); ?></td>
                <td style="white-space:nowrap"><?php echo e($row['student']['name']); ?></td>
                <?php $__currentLoopData = $d['courses']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
                    <?php $cell = $row['cells'][$c['id']] ?? null; ?>
                    <td class="n" style="white-space:nowrap"><?php if(! $cell): ?><span class="muted">–</span><?php elseif($cell['code']): ?><?php echo e($cell['code']); ?><?php elseif($cell['total'] !== null): ?><?php echo e($fmt($cell['total'])); ?> <b><?php echo e($cell['grade']); ?></b><?php endif; ?><?php echo e($cell && $cell['carry'] ? '*' : ''); ?></td>
                <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
                <td class="n"><?php echo e($res['tcr'] ?? ''); ?></td><td class="n"><?php echo e($res['tce'] ?? ''); ?></td><td class="n"><?php echo e(isset($res['twp']) ? $fmt($res['twp']) : ''); ?></td><td class="n bold"><?php echo e(isset($res['gpa']) ? number_format($res['gpa'], 2) : ''); ?></td>
                <td class="n"><?php echo e($res['ctcr'] ?? ''); ?></td><td class="n"><?php echo e($res['ctce'] ?? ''); ?></td><td class="n"><?php echo e(isset($res['ctwp']) ? $fmt($res['ctwp']) : ''); ?></td><td class="n bold"><?php echo e(isset($res['cgpa']) ? number_format($res['cgpa'], 2) : ''); ?></td>
                <td><?php echo e($res['remark'] ?? ''); ?></td>
            </tr>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table>
    <div class="key">Key: score and grade per course; * carry-over course; (E) elective; – not registered. TCR total credits registered, TCE total credits earned, TWP total weighted points; C = cumulative. Remark: Pass, or the courses to carry over.</div>
    <?php break; ?>

<?php case ('summary'): ?>
    <table class="cards" width="100%"><tr>
        <td><div class="big"><?php echo e($d['students']); ?></div>Students</td>
        <td><div class="big"><?php echo e($d['passed_all']); ?></div>Passed all courses</td>
        <td><div class="big"><?php echo e($d['with_carry_overs']); ?></div>With carry-overs</td>
        <td><div class="big"><?php echo e($d['highest_gpa'] !== null ? number_format($d['highest_gpa'], 2) : '–'); ?></div>Highest GPA</td>
        <td><div class="big"><?php echo e($d['lowest_gpa'] !== null ? number_format($d['lowest_gpa'], 2) : '–'); ?></div>Lowest GPA</td>
        <td><div class="big"><?php echo e($d['average_gpa'] ?? '–'); ?></div>Average GPA</td>
    </tr></table>
    <br>
    <table class="grid">
        <thead><tr><th>Course</th><th>Title</th><th class="n">CU</th><th class="n">Registered</th><th class="n">Scored</th><th class="n">Passed</th><th class="n">Pass rate</th><th>Grade distribution</th></tr></thead>
        <tbody>
        <?php $__currentLoopData = $d['courses']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <tr><td><?php echo e($c['code']); ?></td><td><?php echo e($c['title']); ?></td><td class="n"><?php echo e($c['credit_units']); ?></td><td class="n"><?php echo e($c['registered']); ?></td><td class="n"><?php echo e($c['scored']); ?></td><td class="n"><?php echo e($c['passed']); ?></td><td class="n"><?php echo e($c['pass_rate'] !== null ? $c['pass_rate'].'%' : '–'); ?></td>
                <td><?php echo e(collect($c['distribution'])->sortKeys()->map(fn ($n, $g) => "$g: $n")->implode('   ')); ?></td></tr>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table>
    <?php break; ?>

<?php case ('statement'): ?>
    <table class="meta">
        <tr><td class="bold">Name:</td><td><?php echo e($d['student']['full_name']); ?></td><td class="bold">Reg. No.:</td><td><?php echo e($d['student']['reg_no']); ?></td></tr>
        <tr><td class="bold">Level:</td><td>Diploma <?php echo e($d['level']); ?></td><td class="bold">Sex:</td><td><?php echo e($d['student']['sex']); ?></td></tr>
    </table><br>
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Course</th><th>Title</th><th class="n">CU</th><?php if($mode === 'split'): ?><th class="n">CA</th><th class="n">Exam</th><?php endif; ?><th class="n">Total</th><th class="n">Grade</th><th class="n">GP</th><th class="n">Weighted</th></tr></thead>
        <tbody>
        <?php $__currentLoopData = $d['courses']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $i => $c): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <tr><td class="n"><?php echo e($i + 1); ?></td><td><?php echo e($c['code']); ?><?php echo e($c['carry'] ? ' *' : ''); ?></td><td><?php echo e($c['title']); ?></td><td class="n"><?php echo e($c['credit_units']); ?></td>
                <?php if($mode === 'split'): ?><td class="n"><?php echo e($fmt($c['ca'])); ?></td><td class="n"><?php echo e($fmt($c['exam'])); ?></td><?php endif; ?>
                <td class="n"><?php echo e($fmt($c['total'])); ?></td><td class="n bold"><?php echo e($c['code_special'] ?: $c['grade']); ?></td><td class="n"><?php echo e($fmt($c['grade_point'])); ?></td><td class="n"><?php echo e($fmt($c['weighted'])); ?></td></tr>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table><br>
    <?php if($res = $d['result']): ?>
    <table class="grid" style="width:70%">
        <tr><th>TCR</th><th>TCE</th><th>TWP</th><th>GPA</th><th>CTCR</th><th>CTCE</th><th>CTWP</th><th>CGPA</th></tr>
        <tr><td class="n"><?php echo e($res['tcr']); ?></td><td class="n"><?php echo e($res['tce']); ?></td><td class="n"><?php echo e($fmt($res['twp'])); ?></td><td class="n bold"><?php echo e(number_format($res['gpa'], 2)); ?></td><td class="n"><?php echo e($res['ctcr']); ?></td><td class="n"><?php echo e($res['ctce']); ?></td><td class="n"><?php echo e($fmt($res['ctwp'])); ?></td><td class="n bold"><?php echo e(number_format($res['cgpa'], 2)); ?></td></tr>
    </table>
    <p class="bold">Remark: <?php echo e($res['remark']); ?></p>
    <?php endif; ?>
    <div class="key">* carry-over course.</div>
    <?php break; ?>

<?php case ('final'): ?>
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Reg. No.</th><th>Name</th><th class="n">Total units</th><th class="n">Units passed</th><th class="n">Weighted points</th><th class="n">Final CGPA</th><th>Class of diploma</th><th>Status</th><th>Outstanding</th></tr></thead>
        <tbody>
        <?php $__currentLoopData = $d['rows']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $i => $row): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <tr><td class="n"><?php echo e($i + 1); ?></td><td><?php echo e($row['student']['reg_no']); ?></td><td><?php echo e($row['student']['name']); ?></td><td class="n"><?php echo e($row['ctcr']); ?></td><td class="n"><?php echo e($row['ctce']); ?></td><td class="n"><?php echo e($fmt($row['ctwp'])); ?></td><td class="n bold"><?php echo e($row['cgpa'] !== null ? number_format($row['cgpa'], 2) : ''); ?></td><td><?php echo e($row['class']); ?></td><td><?php echo e(ucfirst($row['status'])); ?></td><td><?php echo e(implode(', ', $row['outstanding'])); ?></td></tr>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table>
    <p><b>Graduated:</b> <?php echo e($d['graduated']); ?> &nbsp; <b>Spillover:</b> <?php echo e($d['spillover']); ?> &nbsp; <?php $__currentLoopData = $d['by_class']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $cls => $n): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><b><?php echo e($cls); ?>:</b> <?php echo e($n); ?> &nbsp; <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?></p>
    <?php break; ?>

<?php case ('course'): ?>
    <p class="bold" style="font-size:10px"><?php echo e($d['course']['code']); ?> — <?php echo e($d['course']['title']); ?> (<?php echo e($d['course']['credit_units']); ?> credit units)</p>
    <table class="grid">
        <thead><tr><th class="n">S/N</th><th>Reg. No.</th><th>Name</th><?php if($mode === 'split'): ?><th class="n">CA</th><th class="n">Exam</th><?php endif; ?><th class="n">Total</th><th class="n">Grade</th></tr></thead>
        <tbody>
        <?php $__currentLoopData = $d['rows']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $i => $row): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?>
            <tr><td class="n"><?php echo e($i + 1); ?></td><td><?php echo e($row['reg_no']); ?></td><td><?php echo e($row['name']); ?><?php echo e($row['carry'] ? ' *' : ''); ?></td><?php if($mode === 'split'): ?><td class="n"><?php echo e($fmt($row['ca'])); ?></td><td class="n"><?php echo e($fmt($row['exam'])); ?></td><?php endif; ?><td class="n"><?php echo e($fmt($row['total'])); ?></td><td class="n bold"><?php echo e($row['grade']); ?></td></tr>
        <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?>
        </tbody>
    </table>
    <p><b>Grade distribution:</b> <?php $__currentLoopData = collect($d['distribution'])->sortKeys(); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $g => $n): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php echo e($g); ?>: <?php echo e($n); ?> &nbsp; <?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?> &nbsp; <b>Average score:</b> <?php echo e($d['average'] ?? '–'); ?></p>
    <?php break; ?>
<?php endswitch; ?>
</main>
</body>
</html>
<?php /**PATH C:\Users\KASU-PC\projects\kasu-results-affiliated\resources\views/pdf/result.blade.php ENDPATH**/ ?>