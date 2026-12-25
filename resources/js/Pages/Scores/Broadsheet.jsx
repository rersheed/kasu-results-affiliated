import { Head } from '@inertiajs/react';
import { Fragment, useCallback, useEffect, useRef, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import ScoreTabs from '@/Components/ScoreTabs';
import BatchBanner from '@/Components/BatchBanner';
import { SaveIndicator, useAutosave } from '@/Components/ScoreGrid';
import { Card, Empty, PageHeader } from '@/Components/UI';
import { computeTotal, fmt, gradeFor } from '@/lib/grading';

const blank = (v) => v === null || v === undefined || v === '';

export default function Broadsheet(props) {
    const { scope, filterOptions, courses = [], rows: initialRows = [], results: initialResults = {}, mode, scale, batch, blockReason, stageLabel, caMax, examMax } = props;
    const [rows, setRows] = useState(initialRows);
    const [results, setResults] = useState(initialResults);
    useEffect(() => { setRows(initialRows); setResults(initialResults); }, [initialRows, initialResults]);
    const onResults = useCallback((data) => {
        setRows((rs) => rs.map((r) => {
            const cells = { ...r.cells };
            Object.keys(cells).forEach((cid) => { const s = data.scores[cells[cid].registration_id]; if (s) cells[cid] = { ...cells[cid], ...s }; });
            return { ...r, cells };
        }));
        setResults((old) => {
            const next = { ...old };
            data.results.filter((x) => x.academic_session_id === Number(scope.session_id) && x.semester === Number(scope.semester)).forEach((x) => (next[x.student_id] = x));
            return next;
        });
    }, [scope]);
    const { dirty, saving, errors, savedAt, queue } = useAutosave(onResults);
    const readOnly = !!blockReason;
    const refs = useRef({});
    const sub = mode === 'split' ? ['ca', 'exam'] : ['total'];

    function update(ri, cid, field, value) {
        if (readOnly || rows[ri]?.cells[cid]?.locked) return;
        setRows((rs) => {
            const next = [...rs];
            const cell = { ...next[ri].cells[cid] };
            const v = value.trim();
            if (/^[A-Za-z]+$/.test(v)) { cell.code = v.toUpperCase(); cell.ca = null; cell.exam = null; cell.total = null; }
            else { cell.code = ''; cell[field] = value; }
            next[ri] = { ...next[ri], cells: { ...next[ri].cells, [cid]: cell } };
            queue({ registration_id: cell.registration_id, ca: cell.ca, exam: cell.exam, total: cell.total, code: cell.code || '' });
            return next;
        });
    }
    function key(e, ri, ci, si) {
        const move = (r, c, s) => { const el = refs.current[`${r}-${c}-${s}`]; if (el) { e.preventDefault(); el.focus(); el.select(); } };
        if (e.key === 'Enter' || e.key === 'ArrowDown') move(ri + 1, ci, si);
        if (e.key === 'ArrowUp') move(ri - 1, ci, si);
    }

    return (
        <AppLayout title="Score entry · Broadsheet grid">
            <Head title="Broadsheet grid" />
            <PageHeader title="Broadsheet grid" subtitle="Enter a whole semester at once: students down the side, courses across the top, just like the printed broadsheet." />
            <ScoreTabs scope={scope} />
            <FilterBar options={filterOptions} value={scope} routeName="scores.broadsheet" />
            {scope && <BatchBanner batch={batch} blockReason={blockReason} stageLabel={stageLabel} />}
            {!scope ? <Card><Empty title="Choose what to enter">Pick the college, programme, session, level and semester above.</Empty></Card>
                : !rows.length ? <Card><Empty title="No registrations">No students are registered for courses in this semester.</Empty></Card>
                : (
                    <Card title={`${rows.length} students · ${courses.length} courses`} actions={<SaveIndicator saving={saving} savedAt={savedAt} dirtyCount={Object.keys(dirty).length} />} bodyClass="p-0">
                        <div className="max-h-[70vh] overflow-auto">
                            <table className="min-w-full border-separate border-spacing-0 text-sm">
                                <thead className="sticky top-0 z-20 bg-gray-50">
                                    <tr>
                                        <th className="sticky left-0 z-30 border-b border-r bg-gray-50 px-3 py-2 text-left text-xs font-semibold uppercase text-gray-600">Student</th>
                                        {courses.map((c) => (
                                            <th key={c.id} colSpan={sub.length + 1} className="border-b border-r px-2 py-2 text-center text-xs font-semibold text-gray-700">
                                                <div>{c.code}</div><div className="font-normal text-gray-500">{c.credit_units} CU{c.type === 'elective' ? ' · E' : ''}{c.level !== Number(scope.level) ? ' · C/O' : ''}</div>
                                            </th>
                                        ))}
                                        <th className="border-b px-2 py-2 text-center text-xs font-semibold uppercase text-gray-600">GPA</th>
                                        <th className="border-b px-2 py-2 text-center text-xs font-semibold uppercase text-gray-600">CGPA</th>
                                    </tr>
                                    {mode === 'split' && (
                                        <tr>
                                            <th className="sticky left-0 z-30 border-b border-r bg-gray-50" />
                                            {courses.map((c) => (<Fragment key={c.id}><th key={`${c.id}a`} className="border-b px-1 text-[10px] font-medium text-gray-500">CA/{caMax}</th><th key={`${c.id}b`} className="border-b px-1 text-[10px] font-medium text-gray-500">Ex/{examMax}</th><th key={`${c.id}g`} className="border-b border-r px-1 text-[10px] font-medium text-gray-500">Gr</th></Fragment>))}
                                            <th className="border-b" /><th className="border-b" />
                                        </tr>
                                    )}
                                </thead>
                                <tbody>
                                    {rows.map((r, ri) => (
                                        <tr key={r.student_id} className="hover:bg-brand-50/40">
                                            <td className="sticky left-0 z-10 whitespace-nowrap border-b border-r bg-white px-3 py-1.5">
                                                <div className="font-medium text-gray-800">{r.name}</div><div className="font-mono text-[11px] text-gray-500">{r.reg_no}</div>
                                            </td>
                                            {courses.map((c, ci) => {
                                                const cell = r.cells[c.id];
                                                if (!cell) return <td key={c.id} colSpan={sub.length + 1} className="border-b border-r bg-gray-50 text-center text-xs text-gray-300">—</td>;
                                                const err = errors[cell.registration_id];
                                                const g = cell.code ? null : gradeFor(computeTotal(cell, mode), scale);
                                                return (
                                                    <Fragment key={c.id}>
                                                        {sub.map((s, si) => (
                                                            <td key={`${c.id}${s}`} className="border-b px-0.5 py-1 text-center">
                                                                <input ref={(el) => (refs.current[`${ri}-${ci}-${si}`] = el)} disabled={readOnly || cell.locked} title={err || (cell.locked ? 'Not assigned to you' : '')}
                                                                    className={`w-12 rounded border-gray-300 px-1 py-0.5 text-center text-xs focus:border-brand-500 focus:ring-1 focus:ring-brand-500 ${err ? 'border-red-500 bg-red-50' : dirty[cell.registration_id] ? 'bg-amber-50' : ''}`}
                                                                    value={cell.code ? (si === 0 ? cell.code : '') : blank(cell[s]) ? '' : cell[s]}
                                                                    onChange={(e) => update(ri, c.id, s, e.target.value)} onKeyDown={(e) => key(e, ri, ci, si)} />
                                                            </td>
                                                        ))}
                                                        <td key={`${c.id}g`} className={`border-b border-r px-1 text-center text-xs font-bold ${g ? (g.point > 0 ? 'text-green-700' : 'text-red-600') : 'text-gray-500'}`}>
                                                            {cell.code ? cell.code : g ? <>{mode === 'total' ? '' : <span className="mr-0.5 font-normal text-gray-500">{fmt(computeTotal(cell, mode))}</span>}{g.grade}</> : ''}{cell.carry ? '*' : ''}
                                                        </td>
                                                    </Fragment>
                                                );
                                            })}
                                            <td className="border-b px-2 text-center font-semibold">{results[r.student_id] ? Number(results[r.student_id].gpa).toFixed(2) : ''}</td>
                                            <td className="border-b px-2 text-center font-semibold">{results[r.student_id] ? Number(results[r.student_id].cgpa).toFixed(2) : ''}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <p className="border-t px-4 py-2 text-xs text-gray-500">Type ABS or INC in a cell for absent or incomplete. * carry-over · C/O carry-over course · E elective · — not registered.</p>
                    </Card>
                )}
        </AppLayout>
    );
}
