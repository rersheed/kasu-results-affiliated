import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowDownTrayIcon, PrinterIcon, TableCellsIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import { Card, Empty, Field, FormModal, PageHeader } from '@/Components/UI';
import { fmt } from '@/lib/grading';

function Header({ h, isDraft }) {
    return (
        <div className="relative border-b-2 border-brand-700 pb-3 text-center">
            {isDraft && <span className="absolute right-0 top-0 rounded bg-red-100 px-2 py-1 text-xs font-bold tracking-widest text-red-700">DRAFT</span>}
            <img src={h.logo_url} alt="" className="mx-auto h-16 w-16 object-contain" />
            <div className="mt-1 text-lg font-bold tracking-wide text-gray-900">{h.university.toUpperCase()}</div>
            <div className="text-sm text-gray-700">{h.college}</div>
            <div className="text-sm font-semibold text-gray-800">{h.institute}</div>
            <div className="mt-1 text-base font-bold text-brand-800">{h.school}</div>
            <div className="text-sm text-gray-700">{h.programme}</div>
            <div className="mt-2 inline-block border-y border-brand-700 px-3 py-1 text-sm font-bold uppercase tracking-wide">{h.title}</div>
        </div>
    );
}

function Signatories({ list, footer }) {
    return (
        <div className="mt-8">
            <div className="grid grid-cols-3 gap-6">
                {['left', 'center', 'right'].map((pos) => (
                    <div key={pos} className="text-center">
                        {list.filter((s) => s.position === pos).map((s, i) => (
                            <div key={i} className="mb-3">
                                <div className="flex h-12 items-end justify-center">{s.signature_url && <img src={s.signature_url} className="max-h-12" alt="" />}</div>
                                <div className="border-t border-gray-600 pt-1 text-sm font-semibold">{s.name}</div>
                                <div className="text-xs text-gray-600">{s.title}</div>
                            </div>
                        ))}
                    </div>
                ))}
            </div>
            {footer && <p className="mt-2 text-center text-xs text-gray-500">{footer}</p>}
        </div>
    );
}

const Cell = ({ c }) => !c ? <span className="text-gray-300">–</span> : c.code ? <b>{c.code}</b> : c.total === null ? '' : <>{fmt(c.total)} <b className={c.grade === 'F' ? 'text-red-600' : ''}>{c.grade}</b>{c.carry && '*'}</>;

