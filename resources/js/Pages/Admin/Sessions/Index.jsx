import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';
import { levelLabel, semLabel } from '@/lib/grading';

function SessionRow({ s }) {
    const w = (n) => s.windows.find((x) => x.semester === n) || {};
    const form = useForm({ status: s.status, is_current: s.is_current, windows: [1, 2].map((n) => ({ semester: n, opens_on: w(n).opens_on?.slice(0, 10) || '', deadline: w(n).deadline?.slice(0, 10) || '' })) });
    const setW = (i, k, v) => { const x = [...form.data.windows]; x[i] = { ...x[i], [k]: v }; form.setData('windows', x); };
    return (
        <tr className="align-top">
            <td className="font-semibold">{s.name}{s.is_current && <span className="ml-2 rounded bg-gold-500 px-1.5 py-0.5 text-[10px] font-bold text-white">CURRENT</span>}</td>
            <td><select className="input w-28" value={form.data.status} onChange={(e) => form.setData('status', e.target.value)}><option value="open">Open</option><option value="closed">Closed</option></select></td>
            <td><label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={!!form.data.is_current} onChange={(e) => form.setData('is_current', e.target.checked)} /> Current</label></td>
            {form.data.windows.map((win, i) => (
                <td key={i}>
                    <div className="flex gap-2">
                        <div><div className="text-[10px] uppercase text-gray-500">Opens</div><input type="date" className="input w-36" value={win.opens_on} onChange={(e) => setW(i, 'opens_on', e.target.value)} /></div>
                        <div><div className="text-[10px] uppercase text-gray-500">Deadline</div><input type="date" className="input w-36" value={win.deadline} onChange={(e) => setW(i, 'deadline', e.target.value)} /></div>
                    </div>
                </td>
            ))}
            <td><button className="btn-primary btn-sm" disabled={form.processing || !form.isDirty} onClick={() => form.put(route('admin.sessions.update', s.id), { preserveScroll: true })}>Save</button></td>
        </tr>
    );
}

export default function Sessions({ sessions, plan, intakeOptions = [] }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ start_year: (sessions[0]?.start_year || new Date().getFullYear() - 1) + 1, copy_setup: true, intakes: [] });
    const openNew = () => { form.setData((d) => ({ ...d, intakes: intakeOptions.map((p) => ({ programme_id: p.id, curriculum_id: p.default || '' })) })); setOpen(true); };
    const setIntake = (i, v) => { const x = [...form.data.intakes]; x[i] = { ...x[i], curriculum_id: v }; form.setData('intakes', x); };
    return (
        <AppLayout title="Sessions">
            <Head title="Sessions" />
            <PageHeader title="Sessions and upload windows" subtitle="Open a session, mark the current one, and set the upload deadline for each semester. Late colleges are flagged." actions={<button className="btn-primary" onClick={openNew}><PlusIcon className="h-4 w-4" /> New session</button>} />
            <Card bodyClass="p-0">
                <div className="overflow-x-auto">
                    <table className="table-std">
                        <thead><tr><th>Session</th><th>Status</th><th>Current</th><th>First semester</th><th>Second semester</th><th></th></tr></thead>
                        <tbody className="divide-y divide-gray-100">{sessions.map((s) => <SessionRow key={s.id} s={s} />)}</tbody>
                    </table>
                </div>
            </Card>
            {plan && (
                <Card title="Who uploads which semester (final-year class of the current session)" className="mt-4" bodyClass="p-0">
                    <table className="table-std">
                        <thead><tr><th>Order</th><th>Session</th><th>Level and semester</th><th>Entered by</th></tr></thead>
                        <tbody className="divide-y divide-gray-100">{plan.map((p) => <tr key={p.order}><td>{p.order}</td><td>{p.session}</td><td>{levelLabel(p.level)}, {semLabel(p.semester)}</td><td><span className={`rounded px-2 py-0.5 text-xs font-semibold ${p.by === 'College' ? 'bg-blue-50 text-blue-700' : 'bg-brand-100 text-brand-800'}`}>{p.by}</span></td></tr>)}</tbody>
                    </table>
                </Card>
            )}
            <FormModal show={open} onClose={() => setOpen(false)} title="New session" maxWidth="md"
                footer={<><button className="btn-secondary" onClick={() => setOpen(false)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={() => { form.transform((d) => ({ ...d, intakes: d.intakes.map((x) => ({ ...x, curriculum_id: x.curriculum_id || null })) })); form.post(route('admin.sessions.store'), { onSuccess: () => setOpen(false) }); }}>Create</button></>}>
                <div className="space-y-4">
                    <Field label="Start year" error={form.errors.start_year} hint={`Creates ${form.data.start_year}/${Number(form.data.start_year) + 1}`}><Input type="number" value={form.data.start_year} onChange={(e) => form.setData('start_year', e.target.value)} /></Field>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={form.data.copy_setup} onChange={(e) => form.setData('copy_setup', e.target.checked)} /> Copy the grading scale and signatories from the previous session</label>
                    {intakeOptions.length > 0 && (
                        <div className="rounded-lg border p-3">
                            <div className="mb-1 text-sm font-semibold">Map the new intake to a curriculum</div>
                            <p className="mb-3 text-xs text-gray-500">Students who enter in {form.data.start_year}/{Number(form.data.start_year) + 1} follow this curriculum for all four semesters. The default is the curriculum of the previous intake. Leave a programme unmapped to decide later: colleges cannot register new students there until it is mapped.</p>
                            <div className="space-y-2">
                                {intakeOptions.map((p, i) => (
                                    <div key={p.id} className="flex items-center gap-3">
                                        <div className="w-16 font-mono text-xs font-semibold" title={p.name}>{p.code}</div>
                                        <select className="input" value={form.data.intakes[i]?.curriculum_id || ''} onChange={(e) => setIntake(i, e.target.value ? Number(e.target.value) : '')}>
                                            <option value="">Not mapped yet</option>
                                            {p.curricula.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                        </select>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </FormModal>
        </AppLayout>
    );
}
