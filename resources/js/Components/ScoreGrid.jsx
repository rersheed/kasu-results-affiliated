import axios from 'axios';
import { useCallback, useEffect, useRef, useState } from 'react';
import { CheckCircleIcon, ArrowPathIcon, ExclamationCircleIcon } from '@heroicons/react/24/outline';
import { computeTotal, fmt, gradeFor } from '@/lib/grading';
import { toast } from '@/Components/UI';

const blank = (v) => v === null || v === undefined || v === '';

/** Hook that collects edited rows and saves them a moment after typing stops. */
export function useAutosave(onResults) {
    const [dirty, setDirty] = useState({});
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});
    const [savedAt, setSavedAt] = useState(null);
    const timer = useRef(null);
    const pending = useRef({});

    const save = useCallback(async () => {
        const entries = Object.values(pending.current);
        if (!entries.length) return;
        pending.current = {};
        setSaving(true);
        try {
            const { data } = await axios.post(route('scores.save'), { entries });
            setErrors((e) => {
                const next = { ...e };
                entries.forEach((en) => delete next[en.registration_id]);
                return { ...next, ...data.errors };
            });
            setDirty((d) => {
                const next = { ...d };
                entries.forEach((en) => { if (!data.errors[en.registration_id]) delete next[en.registration_id]; });
                return next;
            });
            if (Object.keys(data.errors).length) toast(`${Object.keys(data.errors).length} scores could not be saved. Check the red cells.`, 'error');
            setSavedAt(new Date());
            onResults && onResults(data);
        } catch (e) {
            entries.forEach((en) => (pending.current[en.registration_id] = en));
            toast(e.response?.data?.message || 'Could not save. Check your connection and try again.', 'error');
        } finally {
            setSaving(false);
        }
    }, [onResults]);

    const queue = useCallback((entry) => {
        pending.current[entry.registration_id] = entry;
        setDirty((d) => ({ ...d, [entry.registration_id]: true }));
        clearTimeout(timer.current);
        timer.current = setTimeout(save, 1200);
    }, [save]);

    useEffect(() => () => clearTimeout(timer.current), []);
    useEffect(() => {
        const warn = (e) => { if (Object.keys(pending.current).length) { e.preventDefault(); e.returnValue = ''; } };
        window.addEventListener('beforeunload', warn);
        return () => window.removeEventListener('beforeunload', warn);
    }, []);

    return { dirty, saving, errors, savedAt, queue, save };
}

export function SaveIndicator({ saving, savedAt, dirtyCount }) {
    if (saving) return <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><ArrowPathIcon className="h-4 w-4 animate-spin" /> Saving…</span>;
    if (dirtyCount) return <span className="inline-flex items-center gap-1 text-xs font-medium text-amber-700"><ExclamationCircleIcon className="h-4 w-4" /> {dirtyCount} unsaved</span>;
    if (savedAt) return <span className="inline-flex items-center gap-1 text-xs font-medium text-green-700"><CheckCircleIcon className="h-4 w-4" /> All changes saved {savedAt.toLocaleTimeString()}</span>;
    return <span className="text-xs text-gray-400">Changes save automatically</span>;
}

/**
 * Score entry table. One row per registration. Enter / arrow keys move between rows,
 * pasting a block copied from Excel fills down from the focused cell.
 */
