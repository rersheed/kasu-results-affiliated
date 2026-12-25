import { Head, router, useForm } from '@inertiajs/react';
import axios from 'axios';
import { useEffect, useRef, useState } from 'react';
import { ArrowDownTrayIcon, ArrowDownIcon, ArrowUpIcon, CheckCircleIcon, ChevronDownIcon, Cog6ToothIcon, PencilSquareIcon, PlayCircleIcon, PlusIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Empty, Field, FormModal, Input, PageHeader } from '@/Components/UI';

/* ---------- YouTube IFrame API: loaded once, only on this page ---------- */

let apiPromise = null;
function loadYouTube() {
    if (window.YT?.Player) return Promise.resolve(window.YT);
    if (!apiPromise) {
        apiPromise = new Promise((resolve) => {
            const previous = window.onYouTubeIframeAPIReady;
            window.onYouTubeIframeAPIReady = () => { previous?.(); resolve(window.YT); };
            const s = document.createElement('script');
            s.src = 'https://www.youtube.com/iframe_api';
            s.async = true;
            const nonce = document.querySelector('script[nonce]')?.nonce;
            if (nonce) s.nonce = nonce;
            document.head.appendChild(s);
        });
    }
    return apiPromise;
}

/** Progress is sent at most once every 15 seconds while playing, plus on play, pause and end. */
const PROGRESS_EVERY_MS = 15000;

function Player({ video, onCompleted }) {
    const wrap = useRef(null);
    useEffect(() => {
        let player = null;
        let timer = null;
        let previous = -1;
        let cancelled = false;
        const holder = document.createElement('div');
        wrap.current.appendChild(holder);
        const send = (event) => {
            if (!player?.getCurrentTime) return;
            axios.post(route('help.event', video.id), { event, position: player.getCurrentTime() || 0, duration: player.getDuration() || 0 })
                .then(({ data }) => { if (data.completed) onCompleted(); })
                .catch(() => {});
        };
        loadYouTube().then((YT) => {
            if (cancelled) return;
            player = new YT.Player(holder, {
                host: 'https://www.youtube-nocookie.com',
                videoId: video.youtube_id,
                width: '100%',
                height: '100%',
                playerVars: { rel: 0, modestbranding: 1, playsinline: 1, origin: window.location.origin },
                events: {
                    onStateChange: (e) => {
                        const S = YT.PlayerState;
                        if (e.data === S.PLAYING) {
                            // A new play when starting or after the end, not when resuming or seeking.
                            if (previous !== S.PAUSED && previous !== S.PLAYING) send('play');
                            clearInterval(timer);
                            timer = setInterval(() => send('progress'), PROGRESS_EVERY_MS);
                        } else if (e.data === S.PAUSED) {
                            clearInterval(timer);
                            send('pause');
                        } else if (e.data === S.ENDED) {
                            clearInterval(timer);
                            send('end');
                        }
                        if (e.data !== S.BUFFERING) previous = e.data;
                    },
                },
            });
        });
        return () => {
            cancelled = true;
            clearInterval(timer);
            try { player?.destroy?.(); } catch { /* already gone */ }
            holder.remove();
        };
    }, [video.id, video.youtube_id]);

    return <div ref={wrap} className="relative aspect-video w-full overflow-hidden rounded-lg bg-black [&>div]:absolute [&>div]:inset-0 [&>iframe]:absolute [&>iframe]:inset-0 [&>iframe]:h-full [&>iframe]:w-full" />;
}

const AUDIENCE_BADGE = { kasu: 'KASU staff', school: 'College admins', all: 'Everyone' };

