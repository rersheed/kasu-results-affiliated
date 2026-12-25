import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ArrowLeftIcon, DocumentTextIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Empty, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';
import { LetterButton } from '@/Pages/Letters/Index';
import { fmt, levelLabel, semLabel } from '@/lib/grading';

export default function Show({ student, enrollments, semesters, plan, canChangeCurriculum, curricula = [], intakeCurriculum, isKasuAdmin = false, letters = null }) {
    const [fixing, setFixing] = useState(false);
    const matric = useForm({ matric_no: student.matric_no || '', reason: '' });
    const [changing, setChanging] = useState(false);
    const form = useForm({ curriculum_id: student.curriculum_id || '', reason: '' });
    const openChange = () => { form.clearErrors(); form.setData({ curriculum_id: student.curriculum_id || '', reason: '' }); setChanging(true); };
    return (
        <AppLayout title={student.number}>
            <Head title={student.number} />
            <PageHeader title={`${student.surname.toUpperCase()}, ${student.other_names}`} subtitle={`${student.number} · ${student.programme.name} · ${student.school.name}`}
                actions={<Link href={route('students.index')} className="btn-secondary"><ArrowLeftIcon className="h-4 w-4" /> Students</Link>} />
            <div className="grid gap-4 xl:grid-cols-3">
                <Card title="Details">
                    <dl className="grid grid-cols-2 gap-3 text-sm">
                        <dt className="text-gray-500">Matric number</dt>
                        <dd>
                            <span className="font-mono text-xs font-semibold">{student.matric_no || <span className="text-amber-700">Not yet generated</span>}</span>
                            {student.matric_no && student.reg_no !== student.matric_no && <div className="text-xs text-gray-500">Old reg no: {student.reg_no}</div>}
                            {isKasuAdmin && <div><button className="mt-1 text-xs text-brand-700 hover:underline" onClick={() => { matric.clearErrors(); matric.setData({ matric_no: student.matric_no || '', reason: '' }); setFixing(true); }}>Correct matric number</button></div>}
                        </dd>
                        <dt className="text-gray-500">Status</dt><dd><StatusBadge status={student.status} /></dd>
                        <dt className="text-gray-500">Sex</dt><dd>{student.sex || '—'}</dd>
                        <dt className="text-gray-500">Date of birth</dt><dd>{student.dob?.slice(0, 10) || '—'}</dd>
                        <dt className="text-gray-500">Phone</dt><dd>{student.phone || '—'}</dd>
                        <dt className="text-gray-500">Entry session</dt><dd>{student.entry_session?.name}</dd>
                        <dt className="text-gray-500">Curriculum</dt>
                        <dd>
                            {student.curriculum ? <Link href={route('curricula.show', student.curriculum.id)} className="font-semibold text-brand-700 hover:underline">{student.curriculum.name}</Link> : <span className="text-red-600">Not set</span>}
                            {student.curriculum && intakeCurriculum && intakeCurriculum.id !== student.curriculum.id && <div className="text-xs text-amber-700">Changed from the intake's {intakeCurriculum.name}</div>}
                            {canChangeCurriculum && <div><button className="mt-1 text-xs text-brand-700 hover:underline" onClick={openChange}>Change curriculum</button></div>}
                        </dd>
                        <dt className="text-gray-500">Registered in</dt><dd>{enrollments.map((e) => `${e.session.name} (D${e.level})`).join(', ')}</dd>
                        {student.certificate_issued_at && <><dt className="text-gray-500">Certificate</dt><dd>Issued {student.certificate_issued_at.slice(0, 10)}</dd></>}
                        {student.final_cgpa !== null && <><dt className="text-gray-500">Final CGPA</dt><dd className="font-bold">{Number(student.final_cgpa).toFixed(2)}</dd><dt className="text-gray-500">Class</dt><dd className="font-semibold">{student.final_class}</dd></>}
                    </dl>
                    {letters && (
                        <div className="mt-5 border-t pt-4">
                            <div className="mb-2 text-sm font-semibold text-gray-800">Letters (PDF)</div>
                            <div className="flex flex-wrap gap-2">
                                <LetterButton studentId={student.id} type="admission" refusal={letters.admission} label="Admission letter" />
                                <LetterButton studentId={student.id} type="twc" refusal={letters.twc} label="To Whom It May Concern" />
                            </div>
                            {letters.twc && <p className="mt-1 text-xs text-gray-500">{letters.twc}</p>}
                            {isKasuAdmin && <button className="mt-2 text-xs font-semibold text-brand-700 hover:underline" onClick={() => router.post(route('admin.students.certificate', student.id), { issued: !student.certificate_issued_at }, { preserveScroll: true })}>{student.certificate_issued_at ? 'Clear "certificate issued"' : 'Mark certificate as issued'}</button>}
                            {letters.issued.length > 0 && (
                                <ul className="mt-2 space-y-0.5 text-xs text-gray-600">
                                    {letters.issued.map((l) => <li key={l.id}><span className={l.revoked ? 'line-through text-gray-400' : 'font-mono'}>{l.reference}</span> · {l.type_label} · {l.created_at}{l.revoked && <span className="ml-1 font-semibold text-red-700">revoked</span>}</li>)}
                                </ul>
                            )}
                        </div>
                    )}
                </Card>
                <Card title="Semester plan" className="xl:col-span-2" bodyClass="p-0">
                    <table className="table-std"><thead><tr><th>#</th><th>Session</th><th>Semester</th><th>Entered by</th></tr></thead>
                        <tbody className="divide-y divide-gray-100">{plan.map((p) => <tr key={p.order}><td>{p.order}</td><td>{p.session}</td><td>{levelLabel(p.level)}, {semLabel(p.semester)}</td><td>{p.by}</td></tr>)}</tbody></table>
                </Card>
            </div>
            <div className="mt-4 space-y-4">
                {!semesters.length && <Card><Empty title="No courses registered yet" /></Card>}
                {semesters.map((s) => (
                    <Card key={s.key} title={`${s.session} · ${semLabel(s.semester)}`} bodyClass="p-0"
                        actions={<Link className="btn-secondary btn-sm" href={route('results.index', { view: 'statement', student_id: student.id, session_id: s.session_id, semester: s.semester, school_id: student.school_id, programme_id: student.programme_id })}><DocumentTextIcon className="h-4 w-4" /> Statement of result</Link>}>
                        <table className="table-std">
                            <thead><tr><th>Course</th><th>Title</th><th className="text-center">CU</th><th className="text-center">Score</th><th className="text-center">Grade</th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {s.courses.map((c, i) => (
                                    <tr key={i}><td className="font-semibold">{c.code}{c.carry && <span className="ml-2 rounded bg-orange-100 px-1.5 py-0.5 text-[10px] font-bold text-orange-700">CARRY-OVER</span>}{c.type === 'elective' && <span className="ml-2 text-[10px] text-gold-600">ELECTIVE</span>}</td>
                                        <td>{c.title}</td><td className="text-center">{c.cu}</td><td className="text-center">{fmt(c.total)}</td>
                                        <td className={`text-center font-bold ${c.grade === 'F' ? 'text-red-600' : ''}`}>{c.grade || <span className="font-normal text-gray-400">pending</span>}</td></tr>
                                ))}
                            </tbody>
                        </table>
                        {s.result && (
                            <div className="flex flex-wrap gap-6 border-t bg-brand-50/50 px-5 py-3 text-sm">
                                <span>TCR <b>{s.result.tcr}</b></span><span>TCE <b>{s.result.tce}</b></span><span>GPA <b>{Number(s.result.gpa).toFixed(2)}</b></span>
                                <span>CTCR <b>{s.result.ctcr}</b></span><span>CGPA <b>{Number(s.result.cgpa).toFixed(2)}</b></span><span className="font-semibold">{s.result.remark}</span>
                            </div>
                        )}
                    </Card>
                ))}
            </div>
            <FormModal show={changing} onClose={() => setChanging(false)} title={`Change curriculum · ${student.number}`} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setChanging(false)}>Cancel</button><button className="btn-primary" disabled={form.processing || !form.data.reason.trim() || Number(form.data.curriculum_id) === student.curriculum_id} onClick={() => form.post(route('students.curriculum', student.id), { preserveScroll: true, onSuccess: () => setChanging(false) })}>Change curriculum</button></>}>
                <div className="space-y-4">
                    <p className="text-sm text-gray-600">For a transferred or repeating student. Courses already registered and their scores stay as they are; levels registered from now on use the new curriculum. The change is recorded in the audit log.</p>
                    <Field label="Curriculum" error={form.errors.curriculum_id}>
                        <select className="input" value={form.data.curriculum_id} onChange={(e) => form.setData('curriculum_id', e.target.value)}>
                            <option value="">Choose…</option>
                            {curricula.map((c) => <option key={c.id} value={c.id}>{c.name}{c.status !== 'active' ? ` (${c.status})` : ''}</option>)}
                        </select>
                    </Field>
                    <Field label="Reason" error={form.errors.reason}><textarea className="input" rows={3} value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} placeholder="e.g. Transferred from the 2024/2025 class" /></Field>
                </div>
            </FormModal>
            <FormModal show={fixing} onClose={() => setFixing(false)} title="Correct matric number" maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setFixing(false)}>Cancel</button><button className="btn-primary" disabled={matric.processing || !matric.data.reason.trim()} onClick={() => matric.put(route('admin.students.matric', student.id), { preserveScroll: true, onSuccess: () => setFixing(false) })}>Save matric number</button></>}>
                <div className="space-y-4">
                    <p className="text-sm text-gray-600">Only KASU can correct a matric number. It must keep the format of this student's programme, college and entry session and must not be used by another student. The change is recorded in the audit log.</p>
                    <Field label="Matric number" error={matric.errors.matric_no}><Input className="font-mono" value={matric.data.matric_no} onChange={(e) => matric.setData('matric_no', e.target.value.toUpperCase())} /></Field>
                    <Field label="Reason" error={matric.errors.reason}><textarea className="input" rows={3} value={matric.data.reason} onChange={(e) => matric.setData('reason', e.target.value)} placeholder="e.g. Number typed wrongly at upload" /></Field>
                </div>
            </FormModal>
        </AppLayout>
    );
}
