import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon, ArrowLeftIcon, DocumentDuplicateIcon, PencilSquareIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, ConfirmModal, Field, FormModal, Input, Notice, PageHeader, StatusBadge } from '@/Components/UI';

const blank = { code: '', title: '', credit_units: 2, level: 1, semester: 1, type: 'core', register_existing: false };
const STAGES = [[1, 1], [1, 2], [2, 1], [2, 2]];

export default function CurriculumEdit({ curriculum, courses, rules, inUse, canEdit, canManage, lockReason }) {
    const [importing, setImporting] = useState(false);
    const [removeMissing, setRemoveMissing] = useState(false);
    const [editing, setEditing] = useState(null);
    const [del, setDel] = useState(null);
    const [details, setDetails] = useState(false);
    const [copying, setCopying] = useState(false);
    const [status, setStatus] = useState(null);
    const [remove, setRemove] = useState(false);
    const form = useForm(blank);
    const infoForm = useForm({ name: curriculum.name, notes: curriculum.notes || '' });
    const copyForm = useForm({ name: '' });
    const ruleForm = useForm({ rules });
    const used = editing && editing !== 'new' && editing.registrations_count > 0;
    const live = curriculum.status === 'active' && inUse;

    const open = (c, stage) => {
        form.clearErrors();
        form.setData(c ? { code: c.code, title: c.title, credit_units: c.credit_units, level: c.level, semester: c.semester, type: c.type, register_existing: false } : { ...blank, level: stage[0], semester: stage[1] });
        setEditing(c || 'new');
    };
    const submit = (e) => {
        e?.preventDefault();
        const o = { preserveScroll: true, onSuccess: () => setEditing(null) };
        if (editing === 'new') form.post(route('admin.curricula.courses.store', curriculum.id), o);
        else form.put(route('admin.curricula.courses.update', [curriculum.id, editing.id]), o);
    };
    const setRule = (i, k, v) => { const x = [...ruleForm.data.rules]; x[i] = { ...x[i], [k]: v }; ruleForm.setData('rules', x); };

    return (
        <AppLayout title={curriculum.name}>
            <Head title={curriculum.name} />
            <PageHeader title={<span className="flex items-center gap-3">{curriculum.name} <StatusBadge status={curriculum.status} /></span>}
                subtitle={`${curriculum.programme.code} · ${curriculum.programme.name}. Intakes: ${curriculum.intakes.length ? curriculum.intakes.join(', ') : 'none yet'} · ${curriculum.students_count} students.`}
                actions={<>
                    {canEdit && <ImportButtons type="courses" params={{ curriculum_id: curriculum.id }} title="courses" filled onUpload={() => setImporting(true)} />}
                    {canManage && <button className="btn-secondary" onClick={() => { infoForm.setData({ name: curriculum.name, notes: curriculum.notes || '' }); setDetails(true); }}><PencilSquareIcon className="h-4 w-4" /> Rename</button>}
                    {canManage && <button className="btn-secondary" onClick={() => { copyForm.setData('name', ''); copyForm.clearErrors(); setCopying(true); }}><DocumentDuplicateIcon className="h-4 w-4" /> Copy</button>}
                    {canManage && curriculum.status !== 'active' && <button className="btn-primary" onClick={() => setStatus('active')}>Activate</button>}
                    {canManage && curriculum.status === 'active' && <button className="btn-secondary" onClick={() => setStatus('retired')}>Retire</button>}
                    {canManage && curriculum.status === 'draft' && !curriculum.students_count && <button className="btn-secondary text-red-600" onClick={() => setRemove(true)}>Delete draft</button>}
                    {canManage && <Link href={route('admin.curricula.index', { programme_id: curriculum.programme_id })} className="btn-secondary"><ArrowLeftIcon className="h-4 w-4" /> Curricula</Link>}
                </>} />
            <div className="mb-4 space-y-2">
                {curriculum.notes && <Notice tone="info">{curriculum.notes}</Notice>}
                {lockReason && <Notice>{lockReason}</Notice>}
                {!canManage && <Notice tone="info">This is the curriculum your students follow. Only KASU can change it.</Notice>}
                {canEdit && live && <Notice>Students are registered on this curriculum. You can rename courses and change credit units (GPA and CGPA are recalculated). Courses with registrations cannot be removed or moved. When you add a core course you can choose to register it for existing students.</Notice>}
                {canEdit && curriculum.status === 'draft' && <Notice tone="info">Draft: change anything, then activate it and map an intake to it under Intake mapping.</Notice>}
            </div>
            <div className="grid gap-4 xl:grid-cols-2">
                {STAGES.map(([l, s], i) => {
                    const list = courses.filter((c) => c.level === l && c.semester === s);
                    const core = list.filter((c) => c.type === 'core');
                    const elective = list.filter((c) => c.type === 'elective');
                    const units = core.reduce((a, c) => a + c.credit_units, 0);
                    return (
                        <Card key={i} title={`Semester ${i + 1}: Diploma ${l}, ${s === 1 ? 'First' : 'Second'} Semester · ${core.length} core (${units} units), ${elective.length} elective`} bodyClass="p-0"
                            actions={canEdit && <button className="btn-secondary btn-sm" onClick={() => open(null, [l, s])}><PlusIcon className="h-4 w-4" /> Add course</button>}>
                            <table className="table-std">
                                <thead><tr><th>Code</th><th>Title</th><th className="text-center">CU</th><th>Type</th><th className="text-center">Registered</th>{canEdit && <th></th>}</tr></thead>
                                <tbody className="divide-y divide-gray-100">
                                    {[...core, ...elective].map((c) => (
                                        <tr key={c.id}>
                                            <td className="font-mono text-xs font-semibold">{c.code}</td><td>{c.title}</td><td className="text-center">{c.credit_units}</td>
                                            <td><span className={`rounded px-1.5 py-0.5 text-xs font-semibold ${c.type === 'core' ? 'bg-brand-50 text-brand-700' : 'bg-yellow-50 text-gold-600'}`}>{c.type}</span></td>
                                            <td className="text-center text-xs text-gray-500">{c.registrations_count}</td>
                                            {canEdit && <td className="whitespace-nowrap text-right"><button className="btn-secondary btn-sm" onClick={() => open(c)}>Edit</button>{' '}{!c.registrations_count && <button className="btn-secondary btn-sm text-red-600" onClick={() => setDel(c)}>Remove</button>}</td>}
                                        </tr>
                                    ))}
                                    {!list.length && <tr><td colSpan={6} className="py-6 text-center text-sm text-gray-400">No courses yet</td></tr>}
                                </tbody>
                            </table>
                        </Card>
                    );
                })}
            </div>
            <Card title="Elective units per semester" className="mt-4" actions={canEdit && <button className="btn-primary btn-sm" disabled={ruleForm.processing} onClick={() => ruleForm.put(route('admin.curricula.rules', curriculum.id), { preserveScroll: true })}>Save rules</button>}>
                <div className="grid gap-4 sm:grid-cols-4">
                    {ruleForm.data.rules.map((r, i) => (
                        <div key={i} className="rounded-lg border p-3">
                            <div className="mb-2 text-xs font-semibold uppercase text-gray-500">Semester {i + 1}</div>
                            <div className="flex gap-2">
                                <Field label="Min units"><Input type="number" min="0" disabled={!canEdit} value={r.min_units ?? 0} onChange={(e) => setRule(i, 'min_units', e.target.value)} /></Field>
                                <Field label="Max units"><Input type="number" min="0" disabled={!canEdit} value={r.max_units ?? ''} onChange={(e) => setRule(i, 'max_units', e.target.value)} /></Field>
                            </div>
                        </div>
                    ))}
                </div>
            </Card>

            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? `Add course · ${curriculum.name}` : `Edit ${editing?.code || ''} · ${curriculum.name}`} maxWidth="2xl"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>Save</button></>}>
                <form onSubmit={submit} className="grid gap-4 sm:grid-cols-6">
                    <Field label="Course code" error={form.errors.code} className="sm:col-span-2"><Input value={form.data.code} disabled={used} onChange={(e) => form.setData('code', e.target.value)} placeholder="EDU 111" /></Field>
                    <Field label="Title" error={form.errors.title} className="sm:col-span-4"><Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} /></Field>
                    <Field label="Credit units" error={form.errors.credit_units} className="sm:col-span-2"><Input type="number" min="1" max="12" value={form.data.credit_units} onChange={(e) => form.setData('credit_units', e.target.value)} /></Field>
                    <Field label="Level" error={form.errors.level} className="sm:col-span-2"><select className="input" disabled={used} value={form.data.level} onChange={(e) => form.setData('level', Number(e.target.value))}><option value={1}>Diploma 1</option><option value={2}>Diploma 2</option></select></Field>
                    <Field label="Semester" error={form.errors.semester} className="sm:col-span-2"><select className="input" disabled={used} value={form.data.semester} onChange={(e) => form.setData('semester', Number(e.target.value))}><option value={1}>First</option><option value={2}>Second</option></select></Field>
                    <Field label="Type" error={form.errors.type} className="sm:col-span-3"><select className="input" disabled={used} value={form.data.type} onChange={(e) => form.setData('type', e.target.value)}><option value="core">Core (registered for every student)</option><option value="elective">Elective (college chooses)</option></select></Field>
                    {editing === 'new' && curriculum.status === 'active' && form.data.type === 'core' && (
                        <label className="flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm sm:col-span-6">
                            <input type="checkbox" className="mt-0.5 rounded text-brand-600" checked={!!form.data.register_existing} onChange={(e) => form.setData('register_existing', e.target.checked)} />
                            <span><b>Register it for existing students of this curriculum</b> who are already in Diploma {form.data.level}, in the session they took that level. Leave unticked to apply it only to students registered from now on.</span>
                        </label>
                    )}
                    {used && <p className="text-xs text-amber-700 sm:col-span-6">{editing.registrations_count} registrations use this course, so only its title and credit units can change. Changing credit units recalculates the GPA and CGPA of those students. Other curricula are not affected.</p>}
                </form>
            </FormModal>
            <FormModal show={details} onClose={() => setDetails(false)} title="Rename curriculum" maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setDetails(false)}>Cancel</button><button className="btn-primary" disabled={infoForm.processing} onClick={() => infoForm.put(route('admin.curricula.update', curriculum.id), { preserveScroll: true, onSuccess: () => setDetails(false) })}>Save</button></>}>
                <div className="space-y-4">
                    <Field label="Name" error={infoForm.errors.name}><Input value={infoForm.data.name} onChange={(e) => infoForm.setData('name', e.target.value)} /></Field>
                    <Field label="Notes" error={infoForm.errors.notes}><textarea className="input" rows={3} value={infoForm.data.notes} onChange={(e) => infoForm.setData('notes', e.target.value)} /></Field>
                </div>
            </FormModal>
            <FormModal show={copying} onClose={() => setCopying(false)} title={`Copy ${curriculum.name}`} maxWidth="lg"
                footer={<><button className="btn-secondary" onClick={() => setCopying(false)}>Cancel</button><button className="btn-primary" disabled={copyForm.processing} onClick={() => copyForm.post(route('admin.curricula.copy', curriculum.id))}>Copy into a draft</button></>}>
                <Field label="Name of the new curriculum" error={copyForm.errors.name} hint="All four semesters and the elective rules are copied."><Input value={copyForm.data.name} onChange={(e) => copyForm.setData('name', e.target.value)} placeholder={`${curriculum.programme.code} ${new Date().getFullYear()} Curriculum`} /></Field>
            </FormModal>
            <ConfirmModal show={!!del} tone="danger" onClose={() => setDel(null)} title="Remove course?" confirmLabel="Remove"
                onConfirm={() => router.delete(route('admin.curricula.courses.destroy', [curriculum.id, del.id]), { preserveScroll: true, onFinish: () => setDel(null) })}>
                {del?.code} — {del?.title} will be removed from {curriculum.name}.
            </ConfirmModal>
            <ConfirmModal show={!!status} onClose={() => setStatus(null)} tone={status === 'retired' ? 'danger' : 'primary'} title={status === 'active' ? 'Activate this curriculum?' : 'Retire this curriculum?'} confirmLabel={status === 'active' ? 'Activate' : 'Retire'}
                onConfirm={() => router.post(route('admin.curricula.status', curriculum.id), { status }, { preserveScroll: true, onFinish: () => setStatus(null) })}>
                {status === 'active' ? 'It can then be mapped to intakes under Intake mapping.' : 'Students already on it keep it until they finish. No new intake can be mapped to it.'}
            </ConfirmModal>
            <ConfirmModal show={remove} tone="danger" onClose={() => setRemove(false)} title="Delete this draft?" confirmLabel="Delete"
                onConfirm={() => router.delete(route('admin.curricula.destroy', curriculum.id), { onFinish: () => setRemove(false) })}>
                {curriculum.name} and its courses will be deleted.
            </ConfirmModal>
            <ImportModal show={importing} onClose={() => setImporting(false)} type="courses" title={`Courses of ${curriculum.name}`} params={{ curriculum_id: curriculum.id }} filled
                optionValues={{ remove_missing: removeMissing }} reload={['courses', 'curriculum', 'inUse']}
                steps={['Download the current course list (all four semesters) or a blank template.', 'Edit it in Excel: change titles or credit units, add rows for new courses.', 'Upload it and check the preview. Credit-unit changes recalculate GPA and CGPA; courses with registrations keep their code, level, semester and type.']}
                options={<label className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-0.5 rounded text-brand-600" checked={removeMissing} onChange={(e) => setRemoveMissing(e.target.checked)} /><span><b>Remove courses not in this file</b><br /><span className="text-gray-500">The preview lists them first. Courses that students are registered for are never removed.</span></span></label>} />
        </AppLayout>
    );
}