function VideoCard({ video, isSuper }) {
    const [watched, setWatched] = useState(video.watched);
    return (
        <div className="card overflow-hidden">
            {video.youtube_id ? <Player video={video} onCompleted={() => setWatched(true)} /> : (
                <div className="flex aspect-video w-full flex-col items-center justify-center bg-brand-50 text-brand-700">
                    <PlayCircleIcon className="h-12 w-12 opacity-60" />
                    <p className="mt-2 text-sm font-semibold">Video coming soon</p>
                </div>
            )}
            <div className="p-4">
                <div className="flex items-start justify-between gap-3">
                    <h3 className="font-semibold text-gray-900">{video.title}</h3>
                    {watched && <span className="inline-flex flex-none items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 text-xs font-semibold text-green-700 ring-1 ring-green-200"><CheckCircleIcon className="h-4 w-4" /> Watched</span>}
                </div>
                <div className="mt-1 flex flex-wrap gap-2 text-xs text-gray-500">
                    {video.duration && <span>{video.duration}</span>}
                    {isSuper && <span className="rounded bg-gray-100 px-1.5">{AUDIENCE_BADGE[video.audience]}</span>}
                </div>
                {video.description && <p className="mt-2 whitespace-pre-line text-sm text-gray-600">{video.description}</p>}
            </div>
        </div>
    );
}

/* ---------- Super admin: manage lists ---------- */

function move(list, i, dir) {
    const next = [...list];
    const j = i + dir;
    if (j < 0 || j >= next.length) return list;
    [next[i], next[j]] = [next[j], next[i]];
    return next;
}

function ManageVideos({ show, onClose, videos, audiences }) {
    const [editing, setEditing] = useState(null);
    const form = useForm({ title: '', description: '', audience: 'all', url: '', duration: '', active: true });
    const open = (v) => {
        form.clearErrors();
        form.setData(v ? { title: v.title, description: v.description || '', audience: v.audience, url: v.youtube_id ? `https://youtu.be/${v.youtube_id}` : '', duration: v.duration || '', active: v.active } : { title: '', description: '', audience: 'all', url: '', duration: '', active: true });
        setEditing(v || 'new');
    };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setEditing(null) };
        editing === 'new' ? form.post(route('help.videos.store'), opts) : form.put(route('help.videos.update', editing.id), opts);
    };
    const reorder = (i, dir) => router.post(route('help.videos.reorder'), { ids: move(videos, i, dir).map((v) => v.id) }, { preserveScroll: true, preserveState: true });
    const toggle = (v) => router.put(route('help.videos.update', v.id), { title: v.title, description: v.description, audience: v.audience, url: v.youtube_id ? `https://youtu.be/${v.youtube_id}` : '', duration: v.duration, active: !v.active }, { preserveScroll: true, preserveState: true });
    return (
        <FormModal show={show} onClose={() => { setEditing(null); onClose(); }} title="Manage videos" maxWidth="4xl"
            footer={editing ? <><button className="btn-secondary" onClick={() => setEditing(null)}>Back to list</button><button className="btn-primary" disabled={form.processing} onClick={save}>Save video</button></> : <><button className="btn-secondary" onClick={onClose}>Close</button><button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add video</button></>}>
            {editing ? (
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label="Title" error={form.errors.title} className="sm:col-span-2"><Input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} /></Field>
                    <Field label="Description" error={form.errors.description} className="sm:col-span-2"><textarea className="input min-h-[90px]" value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} /></Field>
                    <Field label="YouTube link" error={form.errors.url} hint="youtu.be/…, youtube.com/watch?v=… or youtube.com/shorts/…. Leave empty for “Video coming soon”." className="sm:col-span-2"><Input value={form.data.url} placeholder="https://youtu.be/…" onChange={(e) => form.setData('url', e.target.value)} /></Field>
                    <Field label="Who sees it" error={form.errors.audience}><select className="input" value={form.data.audience} onChange={(e) => form.setData('audience', e.target.value)}>{Object.entries(audiences).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></Field>
                    <Field label="Duration" error={form.errors.duration} hint="As shown, e.g. 12 min"><Input value={form.data.duration} onChange={(e) => form.setData('duration', e.target.value)} /></Field>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={form.data.active} onChange={(e) => form.setData('active', e.target.checked)} /> Shown on the Help page</label>
                </div>
            ) : !videos.length ? <Empty title="No videos yet" /> : (
                <table className="table-std">
                    <thead><tr><th className="w-20">Order</th><th>Title</th><th>Who sees it</th><th>Video</th><th>Shown</th><th /></tr></thead>
                    <tbody>{videos.map((v, i) => (
                        <tr key={v.id} className={v.active ? '' : 'opacity-60'}>
                            <td><button className="p-1 text-gray-500 hover:text-gray-800 disabled:opacity-30" disabled={i === 0} onClick={() => reorder(i, -1)} aria-label="Move up"><ArrowUpIcon className="h-4 w-4" /></button><button className="p-1 text-gray-500 hover:text-gray-800 disabled:opacity-30" disabled={i === videos.length - 1} onClick={() => reorder(i, 1)} aria-label="Move down"><ArrowDownIcon className="h-4 w-4" /></button></td>
                            <td className="font-medium">{v.title}</td>
                            <td>{audiences[v.audience]}</td>
                            <td className="text-xs">{v.youtube_id ? <span className="font-mono">{v.youtube_id}</span> : <span className="text-gray-400">coming soon</span>}</td>
                            <td><button className={`rounded px-2 py-0.5 text-xs font-semibold ${v.active ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`} onClick={() => toggle(v)}>{v.active ? 'Shown' : 'Hidden'}</button></td>
                            <td className="text-right"><button className="btn-secondary btn-sm" onClick={() => open(v)}><PencilSquareIcon className="h-4 w-4" /> Edit</button></td>
                        </tr>
                    ))}</tbody>
                </table>
            )}
        </FormModal>
    );
}

