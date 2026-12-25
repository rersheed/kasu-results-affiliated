import { Head, router, usePage } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import ScoreTabs from '@/Components/ScoreTabs';
import { Card, ConfirmModal, Empty, FormModal, Notice, PageHeader, StatusBadge, toast } from '@/Components/UI';
import { fmt } from '@/lib/grading';

const val = (v, mode) => !v ? '—' : v.code || (mode === 'split' ? `${fmt(v.ca)} + ${fmt(v.exam)} = ${fmt(v.total)}` : fmt(v.total));

export default function DoubleEntry(props) {
    const { scope, filterOptions, courses = [], course, rows = [], mode, codes, caMax, examMax, blockReason, batch } = props;
    const { auth } = usePage().props;
    const [tab, setTab] = useState('enter');
    const [round, setRound] = useState(1);
    const [form, setForm] = useState({});
    const [busy, setBusy] = useState(false);
    const [resolve, setResolve] = useState(null);
    const [custom, setCustom] = useState({});
    const [accept, setAccept] = useState(false);

    useEffect(() => {
        const f = {};
        rows.forEach((r) => {
            const mine = r[`round${round}`];
            f[r.registration_id] = mine && mine.by_id === auth.user.id ? { ca: mine.ca ?? '', exam: mine.exam ?? '', total: mine.total ?? '', code: mine.code || '' } : { ca: '', exam: '', total: '', code: '' };
        });
        setForm(f);
    }, [rows, round]);

    const otherRound = round === 1 ? 2 : 1;
    const both = rows.filter((r) => r.round1 && r.round2);
    const diffs = both.filter((r) => !r.match);
    const matches = both.filter((r) => r.match);

    async function saveRound() {
        setBusy(true);
        try {
            const entries = Object.entries(form).map(([id, v]) => ({ registration_id: Number(id), ...v }));
            const { data } = await axios.post(route('scores.double.save'), { round, entries });
            toast(`Round ${round}: ${data.saved} entries saved.`);
            if (Object.keys(data.errors).length) toast(Object.values(data.errors)[0], 'error');
            router.reload({ only: ['rows'] });
        } catch (e) { toast(e.response?.data?.message || 'Save failed.', 'error'); }
        setBusy(false);
    }

    const set = (id, k, v) => setForm((f) => ({ ...f, [id]: { ...f[id], [k]: v, ...(k === 'code' && v ? { ca: '', exam: '', total: '' } : {}) } }));

    return (
        <AppLayout title="Score entry · Double entry">
            <Head title="Double entry" />
            <PageHeader title="Double entry" subtitle="Two officers enter the same course separately. The system shows only where they differ, and a third person settles each difference." />
            <ScoreTabs scope={scope} />
            <FilterBar options={filterOptions} value={scope} routeName="scores.double" keep={['course_id']}>
                {scope && (
                    <div className="min-w-[240px] flex-1">
                        <label className="label">Course</label>
                        <select className="input" value={course?.id || ''} onChange={(e) => router.get(route('scores.double'), { ...scope, course_id: e.target.value })}>
                            <option value="">Choose course…</option>
                            {courses.map((c) => <option key={c.id} value={c.id}>{c.code} — {c.title}</option>)}
                        </select>
                    </div>
                )}
            </FilterBar>
            {blockReason && <div className="mb-4"><Notice tone="info">{blockReason}</Notice></div>}
            {!scope || !course ? <Card><Empty title="Choose a course">Double entry is mainly for the Diploma 2, Second Semester scores that KASU enters.</Empty></Card> : (
                <>
                    <div className="mb-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
                        {[['Students', rows.length], ['Round 1 entered', rows.filter((r) => r.round1).length], ['Round 2 entered', rows.filter((r) => r.round2).length], ['Differences', diffs.length]].map(([l, n]) => (
                            <div key={l} className="card p-3 text-center"><div className="text-2xl font-bold text-gray-900">{n}</div><div className="text-xs uppercase text-gray-500">{l}</div></div>
                        ))}
                    </div>
                    <div className="mb-3 flex gap-1">
                        {[['enter', 'Enter my round'], ['compare', `Compare (${diffs.length} differences)`]].map(([k, l]) => (
                            <button key={k} onClick={() => setTab(k)} className={`rounded-lg px-4 py-2 text-sm font-semibold ${tab === k ? 'bg-brand-600 text-white' : 'bg-white text-gray-600 ring-1 ring-gray-200'}`}>{l}</button>
                        ))}
                    </div>
                    {tab === 'enter' ? (
                        <Card title={`${course.code} — round ${round}`} actions={<>
                            <select className="rounded-lg border-gray-300 py-1.5 text-sm" value={round} onChange={(e) => setRound(Number(e.target.value))}><option value={1}>Round 1</option><option value={2}>Round 2</option></select>
                            <button className="btn-primary btn-sm" disabled={busy || !!blockReason} onClick={saveRound}>Save round {round}</button>
                        </>}>
                            <p className="mb-3 text-xs text-gray-500">You cannot see the other officer's values while entering. Rows the other officer entered are marked, so you know their round is done.</p>
                            <div className="overflow-x-auto rounded border">
                                <table className="table-std">
                                    <thead><tr><th>Matric no</th><th>Name</th>{mode === 'split' ? <><th className="text-center">CA /{caMax}</th><th className="text-center">Exam /{examMax}</th></> : <th className="text-center">Total</th>}<th className="text-center">Code</th><th>Round {otherRound}</th></tr></thead>
                                    <tbody className="divide-y">
                                        {rows.map((r) => {
                                            const f = form[r.registration_id] || {};
                                            const theirs = r[`round${otherRound}`];
                                            const lockedOut = theirs && theirs.by_id === auth.user.id;
                                            return (
                                                <tr key={r.registration_id}>
                                                    <td className="font-mono text-xs">{r.reg_no}</td><td>{r.name}</td>
                                                    {(mode === 'split' ? ['ca', 'exam'] : ['total']).map((k) => (
                                                        <td key={k} className="text-center"><input className="grid-input" disabled={!!f.code || lockedOut || !!blockReason} value={f[k] ?? ''} onChange={(e) => set(r.registration_id, k, e.target.value)} /></td>
                                                    ))}
                                                    <td className="text-center"><select className="rounded border-gray-300 py-1 text-xs" disabled={lockedOut || !!blockReason} value={f.code || ''} onChange={(e) => set(r.registration_id, 'code', e.target.value)}><option value="">—</option>{codes.map((c) => <option key={c.code}>{c.code}</option>)}</select></td>
                                                    <td className="text-xs text-gray-500">{lockedOut ? <span className="text-red-600">You entered round {otherRound}</span> : theirs ? `Entered by ${theirs.by}` : 'Not yet'}</td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>
                        </Card>
                    ) : (
                        <Card title="Comparison" actions={<button className="btn-primary btn-sm" disabled={!matches.length || !!blockReason} onClick={() => setAccept(true)}>Accept {matches.length} matching scores</button>}>
                            {!both.length ? <Empty title="Nothing to compare yet">Both rounds must be entered first.</Empty> : (
                                <div className="overflow-x-auto rounded border">
                                    <table className="table-std">
                                        <thead><tr><th>Matric no</th><th>Name</th><th className="text-center">Round 1</th><th className="text-center">Round 2</th><th className="text-center">Final score</th><th></th></tr></thead>
                                        <tbody className="divide-y">
                                            {both.map((r) => (
                                                <tr key={r.registration_id} className={r.match ? '' : 'bg-amber-50'}>
                                                    <td className="font-mono text-xs">{r.reg_no}</td><td>{r.name}</td>
                                                    <td className="text-center"><div className="font-semibold">{val(r.round1, mode)}</div><div className="text-[11px] text-gray-500">{r.round1.by}</div></td>
                                                    <td className="text-center"><div className="font-semibold">{val(r.round2, mode)}</div><div className="text-[11px] text-gray-500">{r.round2.by}</div></td>
                                                    <td className="text-center font-semibold">{val(r.final, mode)}</td>
                                                    <td className="text-right">{r.match ? <span className="rounded-full bg-green-100 px-2.5 py-0.5 text-xs font-semibold text-green-700">Match</span> : <button className="btn-gold btn-sm" disabled={!!blockReason} onClick={() => { setResolve(r); setCustom({}); }}>Settle</button>}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </Card>
                    )}
                </>
            )}
            <ConfirmModal show={accept} onClose={() => setAccept(false)} title="Accept matching scores?" confirmLabel="Accept"
                onConfirm={() => router.post(route('scores.double.accept'), { ...scope, course_id: course.id }, { onFinish: () => setAccept(false) })}>
                {matches.length} rows where both officers entered the same value will become the final scores.
            </ConfirmModal>
            <FormModal show={!!resolve} onClose={() => setResolve(null)} title={`Settle difference — ${resolve?.reg_no}`} maxWidth="lg"
                footer={<button className="btn-secondary" onClick={() => setResolve(null)}>Close</button>}>
                {resolve && (
                    <div className="space-y-3 text-sm">
                        <p className="text-gray-600">You must not be one of the two officers who entered this score.</p>
                        {[1, 2].map((n) => (
                            <button key={n} className="btn-secondary w-full justify-between" onClick={() => router.post(route('scores.double.resolve'), { registration_id: resolve.registration_id, choice: String(n) }, { onSuccess: () => setResolve(null) })}>
                                <span>Use round {n} ({resolve[`round${n}`].by})</span><b>{val(resolve[`round${n}`], mode)}</b>
                            </button>
                        ))}
                        <div className="rounded-lg border p-3">
                            <div className="mb-2 font-semibold">Or type the correct value</div>
                            <div className="flex flex-wrap items-end gap-2">
                                {(mode === 'split' ? ['ca', 'exam'] : ['total']).map((k) => <input key={k} placeholder={k.toUpperCase()} className="grid-input w-20" value={custom[k] || ''} onChange={(e) => setCustom({ ...custom, [k]: e.target.value })} />)}
                                <input placeholder="Reason" className="input flex-1" value={custom.reason || ''} onChange={(e) => setCustom({ ...custom, reason: e.target.value })} />
                                <button className="btn-primary" onClick={() => router.post(route('scores.double.resolve'), { registration_id: resolve.registration_id, choice: 'custom', ...custom }, { onSuccess: () => setResolve(null) })}>Save</button>
                            </div>
                        </div>
                    </div>
                )}
            </FormModal>
        </AppLayout>
    );
}
