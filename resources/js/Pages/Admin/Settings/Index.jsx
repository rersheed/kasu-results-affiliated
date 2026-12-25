import { Head, Link, router, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Field, Input, PageHeader } from '@/Components/UI';

export default function Settings({ settings, logo_url, missing_matric = 0 }) {
    const form = useForm({ ...settings, double_entry_required: settings.double_entry_required === '1', school_sees_sem4_before_approval: settings.school_sees_sem4_before_approval === '1', probation_cgpa: settings.probation_cgpa ?? '', logo: null });
    const e = form.errors;
    const set = (k) => (ev) => form.setData(k, ev.target.type === 'checkbox' ? ev.target.checked : ev.target.value);
    return (
        <AppLayout title="Settings">
            <Head title="Settings" />
            <PageHeader title="Settings" subtitle="The result sheet header, score entry and calculation rules." actions={<button className="btn-primary" disabled={form.processing} onClick={() => form.post(route('admin.settings.update'), { forceFormData: true, preserveScroll: true })}>Save settings</button>} />
            <div className="grid gap-4 xl:grid-cols-2">
                <Card title="Result sheet header">
                    <div className="space-y-4">
                        <div className="flex items-center gap-4">
                            <img src={logo_url || '/images/kasu-logo.png'} alt="" className="h-16 w-auto rounded-lg border bg-white object-contain p-1" />
                            <Field label="KASU logo" error={e.logo} hint="PNG or JPG, up to 2 MB"><input type="file" accept="image/*" className="text-sm" onChange={(ev) => form.setData('logo', ev.target.files[0])} /></Field>
                        </div>
                        <Field label="University name" error={e.university_name}><Input value={form.data.university_name} onChange={set('university_name')} /></Field>
                        <Field label="College name" error={e.college_name}><Input value={form.data.college_name} onChange={set('college_name')} /></Field>
                        <Field label="Institute name" error={e.institute_name}><Input value={form.data.institute_name} onChange={set('institute_name')} /></Field>
                        <Field label="Footer note" error={e.footer_note}><Input value={form.data.footer_note || ''} onChange={set('footer_note')} /></Field>
                        <p className="text-xs text-gray-500">Result sheets carry a faded copy of this logo as a watermark. Unapproved sheets also show DRAFT.</p>
                    </div>
                </Card>
                <div className="space-y-4">
                    <Card title="Score entry">
                        <div className="space-y-4">
                            <Field label="How scores are entered" error={e.score_mode}>
                                <select className="input" value={form.data.score_mode} onChange={set('score_mode')}><option value="split">CA and exam separately (total added automatically)</option><option value="total">One total out of 100</option></select>
                            </Field>
                            {form.data.score_mode === 'split' && (
                                <div className="grid grid-cols-2 gap-4">
                                    <Field label="CA maximum" error={e.ca_max}><Input type="number" value={form.data.ca_max} onChange={set('ca_max')} /></Field>
                                    <Field label="Exam maximum" error={e.exam_max}><Input type="number" value={form.data.exam_max} onChange={set('exam_max')} /></Field>
                                </div>
                            )}
                            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={form.data.double_entry_required} onChange={set('double_entry_required')} /> Recommend double entry for Diploma 2, Second Semester scores</label>
                        </div>
                    </Card>
                    <Card title="Matric numbers and letters">
                        <div className="space-y-3 text-sm">
                            <p className="text-gray-600">Every new student gets a matric number automatically: <span className="font-mono">KASU/DE/PROGRAMME/COLLEGE/YY/1001</span>. YY is the entry session (2025/2026 → 25); each programme, college and entry session counts from 1001.</p>
                            <div className="flex flex-wrap items-center gap-3">
                                <button type="button" className="btn-secondary" disabled={!missing_matric} onClick={() => router.post(route('admin.students.generate-matric'), {}, { preserveScroll: true })}>Generate missing matric numbers</button>
                                <span className="text-gray-500">{missing_matric ? `${missing_matric} student(s) have no matric number yet.` : 'Every student has a matric number.'}</span>
                            </div>
                            <Link href={route('admin.letters.wording')} className="text-brand-700 hover:underline">Edit the wording of admission and To Whom It May Concern letters →</Link>
                        </div>
                    </Card>
                    <Card title="Calculation">
                        <div className="space-y-4">
                            <Field label="Retaken (carry-over) courses in the CGPA" error={e.carry_over_rule}>
                                <select className="input" value={form.data.carry_over_rule} onChange={set('carry_over_rule')}><option value="both">Both attempts count</option><option value="replace">The new attempt replaces the old one</option></select>
                            </Field>
                            <Field label="Probation below CGPA" error={e.probation_cgpa} hint="Leave empty for no probation rule"><Input type="number" step="0.01" value={form.data.probation_cgpa} onChange={set('probation_cgpa')} /></Field>
                            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={form.data.school_sees_sem4_before_approval} onChange={set('school_sees_sem4_before_approval')} /> Colleges can see Diploma 2, Second Semester results before KASU approves them</label>
                        </div>
                    </Card>
                </div>
            </div>
        </AppLayout>
    );
}