function ManageFaqs({ show, onClose, faqs, audiences }) {
    const [editing, setEditing] = useState(null);
    const form = useForm({ question: '', answer: '', audience: 'all', active: true });
    const open = (f) => { form.clearErrors(); form.setData(f ? { question: f.question, answer: f.answer, audience: f.audience, active: f.active } : { question: '', answer: '', audience: 'all', active: true }); setEditing(f || 'new'); };
    const save = () => {
        const opts = { preserveScroll: true, onSuccess: () => setEditing(null) };
        editing === 'new' ? form.post(route('help.faqs.store'), opts) : form.put(route('help.faqs.update', editing.id), opts);
    };
    const reorder = (i, dir) => router.post(route('help.faqs.reorder'), { ids: move(faqs, i, dir).map((f) => f.id) }, { preserveScroll: true, preserveState: true });
    const toggle = (f) => router.put(route('help.faqs.update', f.id), { question: f.question, answer: f.answer, audience: f.audience, active: !f.active }, { preserveScroll: true, preserveState: true });
    return (
        <FormModal show={show} onClose={() => { setEditing(null); onClose(); }} title="Manage FAQ" maxWidth="4xl"
            footer={editing ? <><button className="btn-secondary" onClick={() => setEditing(null)}>Back to list</button><button className="btn-primary" disabled={form.processing} onClick={save}>Save question</button></> : <><button className="btn-secondary" onClick={onClose}>Close</button><button className="btn-primary" onClick={() => open(null)}><PlusIcon className="h-4 w-4" /> Add question</button></>}>
            {editing ? (
                <div className="grid gap-4">
                    <Field label="Question" error={form.errors.question}><Input value={form.data.question} onChange={(e) => form.setData('question', e.target.value)} /></Field>
                    <Field label="Answer" error={form.errors.answer}><textarea className="input min-h-[140px]" value={form.data.answer} onChange={(e) => form.setData('answer', e.target.value)} /></Field>
                    <div className="flex flex-wrap items-end gap-4">
                        <Field label="Who sees it" error={form.errors.audience}><select className="input" value={form.data.audience} onChange={(e) => form.setData('audience', e.target.value)}>{Object.entries(audiences).map(([k, v]) => <option key={k} value={k}>{v}</option>)}</select></Field>
                        <label className="flex items-center gap-2 pb-2 text-sm"><input type="checkbox" className="rounded text-brand-600" checked={form.data.active} onChange={(e) => form.setData('active', e.target.checked)} /> Shown on the Help page</label>
                    </div>
                </div>
            ) : (
                <table className="table-std">
                    <thead><tr><th className="w-20">Order</th><th>Question</th><th>Who sees it</th><th>Shown</th><th /></tr></thead>
                    <tbody>{faqs.map((f, i) => (
                        <tr key={f.id} className={f.active ? '' : 'opacity-60'}>
                            <td><button className="p-1 text-gray-500 hover:text-gray-800 disabled:opacity-30" disabled={i === 0} onClick={() => reorder(i, -1)} aria-label="Move up"><ArrowUpIcon className="h-4 w-4" /></button><button className="p-1 text-gray-500 hover:text-gray-800 disabled:opacity-30" disabled={i === faqs.length - 1} onClick={() => reorder(i, 1)} aria-label="Move down"><ArrowDownIcon className="h-4 w-4" /></button></td>
                            <td className="font-medium">{f.question}</td>
                            <td>{audiences[f.audience]}</td>
                            <td><button className={`rounded px-2 py-0.5 text-xs font-semibold ${f.active ? 'bg-green-50 text-green-700' : 'bg-gray-100 text-gray-500'}`} onClick={() => toggle(f)}>{f.active ? 'Shown' : 'Hidden'}</button></td>
                            <td className="text-right"><button className="btn-secondary btn-sm" onClick={() => open(f)}><PencilSquareIcon className="h-4 w-4" /> Edit</button></td>
                        </tr>
                    ))}</tbody>
                </table>
            )}
        </FormModal>
    );
}

