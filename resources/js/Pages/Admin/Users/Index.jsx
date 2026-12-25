import { Head, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon, TrashIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, ConfirmModal, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';

const blank = { name: '', email: '', role: 'kasu_officer', school_id: '', phone: '', is_active: true, can_manage_curriculum: false, assignments: [] };

export default function Users({ users, roles, schools, courses, filters }) {
    const [importing, setImporting] = useState(false);
    const [editing, setEditing] = useState(null);
    const [reset, setReset] = useState(null);
    const [reset2fa, setReset2fa] = useState(null);
    const { auth } = usePage().props;
    const form = useForm(blank);
    const open = (u) => { form.clearErrors(); form.setData(u ? { ...blank, ...u, school_id: u.school_id || '', assignments: u.assignments.map((a) => ({ school_id: a.school_id || '', course_id: a.course_id || '' })) } : blank); setEditing(u || 'new'); };
    const submit = () => { const o = { preserveScroll: true, onSuccess: () => setEditing(null) }; editing === 'new' ? form.post(route('admin.users.store'), o) : form.put(route('admin.users.update', editing.id), o); };
    const setA = (i, k, v) => { const x = [...form.data.assignments]; x[i] = { ...x[i], [k]: v }; form.setData('assignments', x); };
    return (
        <AppLayout title="Users & roles">
            <Head title="Users" />
            <PageHeader title="Users and roles" subtitle="KASU staff accounts and their duties. Result officers can be limited to some colleges or courses."
                actions={<>
                    <select className="input w-52" value={filters.role || ''} onChange={(e) => router.get(route('admin.users.index'), { role: e.target.value })}><option value="">All roles</option>{Object.entries(roles).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select>
                    <ImportButtons type="staff" title="KASU staff users" filled onUpload={() => setImporting(true)} />
                    <button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add user</button>
                </>} />
            <Card bodyClass="p-0">
                <table className="table-std">
                    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>College / duties</th><th>Status</th><th></th></tr></thead>
                    <tbody className="divide-y divide-gray-100">
                        {users.map((u) => (
                            <tr key={u.id}>
                                <td className="font-semibold">{u.name}</td><td className="text-xs">{u.email}</td><td>{roles[u.role]}</td>
                                <td className="text-xs text-gray-600">{u.school ? u.school.name : u.role === 'kasu_officer' ? (u.assignments.length ? `${u.assignments.length} assignment(s)` : 'All colleges and courses') : '—'}{u.role === 'kasu_officer' && u.can_manage_curriculum && <span className="ml-2 rounded bg-brand-50 px-1.5 py-0.5 text-[10px] font-semibold text-brand-700">MANAGES CURRICULUM</span>}</td>
                                <td>
                                    <StatusBadge status={u.is_active ? 'active' : 'suspended'} />
                                    <div className="mt-1 flex flex-wrap gap-1 text-[10px] font-semibold">
                                        {u.two_factor_confirmed_at
                                            ? <span className="rounded bg-brand-50 px-1.5 py-0.5 text-brand-700">2-STEP ON</span>
                                            : (u.role === 'super_admin' || u.role === 'kasu_admin') && <span className="rounded bg-amber-50 px-1.5 py-0.5 text-amber-700">2-STEP AT NEXT LOGIN</span>}
                                        {u.locked_until && new Date(u.locked_until) > new Date() && <span className="rounded bg-red-50 px-1.5 py-0.5 text-red-700">LOCKED</span>}
                                    </div>
                                </td>
                                <td className="whitespace-nowrap text-right">
                                    <button className="btn-secondary btn-sm" onClick={() => open(u)}>Edit</button>{' '}
                                    <button className="btn-secondary btn-sm" onClick={() => setReset(u)}>Reset password</button>
                                    {u.two_factor_confirmed_at && u.id !== auth.user.id && <>{' '}<button className="btn-secondary btn-sm" onClick={() => setReset2fa(u)}>Reset 2-step</button></>}
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </Card>
            <FormModal show={!!editing} onClose={() => setEditing(null)} title={editing === 'new' ? 'Add user' : `Edit ${editing?.name || ''}`} maxWidth="2xl"
                footer={<><button className="btn-secondary" onClick={() => setEditing(null)}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={submit}>Save</button></>}>
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Name" error={form.errors.name}><Input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} /></Field>
                    <Field label="Email" error={form.errors.email}><Input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} /></Field>
                    <Field label="Role" error={form.errors.role}><select className="input" value={form.data.role} onChange={(e) => form.setData('role', e.target.value)}>{Object.entries(roles).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></Field>
                    {['school_admin', 'school_officer'].includes(form.data.role) ? (
                        <Field label="College" error={form.errors.school_id}><select className="input" value={form.data.school_id} onChange={(e) => form.setData('school_id', e.target.value)}><option value="">Choose…</option>{schools.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></Field>
                    ) : <Field label="Phone"><Input value={form.data.phone || ''} onChange={(e) => form.setData('phone', e.target.value)} /></Field>}
                    <label className="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" className="rounded text-brand-600" checked={!!form.data.is_active} onChange={(e) => form.setData('is_active', e.target.checked)} /> Account active</label>
                    {form.data.role === 'kasu_officer' && (
                        <label className="flex items-start gap-2 text-sm sm:col-span-2"><input type="checkbox" className="mt-0.5 rounded text-brand-600" checked={!!form.data.can_manage_curriculum} onChange={(e) => form.setData('can_manage_curriculum', e.target.checked)} /> <span><b>Manage curriculum</b>: create, copy, edit, activate and retire curricula, map intakes, and change a student's curriculum. KASU admins can always do this.</span></label>
                    )}
                    {form.data.role === 'kasu_officer' && (
                        <div className="rounded-lg border p-3 sm:col-span-2">
                            <div className="mb-2 flex items-center justify-between"><div className="text-sm font-semibold">Duties <span className="font-normal text-gray-500">(empty = all colleges and courses)</span></div>
                                <button className="btn-secondary btn-sm" onClick={() => form.setData('assignments', [...form.data.assignments, { school_id: '', course_id: '' }])}><PlusIcon className="h-4 w-4" /> Duty</button></div>
                            {form.data.assignments.map((a, i) => (
                                <div key={i} className="mb-2 flex gap-2">
                                    <select className="input" value={a.school_id} onChange={(e) => setA(i, 'school_id', e.target.value)}><option value="">Any college</option>{schools.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
                                    <select className="input" value={a.course_id} onChange={(e) => setA(i, 'course_id', e.target.value)}><option value="">Any course</option>{courses.map((c) => <option key={c.id} value={c.id}>{c.curriculum?.name} · {c.code} — {c.title}</option>)}</select>
                                    <button className="rounded p-2 text-gray-400 hover:text-red-600" onClick={() => form.setData('assignments', form.data.assignments.filter((_, j) => j !== i))}><TrashIcon className="h-4 w-4" /></button>
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </FormModal>
            <ConfirmModal show={!!reset} onClose={() => setReset(null)} title="Reset password?" confirmLabel="Reset" onConfirm={() => router.post(route('admin.users.reset', reset.id), {}, { onFinish: () => setReset(null) })}>A temporary password will be shown once for {reset?.email}. They are signed out everywhere.</ConfirmModal>
            <ConfirmModal show={!!reset2fa} onClose={() => setReset2fa(null)} title="Reset two-step login?" confirmLabel="Reset" tone="danger" onConfirm={() => router.post(route('admin.users.reset-2fa', reset2fa.id), {}, { onFinish: () => setReset2fa(null) })}>
                Use this when {reset2fa?.name} has lost their phone. Their authenticator and recovery codes stop working and they are signed out. {reset2fa && (reset2fa.role === 'super_admin' || reset2fa.role === 'kasu_admin') ? 'They must set up two-step login again at their next login.' : ''}
            </ConfirmModal>
            <ImportModal show={importing} onClose={() => setImporting(false)} type="staff" title="KASU staff users" filled reload={['users']} />
        </AppLayout>
    );
}