export default function ScoreGrid({ rows: initialRows, mode, scale, codes, caMax, examMax, readOnly, lead, onResults, results = {} }) {
    const [rows, setRows] = useState(initialRows);
    useEffect(() => setRows(initialRows), [initialRows]);
    const handleResults = useCallback((data) => {
        setRows((rs) => rs.map((r) => (data.scores[r.registration_id] ? { ...r, ...data.scores[r.registration_id] } : r)));
        onResults && onResults(data);
    }, [onResults]);
    const { dirty, saving, errors, savedAt, queue, save } = useAutosave(handleResults);
    const cols = mode === 'split' ? ['ca', 'exam'] : ['total'];
    const refs = useRef({});

    function update(i, patch) {
        // Courses not assigned to a school result officer are read-only (the server refuses them too).
        if (readOnly || rows[i]?.locked) return;
        setRows((rs) => {
            const next = [...rs];
            const r = { ...next[i], ...patch };
            if (patch.code) { r.ca = null; r.exam = null; r.total = null; }
            next[i] = r;
            queue({ registration_id: r.registration_id, ca: r.ca, exam: r.exam, total: r.total, code: r.code || '' });
            return next;
        });
    }

    function focus(i, c) {
        const el = refs.current[`${i}-${c}`];
        if (el) { el.focus(); el.select && el.select(); }
    }

    function onKey(e, i, c) {
        if (e.key === 'Enter' || e.key === 'ArrowDown') { e.preventDefault(); focus(i + 1, c); }
        if (e.key === 'ArrowUp') { e.preventDefault(); focus(i - 1, c); }
        if (e.key === 'ArrowRight' && e.target.selectionStart === e.target.value.length) { const ci = cols.indexOf(c); if (ci < cols.length - 1) { e.preventDefault(); focus(i, cols[ci + 1]); } }
        if (e.key === 'ArrowLeft' && e.target.selectionStart === 0) { const ci = cols.indexOf(c); if (ci > 0) { e.preventDefault(); focus(i, cols[ci - 1]); } }
    }

    function onPaste(e, i, c) {
        const text = e.clipboardData.getData('text');
        if (!/[\t\n]/.test(text.trim())) return;
        e.preventDefault();
        const lines = text.replace(/\r/g, '').split('\n').filter((l, idx, arr) => !(idx === arr.length - 1 && l === ''));
        const startCol = cols.indexOf(c);
        lines.forEach((line, k) => {
            const ri = i + k;
            if (ri >= rows.length) return;
            const vals = line.split('\t');
            const patch = {};
            vals.forEach((v, j) => {
                const col = cols[startCol + j];
                if (!col) return;
                const t = v.trim();
                if (/^[A-Za-z]+$/.test(t)) patch.code = t.toUpperCase();
                else patch[col] = t === '' ? null : t;
            });
            if (!patch.code) patch.code = '';
            update(ri, patch);
        });
        toast(`Pasted ${Math.min(lines.length, rows.length - i)} rows.`);
    }

    const dirtyCount = Object.keys(dirty).length;

    return (
        <div>
            <div className="mb-2 flex items-center justify-between gap-2">
                <SaveIndicator saving={saving} savedAt={savedAt} dirtyCount={dirtyCount} />
                {!readOnly && <button className="btn-secondary btn-sm" onClick={save} disabled={!dirtyCount || saving}>Save now</button>}
            </div>
            <div className="overflow-x-auto rounded-lg border border-gray-200">
                <table className="table-std">
                    <thead className="sticky top-0 z-10">
                        <tr>
                            <th className="w-10">#</th>
                            {lead.map((l) => <th key={l.key}>{l.label}</th>)}
                            {mode === 'split' ? (<><th className="text-center">CA /{caMax}</th><th className="text-center">Exam /{examMax}</th></>) : null}
                            <th className="text-center">Total</th>
                            <th className="text-center">Grade</th>
                            <th className="text-center">Code</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100 bg-white">
                        {rows.map((r, i) => {
                            const total = computeTotal(r, mode);
                            const g = r.code ? null : gradeFor(total, scale);
                            const err = errors[r.registration_id];
                            return (
                                <tr key={r.registration_id} className={err ? 'bg-red-50' : ''}>
                                    <td className="text-xs text-gray-400">{i + 1}</td>
                                    {lead.map((l) => <td key={l.key} className={l.className}>{l.render ? l.render(r) : r[l.key]}</td>)}
                                    {cols.map((c) => (
                                        mode === 'split' || c === 'total' ? (
                                            c === 'total' ? (
                                                <td key={c} className="text-center">
                                                    <input ref={(el) => (refs.current[`${i}-${c}`] = el)} className={`grid-input ${err ? 'err' : ''} ${dirty[r.registration_id] ? 'dirty' : ''}`} inputMode="decimal"
                                                        value={blank(r.total) ? '' : r.total} disabled={readOnly || r.locked || !!r.code}
                                                        onChange={(e) => update(i, { total: e.target.value, code: '' })} onKeyDown={(e) => onKey(e, i, c)} onPaste={(e) => onPaste(e, i, c)} />
                                                </td>
                                            ) : (
                                                <td key={c} className="text-center">
                                                    <input ref={(el) => (refs.current[`${i}-${c}`] = el)} className={`grid-input ${err ? 'err' : ''} ${dirty[r.registration_id] ? 'dirty' : ''}`} inputMode="decimal"
                                                        value={blank(r[c]) ? '' : r[c]} disabled={readOnly || r.locked || !!r.code}
                                                        onChange={(e) => update(i, { [c]: e.target.value, code: '' })} onKeyDown={(e) => onKey(e, i, c)} onPaste={(e) => onPaste(e, i, c)} />
                                                </td>
                                            )
                                        ) : null
                                    ))}
                                    {mode === 'split' && <td className="text-center font-semibold">{total === null ? '' : fmt(total)}</td>}
                                    <td className="text-center">
                                        {r.code ? <span className="rounded bg-gray-100 px-2 py-0.5 text-xs font-bold text-gray-700">{r.code}</span>
                                            : g ? <span className={`rounded px-2 py-0.5 text-xs font-bold ${g.point > 0 ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-700'}`}>{g.grade}</span> : null}
                                        {err && <div className="mt-1 text-xs text-red-600">{err}</div>}
                                    </td>
                                    <td className="text-center">
                                        <select className="rounded border-gray-300 py-1 pl-2 pr-7 text-xs" value={r.code || ''} disabled={readOnly || r.locked} title={r.locked ? 'Not assigned to you' : undefined} onChange={(e) => update(i, { code: e.target.value })}>
                                            <option value="">—</option>
                                            {codes.map((c) => <option key={c.code} value={c.code}>{c.code}</option>)}
                                        </select>
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </div>
    );
}