function ContactModal({ show, onClose, contact }) {
    const form = useForm({ contact: contact || '' });
    useEffect(() => { if (show) form.setData('contact', contact || ''); }, [show]);
    return (
        <FormModal show={show} onClose={onClose} title="Help contact" maxWidth="lg"
            footer={<><button className="btn-secondary" onClick={onClose}>Cancel</button><button className="btn-primary" disabled={form.processing} onClick={() => form.put(route('help.contact'), { preserveScroll: true, onSuccess: onClose })}>Save</button></>}>
            <Field label="For help contact:" error={form.errors.contact} hint="e.g. Institute of Education, results desk: 0803 000 0000, results@kasu.edu.ng"><Input value={form.data.contact} onChange={(e) => form.setData('contact', e.target.value)} /></Field>
        </FormModal>
    );
}

/* ---------- Super admin: viewing report ---------- */

function Report({ report }) {
    if (!report?.length) return <Card><Empty title="No videos yet" /></Card>;
    return (
        <div className="space-y-4">
            {report.map((v) => (
                <Card key={v.id} title={<span>{v.title} <span className="ml-2 text-xs font-normal text-gray-500">{v.audience}{!v.active && ' · hidden'}</span></span>}>
                    <div className="grid gap-3 sm:grid-cols-4">
                        {[['People in audience', v.audience_size], ['Played it', v.played], ['Completed (90%)', v.completed], ['Total plays', v.plays]].map(([l, n]) => (
                            <div key={l} className="rounded-lg bg-gray-50 p-3"><div className="text-xs text-gray-500">{l}</div><div className="text-2xl font-semibold text-gray-900">{n}</div></div>
                        ))}
                    </div>
                    <div className="mt-4 grid gap-4 lg:grid-cols-2">
                        <div>
                            <h4 className="mb-1 text-sm font-semibold text-gray-700">By role</h4>
                            {v.by_role.length ? (
                                <table className="table-std"><thead><tr><th>Role</th><th>Played</th><th>Completed</th><th>Plays</th></tr></thead>
                                    <tbody>{v.by_role.map((r) => <tr key={r.role}><td>{r.role}</td><td>{r.played}</td><td>{r.completed}</td><td>{r.plays}</td></tr>)}</tbody></table>
                            ) : <p className="text-sm text-gray-500">Nobody has played it yet.</p>}
                        </div>
                        {v.by_school.length > 0 && (
                            <div>
                                <h4 className="mb-1 text-sm font-semibold text-gray-700">By college</h4>
                                <table className="table-std"><thead><tr><th>College</th><th>Admins</th><th>Played</th><th>Completed</th><th>Plays</th></tr></thead>
                                    <tbody>{v.by_school.map((s) => <tr key={s.code}><td>{s.school}</td><td>{s.users}</td><td>{s.played}</td><td>{s.completed}</td><td>{s.plays}</td></tr>)}</tbody></table>
                            </div>
                        )}
                    </div>
                    <details className="mt-4">
                        <summary className="cursor-pointer text-sm font-semibold text-gray-700">Not watched yet ({v.not_watched.length})</summary>
                        {v.not_watched.length ? (
                            <table className="table-std mt-2"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>College</th></tr></thead>
                                <tbody>{v.not_watched.map((u) => <tr key={u.email}><td>{u.name}</td><td>{u.email}</td><td>{u.role}</td><td>{u.school || '—'}</td></tr>)}</tbody></table>
                        ) : <p className="mt-2 text-sm text-gray-500">Everyone in the audience has played it.</p>}
                    </details>
                </Card>
            ))}
        </div>
    );
}