function Broadsheet({ d }) {
    return (
        <div className="overflow-x-auto">
            <table className="min-w-full border-collapse text-xs">
                <thead className="bg-brand-50">
                    <tr>
                        <th rowSpan={2} className="border px-2 py-1">S/N</th><th rowSpan={2} className="border px-2 py-1 text-left">Matric No.</th><th rowSpan={2} className="border px-2 py-1 text-left">Name</th>
                        {d.courses.map((c) => <th key={c.id} className="border px-2 py-1">{c.code}</th>)}
                        <th colSpan={4} className="border px-2 py-1">Current semester</th><th colSpan={4} className="border px-2 py-1">Cumulative</th><th rowSpan={2} className="border px-2 py-1 text-left">Remark</th>
                    </tr>
                    <tr>
                        {d.courses.map((c) => <th key={c.id} className="border px-2 py-1 font-normal">{c.credit_units} CU{c.type === 'elective' ? ' (E)' : ''}</th>)}
                        {['TCR', 'TCE', 'TWP', 'GPA', 'CTCR', 'CTCE', 'CTWP', 'CGPA'].map((h) => <th key={h} className="border px-2 py-1">{h}</th>)}
                    </tr>
                </thead>
                <tbody>
                    {d.rows.map((r, i) => {
                        const x = r.result || {};
                        return (
                            <tr key={r.student.id} className="hover:bg-gray-50">
                                <td className="border px-2 py-1 text-center">{i + 1}</td>
                                <td className="whitespace-nowrap border px-2 py-1 font-mono">{r.student.reg_no}</td>
                                <td className="whitespace-nowrap border px-2 py-1">{r.student.name}</td>
                                {d.courses.map((c) => <td key={c.id} className="whitespace-nowrap border px-2 py-1 text-center"><Cell c={r.cells[c.id]} /></td>)}
                                <td className="border px-2 py-1 text-center">{x.tcr}</td><td className="border px-2 py-1 text-center">{x.tce}</td><td className="border px-2 py-1 text-center">{fmt(x.twp)}</td><td className="border px-2 py-1 text-center font-bold">{x.gpa !== undefined ? Number(x.gpa).toFixed(2) : ''}</td>
                                <td className="border px-2 py-1 text-center">{x.ctcr}</td><td className="border px-2 py-1 text-center">{x.ctce}</td><td className="border px-2 py-1 text-center">{fmt(x.ctwp)}</td><td className="border px-2 py-1 text-center font-bold">{x.cgpa !== undefined ? Number(x.cgpa).toFixed(2) : ''}</td>
                                <td className={`whitespace-nowrap border px-2 py-1 ${x.remark && x.remark !== 'Pass' ? 'text-orange-700' : ''}`}>{x.remark}</td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
            <p className="mt-2 text-xs text-gray-500">Score and grade per course · * carry-over · (E) elective · – not registered · TCR total credits registered · TCE total credits earned · TWP total weighted points · C = cumulative · Remark: Pass, or the courses to carry over.</p>
        </div>
    );
}

function Summary({ d }) {
    return (
        <div>
            <div className="grid grid-cols-2 gap-3 sm:grid-cols-6">
                {[['Students', d.students], ['Passed all', d.passed_all], ['With carry-overs', d.with_carry_overs], ['Highest GPA', d.highest_gpa?.toFixed?.(2) ?? '–'], ['Lowest GPA', d.lowest_gpa?.toFixed?.(2) ?? '–'], ['Average GPA', d.average_gpa ?? '–']].map(([l, n]) => (
                    <div key={l} className="rounded-lg border p-3 text-center"><div className="text-xl font-bold">{n}</div><div className="text-xs uppercase text-gray-500">{l}</div></div>
                ))}
            </div>
            <table className="mt-4 min-w-full border-collapse text-sm">
                <thead className="bg-brand-50"><tr>{['Course', 'Title', 'CU', 'Registered', 'Scored', 'Passed', 'Pass rate', 'Grade distribution'].map((h) => <th key={h} className="border px-2 py-1 text-left">{h}</th>)}</tr></thead>
                <tbody>{d.courses.map((c) => (
                    <tr key={c.code}><td className="border px-2 py-1 font-semibold">{c.code}</td><td className="border px-2 py-1">{c.title}</td><td className="border px-2 py-1 text-center">{c.credit_units}</td><td className="border px-2 py-1 text-center">{c.registered}</td><td className="border px-2 py-1 text-center">{c.scored}</td><td className="border px-2 py-1 text-center">{c.passed}</td>
                        <td className="border px-2 py-1"><div className="flex items-center gap-2"><div className="h-2 w-24 rounded-full bg-gray-200"><div className="h-2 rounded-full bg-brand-500" style={{ width: `${c.pass_rate || 0}%` }} /></div>{c.pass_rate !== null ? `${c.pass_rate}%` : '–'}</div></td>
                        <td className="border px-2 py-1 text-xs">{Object.entries(c.distribution).sort().map(([g, n]) => `${g}: ${n}`).join('  ·  ')}</td></tr>
                ))}</tbody>
            </table>
        </div>
    );
}

function Statement({ d, canAmend, onAmend, mode }) {
    return (
        <div>
            <div className="mb-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                <div><span className="text-gray-500">Name:</span> <b>{d.student.full_name}</b></div><div><span className="text-gray-500">Matric No.:</span> <b className="font-mono">{d.student.reg_no}</b></div>
                <div><span className="text-gray-500">Level:</span> Diploma {d.level}</div><div><span className="text-gray-500">Sex:</span> {d.student.sex}</div>
            </div>
            <table className="min-w-full border-collapse text-sm">
                <thead className="bg-brand-50"><tr>{['S/N', 'Course', 'Title', 'CU', ...(mode === 'split' ? ['CA', 'Exam'] : []), 'Total', 'Grade', 'GP', 'Weighted', ...(canAmend ? [''] : [])].map((h, i) => <th key={i} className="border px-2 py-1 text-left">{h}</th>)}</tr></thead>
                <tbody>{d.courses.map((c, i) => (
                    <tr key={i}><td className="border px-2 py-1">{i + 1}</td><td className="border px-2 py-1 font-semibold">{c.code}{c.carry && ' *'}</td><td className="border px-2 py-1">{c.title}</td><td className="border px-2 py-1 text-center">{c.credit_units}</td>
                        {mode === 'split' && <><td className="border px-2 py-1 text-center">{fmt(c.ca)}</td><td className="border px-2 py-1 text-center">{fmt(c.exam)}</td></>}
                        <td className="border px-2 py-1 text-center">{fmt(c.total)}</td><td className="border px-2 py-1 text-center font-bold">{c.code_special || c.grade}</td><td className="border px-2 py-1 text-center">{fmt(c.grade_point)}</td><td className="border px-2 py-1 text-center">{fmt(c.weighted)}</td>
                        {canAmend && <td className="border px-2 py-1 text-right"><button className="btn-secondary btn-sm" onClick={() => onAmend({ registration_id: c.registration_id, label: `${d.student.reg_no} · ${c.code}`, current: c })}>Amend</button></td>}</tr>
                ))}</tbody>
            </table>
            {d.result && (
                <div className="mt-4 flex flex-wrap gap-6 rounded-lg bg-brand-50 px-4 py-3 text-sm">
                    {['tcr', 'tce', 'twp', 'gpa', 'ctcr', 'ctce', 'ctwp', 'cgpa'].map((k) => <span key={k}>{k.toUpperCase()} <b>{['gpa', 'cgpa'].includes(k) ? Number(d.result[k]).toFixed(2) : fmt(d.result[k])}</b></span>)}
                    <span className="font-semibold">Remark: {d.result.remark}</span>
                </div>
            )}
        </div>
    );
}

function Final({ d }) {
    return (
        <div>
            <table className="min-w-full border-collapse text-sm">
                <thead className="bg-brand-50"><tr>{['S/N', 'Matric No.', 'Name', 'Total units', 'Units passed', 'Weighted points', 'Final CGPA', 'Class of diploma', 'Status', 'Outstanding'].map((h) => <th key={h} className="border px-2 py-1 text-left">{h}</th>)}</tr></thead>
                <tbody>{d.rows.map((r, i) => (
                    <tr key={r.student.id}><td className="border px-2 py-1">{i + 1}</td><td className="border px-2 py-1 font-mono text-xs">{r.student.reg_no}</td><td className="border px-2 py-1">{r.student.name}</td><td className="border px-2 py-1 text-center">{r.ctcr}</td><td className="border px-2 py-1 text-center">{r.ctce}</td><td className="border px-2 py-1 text-center">{fmt(r.ctwp)}</td>
                        <td className="border px-2 py-1 text-center font-bold">{r.cgpa !== null ? Number(r.cgpa).toFixed(2) : ''}</td><td className="border px-2 py-1 font-semibold">{r.class}</td><td className="border px-2 py-1 capitalize">{r.status}</td><td className="border px-2 py-1 text-orange-700">{r.outstanding.join(', ')}</td></tr>
                ))}</tbody>
            </table>
            <p className="mt-3 text-sm"><b>Graduated:</b> {d.graduated} · <b>Spillover:</b> {d.spillover} · {Object.entries(d.by_class).map(([k, n]) => `${k}: ${n}`).join(' · ')}</p>
        </div>
    );
}

function CourseResult({ d, canAmend, onAmend, mode }) {
    return (
        <div>
            <p className="mb-2 text-sm font-semibold">{d.course.code} — {d.course.title} ({d.course.credit_units} credit units)</p>
            <table className="min-w-full border-collapse text-sm">
                <thead className="bg-brand-50"><tr>{['S/N', 'Matric No.', 'Name', ...(mode === 'split' ? ['CA', 'Exam'] : []), 'Total', 'Grade', ...(canAmend ? [''] : [])].map((h, i) => <th key={i} className="border px-2 py-1 text-left">{h}</th>)}</tr></thead>
                <tbody>{d.rows.map((r, i) => (
                    <tr key={i}><td className="border px-2 py-1">{i + 1}</td><td className="border px-2 py-1 font-mono text-xs">{r.reg_no}</td><td className="border px-2 py-1">{r.name}{r.carry && ' *'}</td>
                        {mode === 'split' && <><td className="border px-2 py-1 text-center">{fmt(r.ca)}</td><td className="border px-2 py-1 text-center">{fmt(r.exam)}</td></>}
                        <td className="border px-2 py-1 text-center">{fmt(r.total)}</td><td className="border px-2 py-1 text-center font-bold">{r.grade}</td>
                        {canAmend && <td className="border px-2 py-1 text-right"><button className="btn-secondary btn-sm" onClick={() => onAmend({ registration_id: r.registration_id, label: `${r.reg_no} · ${d.course.code}`, current: r })}>Amend</button></td>}</tr>
                ))}</tbody>
            </table>
            <p className="mt-3 text-sm"><b>Grade distribution:</b> {Object.entries(d.distribution).sort().map(([g, n]) => `${g}: ${n}`).join(' · ')} · <b>Average score:</b> {d.average ?? '–'}</p>
        </div>
    );
}

export default function Results({ views, view, filters, filterOptions, result, students, courses, footer }) {
    const { auth } = usePage().props;
    const [amend, setAmend] = useState(null);
    const mode = usePage().props.mode || 'split';
    const af = useForm({ registration_id: '', ca: '', exam: '', total: '', code: '', reason: '' });
    const scope = { school_id: filters.school_id, programme_id: filters.programme_id, session_id: filters.session_id, level: filters.level, semester: filters.semester };
    const fields = view === 'final' ? ['school', 'programme', 'session'] : ['school', 'programme', 'session', 'level', 'semester'];
    const params = result?.params || {};
    const canAmend = auth.user.is_kasu_admin && result && !result.isDraft && ['course', 'statement'].includes(view);
    const openAmend = (a) => { af.setData({ registration_id: a.registration_id, ca: a.current.ca ?? '', exam: a.current.exam ?? '', total: a.current.total ?? '', code: '', reason: '' }); af.clearErrors(); setAmend(a); };
    return (
        <AppLayout title="Results">
            <Head title="Results" />
            <PageHeader title="Results" subtitle="View results on screen, print them, or download them as PDF or Excel. Unapproved results carry a DRAFT mark."
                actions={result && <>
                    <a className="btn-secondary" target="_blank" rel="noreferrer" href={route('results.pdf', params)}><PrinterIcon className="h-4 w-4" /> Print</a>
                    <a className="btn-secondary" href={route('results.pdf', { ...params, download: 1 })}><ArrowDownTrayIcon className="h-4 w-4" /> PDF</a>
                    <a className="btn-secondary" href={route('results.excel', params)}><TableCellsIcon className="h-4 w-4" /> Excel</a>
                </>} />
            <div className="no-print mb-4 flex flex-wrap gap-1 rounded-xl bg-white p-1 shadow-sm ring-1 ring-gray-200">
                {Object.entries(views).map(([k, l]) => (
                    <button key={k} onClick={() => router.get(route('results.index'), { ...scope, view: k }, { preserveScroll: true })} className={`rounded-lg px-4 py-2 text-sm font-semibold ${view === k ? 'bg-brand-600 text-white' : 'text-gray-600 hover:bg-gray-100'}`}>{l}</button>
                ))}
            </div>
            <FilterBar options={filterOptions} value={scope} routeName="results.index" fields={fields} extra={{ view }}>
                {view === 'statement' && students.length > 0 && (
                    <div className="min-w-[240px] flex-1"><label className="label">Student</label>
                        <select className="input" value={filters.student_id || ''} onChange={(e) => router.get(route('results.index'), { ...scope, view, student_id: e.target.value })}><option value="">Choose student…</option>{students.map((s) => <option key={s.id} value={s.id}>{s.reg_no} — {s.full_name}</option>)}</select></div>
                )}
                {view === 'course' && courses.length > 0 && (
                    <div className="min-w-[240px] flex-1"><label className="label">Course</label>
                        <select className="input" value={filters.course_id || ''} onChange={(e) => router.get(route('results.index'), { ...scope, view, course_id: e.target.value })}><option value="">Choose course…</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.code} — {c.title}</option>)}</select></div>
                )}
            </FilterBar>
            {!result ? <Card><Empty title="Choose what to show">{view === 'statement' ? 'Pick the class above, then a student.' : view === 'course' ? 'Pick the class above, then a course.' : 'Pick the filters above.'}</Empty></Card> : (
                <div className="card relative overflow-hidden p-6">
                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center">
                        <img src={result.header.watermark_url} alt="" className="w-[420px] max-w-[70%] select-none" style={result.header.watermark_faded ? {} : { opacity: 0.08 }} />
                    </div>
                    {result.isDraft && <div className="pointer-events-none absolute inset-0 flex items-center justify-center"><span className="-rotate-12 select-none text-[120px] font-black tracking-widest text-red-600/10">DRAFT</span></div>}
                    <Header h={result.header} isDraft={result.isDraft} />
                    <div className="relative mt-4">
                        {result.view === 'broadsheet' && <Broadsheet d={result.data} />}
                        {result.view === 'summary' && <Summary d={result.data} />}
                        {result.view === 'statement' && <Statement d={result.data} canAmend={canAmend} onAmend={openAmend} mode={mode} />}
                        {result.view === 'final' && <Final d={result.data} />}
                        {result.view === 'course' && <CourseResult d={result.data} canAmend={canAmend} onAmend={openAmend} mode={mode} />}
                    </div>
                    <Signatories list={result.signatories} footer={footer} />
                </div>
            )}
            <FormModal show={!!amend} onClose={() => setAmend(null)} title={`Request amendment · ${amend?.label || ''}`} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setAmend(null)}>Cancel</button><button className="btn-primary" disabled={af.processing} onClick={() => af.post(route('amendments.store'), { preserveScroll: true, onSuccess: () => setAmend(null) })}>Request amendment</button></>}>
                <div className="space-y-4">
                    <p className="text-sm text-gray-600">This score is approved. Your change goes to another KASU admin for approval before it applies.</p>
                    <div className="flex gap-3">
                        {mode === 'split' ? <>
                            <Field label="CA" error={af.errors.ca}><input className="input w-24" value={af.data.ca} onChange={(e) => af.setData('ca', e.target.value)} /></Field>
                            <Field label="Exam" error={af.errors.exam}><input className="input w-24" value={af.data.exam} onChange={(e) => af.setData('exam', e.target.value)} /></Field>
                        </> : <Field label="Total" error={af.errors.total}><input className="input w-24" value={af.data.total} onChange={(e) => af.setData('total', e.target.value)} /></Field>}
                        <Field label="Or code"><input className="input w-24" value={af.data.code} onChange={(e) => af.setData('code', e.target.value.toUpperCase())} placeholder="ABS" /></Field>
                    </div>
                    <Field label="Reason" error={af.errors.reason || af.errors.registration_id}><textarea className="input" rows={3} value={af.data.reason} onChange={(e) => af.setData('reason', e.target.value)} placeholder="e.g. Marking error found on re-check of the script" /></Field>
                </div>
            </FormModal>
        </AppLayout>
    );
}
