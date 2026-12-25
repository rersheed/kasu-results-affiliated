import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PlusIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import { Card, Field, FormModal, Input, PageHeader, StatusBadge } from '@/Components/UI';

export default function Profile({ school, users }) {
    const [importing, setImporting] = useState(false);
    const form = useForm({ address: school.address || '', lga: school.lga || '', state: school.state || '', email: school.email || '', phone: school.phone || '', head_name: school.head_name || '', contact_person: school.contact_person || '', logo: null });
    const [add, setAdd] = useState(false);
    const uf = useForm({ name: '', email: '', phone: '' });
    const set = (k) => (e) => form.setData(k, e.target.value);
    return (
        <AppLayout title="College profile">
            <Head title="College profile" />
            <PageHeader title={school.name} subtitle={`Code ${school.code} · Programmes: ${school.programmes.map((p) => p.code).join(', ')}`} actions={<button className="btn-primary" disabled={form.processing} onClick={() => form.post(route('school.profile.update'), { forceFormData: true, preserveScroll: true })}>Save profile</button>} />
            <div className="grid gap-4 xl:grid-cols-3">
                <Card title="College details" className="xl:col-span-2">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="flex items-center gap-4 sm:col-span-2">
                            <img src={school.logo_url || '/images/kasu-logo.png'} className="h-16 w-16 rounded-full border bg-white object-contain p-1" alt="" />
                            <Field label="College logo" error={form.errors.logo}><input type="file" accept="image/*" className="text-sm" onChange={(e) => form.setData('logo', e.target.files[0])} /></Field>
                        </div>
                        <Field label="Address" error={form.errors.address} className="sm:col-span-2"><Input value={form.data.address} onChange={set('address')} /></Field>
                        <Field label="LGA" error={form.errors.lga}><Input value={form.data.lga} onChange={set('lga')} /></Field>
                        <Field label="State" error={form.errors.state}><Input value={form.data.state} onChange={set('state')} /></Field>
                        <Field label="Email" error={form.errors.email}><Input type="email" value={form.data.email} onChange={set('email')} /></Field>
                        <Field label="Phone" error={form.errors.phone}><Input value={form.data.phone} onChange={set('phone')} /></Field>
                        <Field label="Head of college" error={form.errors.head_name}><Input value={form.data.head_name} onChange={set('head_name')} /></Field>
                        <Field label="Contact person" error={form.errors.contact_person}><Input value={form.data.contact_person} onChange={set('contact_person')} /></Field>
                    </div>
                    <p className="mt-4 text-xs text-gray-500">The college name, code and programmes are set by KASU. Contact the Institute to change them.</p>
                </Card>
                <Card title="College users" bodyClass="p-0" actions={school.allow_extra_users && <div className="flex flex-wrap gap-2"><ImportButtons type="school-users" title="college users" onUpload={() => setImporting(true)} /><button className="btn-secondary btn-sm" onClick={() => setAdd(true)}><PlusIcon className="h-4 w-4" /> Add user</button></div>}>
                    <ul className="divide-y divide-gray-100">
                        {users.map((u) => (
                            <li key={u.id} className="flex items-center justify-between px-5 py-3">
                                <div><div className="text-sm font-semibold">{u.name}</div><div className="text-xs text-gray-500">{u.email}</div></div>
                                <div className="flex items-center gap-2"><StatusBadge status={u.is_active ? 'active' : 'suspended'} />
                                    <button className="text-xs font-semibold text-brand-700 hover:underline" onClick={() => router.post(route('school.users.toggle', u.id), {}, { preserveScroll: true })}>{u.is_active ? 'Deactivate' : 'Activate'}</button></div>
                            </li>
                        ))}
                    </ul>
                </Card>
            </div>
            <FormModal show={add} onClose={() => setAdd(false)} title="Add college user" maxWidth="md"
                footer={<><button className="btn-secondary" onClick={() => setAdd(false)}>Cancel</button><button className="btn-primary" disabled={uf.processing} onClick={() => uf.post(route('school.users.store'), { onSuccess: () => { setAdd(false); uf.reset(); } })}>Add</button></>}>
                <div className="space-y-4">
                    <Field label="Name" error={uf.errors.name}><Input value={uf.data.name} onChange={(e) => uf.setData('name', e.target.value)} /></Field>
                    <Field label="Email" error={uf.errors.email}><Input type="email" value={uf.data.email} onChange={(e) => uf.setData('email', e.target.value)} /></Field>
                    <Field label="Phone" error={uf.errors.phone}><Input value={uf.data.phone} onChange={(e) => uf.setData('phone', e.target.value)} /></Field>
                </div>
            </FormModal>
            {school.allow_extra_users && <ImportModal show={importing} onClose={() => setImporting(false)} type="school-users" title="College users" filled reload={['users']} />}
        </AppLayout>
    );
}