/* ---------- Page ---------- */

export default function Help({ videos, faqs, contact, isSuper, tab, manage, report }) {
    const [modal, setModal] = useState(null);
    const tabs = isSuper && (
        <div className="mb-4 flex gap-1 border-b border-gray-200">
            {[['help', 'Videos and FAQ'], ['report', 'Viewing report']].map(([k, l]) => (
                <button key={k} onClick={() => router.get(route('help.index'), k === 'report' ? { tab: 'report' } : {}, { preserveScroll: true })}
                    className={`-mb-px border-b-2 px-4 py-2 text-sm font-semibold ${tab === k ? 'border-brand-600 text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{l}</button>
            ))}
        </div>
    );
    return (
        <AppLayout title="Help">
            <Head title="Help" />
            <PageHeader title="Help" subtitle="Short demo videos and answers to common questions."
                actions={isSuper && <>
                    {tab === 'report' && <a className="btn-secondary" href={route('help.report.export')}><ArrowDownTrayIcon className="h-4 w-4" /> Export to Excel</a>}
                    <button className="btn-secondary" onClick={() => setModal('videos')}><Cog6ToothIcon className="h-4 w-4" /> Manage videos</button>
                    <button className="btn-secondary" onClick={() => setModal('faqs')}><Cog6ToothIcon className="h-4 w-4" /> Manage FAQ</button>
                </>} />
            {tabs}
            {tab === 'report' ? <Report report={report} /> : (
                <>
                    {videos.length ? (
                        <div className="grid gap-4 lg:grid-cols-2">{videos.map((v) => <VideoCard key={v.id} video={v} isSuper={isSuper} />)}</div>
                    ) : <Card><Empty title="No videos yet" /></Card>}

                    <Card title="Frequently asked questions" className="mt-6" bodyClass="p-0">
                        {faqs.length ? (
                            <div className="divide-y divide-gray-100">
                                {faqs.map((f) => (
                                    <details key={f.id} className="group px-5 py-3">
                                        <summary className="flex cursor-pointer list-none items-center justify-between gap-3 font-medium text-gray-900">
                                            {f.question}<ChevronDownIcon className="h-4 w-4 flex-none text-gray-400 transition group-open:rotate-180" />
                                        </summary>
                                        <p className="mt-2 whitespace-pre-line text-sm text-gray-600">{f.answer}</p>
                                    </details>
                                ))}
                            </div>
                        ) : <div className="p-5"><Empty title="No questions yet" /></div>}
                    </Card>

                    <div className="mt-6 flex flex-wrap items-center gap-2 text-sm text-gray-700">
                        <span className="font-semibold">For help contact:</span>
                        <span>{contact || <span className="text-gray-400">not set yet</span>}</span>
                        {isSuper && <button className="btn-secondary btn-sm" onClick={() => setModal('contact')}><PencilSquareIcon className="h-4 w-4" /> Edit</button>}
                    </div>
                </>
            )}
            {isSuper && <>
                <ManageVideos show={modal === 'videos'} onClose={() => setModal(null)} videos={manage.videos} audiences={manage.audiences} />
                <ManageFaqs show={modal === 'faqs'} onClose={() => setModal(null)} faqs={manage.faqs} audiences={manage.audiences} />
                <ContactModal show={modal === 'contact'} onClose={() => setModal(null)} contact={contact} />
            </>}
        </AppLayout>
    );
}
