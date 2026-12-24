import { router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { ArrowDownTrayIcon, ArrowUpTrayIcon, CheckCircleIcon, KeyIcon } from '@heroicons/react/24/outline';
import { FormModal, Notice, ProgressBar, toast } from '@/Components/UI';
import { confirmPassword } from '@/passwordConfirm';

const ACTION = {
    create: ['Create', 'bg-green-100 text-green-800'],
    update: ['Update', 'bg-blue-100 text-blue-800'],
    skip: ['No change', 'bg-gray-100 text-gray-600'],
    error: ['Error – skipped', 'bg-red-100 text-red-800'],
};

/** The "Download template" link and "Upload Excel" button shown next to an "Add" button. */
export function ImportButtons({ type, params = {}, title, onUpload, filled = false, currentLabel = 'Download current list', templateLabel = 'Download template', disabled = false }) {
    const off = disabled ? 'pointer-events-none opacity-50' : '';
    return (
        <>
            <a className={`btn-secondary ${off}`} href={disabled ? '#' : route('imports.template', { type, ...params })} title={`Excel template for ${title}`}><ArrowDownTrayIcon className="h-4 w-4" /> {templateLabel}</a>
            {filled && <a className={`btn-secondary ${off}`} href={disabled ? '#' : route('imports.template', { type, ...params, filled: 1 })}><ArrowDownTrayIcon className="h-4 w-4" /> {currentLabel}</a>}
            <button type="button" className="btn-secondary" disabled={disabled} onClick={onUpload}><ArrowUpTrayIcon className="h-4 w-4" /> Upload Excel</button>
        </>
    );
}

/**
 * Upload → preview → save, for any import type. Nothing is saved until "Save" is pressed.
 * `options` renders extra choices sent with the upload (e.g. "Remove courses not in this file").
 */
export default function ImportModal({ show, onClose, type, title, params = {}, steps, options, optionValues = {}, filled = false, reload }) {
    const [file, setFile] = useState(null);
    const [progress, setProgress] = useState(0);
    const [busy, setBusy] = useState(false);
    const [preview, setPreview] = useState(null);
    const [done, setDone] = useState(null);
    const [error, setError] = useState(null);
    const [filter, setFilter] = useState('all');

    const reset = () => { setFile(null); setPreview(null); setDone(null); setProgress(0); setError(null); setFilter('all'); };
    const close = () => {
        if (preview && !done) axios.post(route('imports.discard', preview.batch_id)).catch(() => {});
        onClose();
        reset();
    };

    async function upload() {
        const fd = new FormData();
        fd.append('file', file);
        Object.entries({ ...params, ...optionValues }).forEach(([k, v]) => { if (v !== null && v !== undefined && v !== '') fd.append(k, typeof v === 'boolean' ? (v ? 1 : 0) : v); });
        setBusy(true); setError(null); setProgress(0);
        try {
            const { data } = await axios.post(route('imports.preview', { type }), fd, { onUploadProgress: (e) => setProgress(Math.round((e.loaded * 100) / (e.total || 1))) });
            setPreview(data);
        } catch (e) {
            setError(e.response?.data?.errors?.file?.[0] || e.response?.data?.message || 'Upload failed.');
        }
        setBusy(false);
    }

    async function save() {
        setBusy(true);
        try {
            const { data } = await axios.post(route('imports.commit', preview.batch_id));
            setDone(data);
            toast(data.message);
            router.reload(reload ? { only: reload } : {});
        } catch (e) {
            if (e.response?.status === 423) {
                // Same as the single form: confirm the password, then save.
                try { await confirmPassword(); setBusy(false); return save(); } catch { /* cancelled */ }
            } else {
                toast(e.response?.data?.message || 'Could not save.', 'error');
            }
        }
        setBusy(false);
    }

    const c = preview?.counts || {};
    const toSave = (c.create || 0) + (c.update || 0);
    const removals = preview?.extras?.removals || [];
    const removable = removals.filter((r) => !r.blocked).length;
    const rows = (preview?.rows || []).filter((r) => filter === 'all' || r.action === filter);

    return (
        <FormModal show={show} onClose={close} title={`${title}: import from Excel`} maxWidth="5xl"
            footer={<>
                <button className="btn-secondary" onClick={close}>{done ? 'Close' : 'Cancel'}</button>
                {preview && !done && <button className="btn-secondary" disabled={busy} onClick={() => { axios.post(route('imports.discard', preview.batch_id)).catch(() => {}); reset(); }}>Upload another file</button>}
                {preview && !done && <button className="btn-primary" disabled={busy || (preview.all_or_nothing && c.error > 0) || (!toSave && !removable && !(preview.extras?.removed_grades?.length))} onClick={save}>{busy ? 'Saving…' : `Save${toSave ? ` ${toSave} row${toSave === 1 ? '' : 's'}` : ''}`}</button>}
            </>}>
            {done ? (
                <div className="space-y-4">
                    <Notice tone="success">{done.message}</Notice>
                    {done.logins?.length > 0 && (
                        <div className="rounded-lg border border-amber-300 bg-amber-50 p-4">
                            <p className="flex items-center gap-2 font-semibold text-amber-900"><KeyIcon className="h-5 w-5" /> New logins: shown only now</p>
                            <p className="mt-1 text-sm text-amber-900">Write them down or download them now. The passwords are not stored anywhere; each person must change theirs at first login.</p>
                            <div className="mt-3 max-h-64 overflow-y-auto rounded border bg-white">
                                <table className="table-std"><thead><tr><th>Name</th><th>Email</th><th>Temporary password</th><th>For</th></tr></thead>
                                    <tbody>{done.logins.map((l) => <tr key={l.email}><td>{l.name}</td><td>{l.email}</td><td className="font-mono">{l.password}</td><td>{l.for}</td></tr>)}</tbody></table>
                            </div>
                            {done.logins_url && <a className="btn-primary mt-3" href={done.logins_url} onClick={() => setTimeout(() => setDone((d) => ({ ...d, logins_url: null })), 500)}><ArrowDownTrayIcon className="h-4 w-4" /> Download logins (.xlsx)</a>}
                            {!done.logins_url && <p className="mt-3 text-xs text-amber-900">The download link was used. It works once and expires after {done.logins_minutes} minutes.</p>}
                            {done.logins_url && <p className="mt-2 text-xs text-amber-900">The download works once and expires after {done.logins_minutes} minutes.</p>}
                        </div>
                    )}
                </div>
            ) : !preview ? (
                <div className="space-y-4">
                    <ol className="list-decimal space-y-1 pl-5 text-sm text-gray-600">
                        {(steps || ['Download the template' + (filled ? ' (or the current list, to edit it)' : '') + '.', 'Fill one record per row in Excel and save the file.', 'Upload it. You will see what will be created, updated or skipped before anything is saved.']).map((s, i) => <li key={i}>{s}</li>)}
                    </ol>
                    <div className="flex flex-wrap gap-2">
                        <a className="btn-secondary" href={route('imports.template', { type, ...params })}><ArrowDownTrayIcon className="h-4 w-4" /> Download template</a>
                        {filled && <a className="btn-secondary" href={route('imports.template', { type, ...params, filled: 1 })}><ArrowDownTrayIcon className="h-4 w-4" /> Download current list</a>}
                    </div>
                    {options}
                    <div>
                        <input type="file" accept=".xlsx,.xls,.csv" className="block text-sm" onChange={(e) => { setFile(e.target.files[0]); setError(null); }} />
                        <p className="mt-1 text-xs text-gray-500">.xlsx, .xls or .csv, up to 10 MB.</p>
                    </div>
                    {busy && <ProgressBar value={progress} />}
                    {error && <Notice tone="danger">{error}</Notice>}
                    <button className="btn-primary" disabled={!file || busy} onClick={upload}><ArrowUpTrayIcon className="h-4 w-4" /> {busy ? 'Checking…' : 'Upload and check'}</button>
                </div>
            ) : (
                <div className="space-y-3">
                    <div className="flex flex-wrap gap-2 text-sm">
                        {[['all', `All ${preview.rows.length}`], ['create', `${c.create} to create`], ['update', `${c.update} to update`], ['skip', `${c.skip} unchanged`], ['error', `${c.error} with errors`]].map(([k, label]) => (
                            <button key={k} type="button" onClick={() => setFilter(k)} className={`rounded-full border px-3 py-1 ${filter === k ? 'border-brand-600 bg-brand-50 font-semibold text-brand-800' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{label}</button>
                        ))}
                    </div>
                    {preview.extras?.scale_error && <Notice tone="danger">The scale cannot be saved: {preview.extras.scale_error}</Notice>}
                    {c.error > 0 && preview.all_or_nothing && <Notice tone="danger">{c.error} row{c.error === 1 ? ' has' : 's have'} errors. Nothing can be saved until every row is correct: fix the file and upload it again.</Notice>}
                    {c.error > 0 && !preview.extras?.scale_error && !preview.all_or_nothing && <Notice tone="warning">{c.error} row{c.error === 1 ? ' has' : 's have'} errors and will be skipped. Fix {c.error === 1 ? 'it' : 'them'} in the file and upload again, or save the other rows now.</Notice>}
                    {!toSave && !c.error && !removable && <Notice tone="info">Everything in this file is already saved. There is nothing to change.</Notice>}
                    {preview.needs_password && toSave > 0 && <p className="text-xs text-gray-500">Saving asks for your password, as the single form does.</p>}
                    {preview.extras?.removed_grades?.length > 0 && <Notice tone="warning">These grades are not in the file and will be removed: {preview.extras.removed_grades.join(', ')}.</Notice>}
                    {removals.length > 0 && (
                        <div className="rounded border border-amber-200 bg-amber-50 p-3 text-sm">
                            <p className="font-semibold text-amber-900">Courses not in this file</p>
                            <ul className="mt-1 space-y-0.5">{removals.map((r) => <li key={r.code} className={r.blocked ? 'text-gray-600' : 'text-red-800'}>{r.code} {r.title}: {r.blocked ? r.blocked : 'will be removed'}</li>)}</ul>
                        </div>
                    )}
                    <div className="max-h-[50vh] overflow-y-auto rounded border">
                        <table className="table-std">
                            <thead className="sticky top-0 bg-white"><tr><th className="w-14">Row</th><th>Record</th><th className="w-32">Will</th><th>Details</th></tr></thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.line} className={r.action === 'error' ? 'bg-red-50/50' : ''}>
                                        <td className="text-gray-500">{r.line}</td>
                                        <td className="font-medium">{r.label}</td>
                                        <td><span className={`whitespace-nowrap rounded px-2 py-0.5 text-xs font-semibold ${ACTION[r.action][1]}`}>{ACTION[r.action][0]}</span></td>
                                        <td className="text-sm">
                                            {r.message && <div className={r.action === 'error' ? 'text-red-700' : 'text-gray-500'}>{r.message}</div>}
                                            {r.changes?.map((ch) => <div key={ch.field}><span className="text-gray-500">{ch.field}:</span> <span className="text-gray-400 line-through">{ch.old || '—'}</span> → <span className="font-medium">{ch.new || '—'}</span></div>)}
                                            {r.warnings?.map((w, i) => <div key={i} className="text-amber-700">⚠ {w}</div>)}
                                        </td>
                                    </tr>
                                ))}
                                {!rows.length && <tr><td colSpan={4} className="py-6 text-center text-gray-500"><CheckCircleIcon className="mx-auto h-6 w-6" />No rows here.</td></tr>}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}
        </FormModal>
    );
}
