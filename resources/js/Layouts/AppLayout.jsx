import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import {
    EnvelopeIcon, AcademicCapIcon, ArrowRightOnRectangleIcon, Bars3Icon, BuildingLibraryIcon, CalendarDaysIcon, ChartBarIcon, CheckBadgeIcon,
    ClipboardDocumentListIcon, Cog6ToothIcon, DocumentArrowUpIcon, DocumentTextIcon, HomeIcon, IdentificationIcon, PencilSquareIcon,
    QueueListIcon, ScaleIcon, ShieldCheckIcon, Squares2X2Icon, TableCellsIcon, UserCircleIcon, UserGroupIcon, UsersIcon, XMarkIcon,
    ArrowsRightLeftIcon, BookOpenIcon, ClipboardDocumentCheckIcon, ArchiveBoxIcon, QuestionMarkCircleIcon, NoSymbolIcon,
} from '@heroicons/react/24/outline';
import Modal from '@/Components/Modal';
import axios from 'axios';
import { confirmPassword, needsConfirmation, onPasswordConfirmRequest, replay, takeLastVisit } from '@/passwordConfirm';

function navFor(user) {
    const groups = [{ label: null, items: [{ name: 'Dashboard', href: route('dashboard'), match: 'dashboard', icon: HomeIcon }] }];
    if (user.is_kasu_admin) {
        groups.push({
            label: 'Setup',
            items: [
                { name: 'Affiliated colleges', href: route('admin.schools.index'), match: 'admin.schools.*', icon: BuildingLibraryIcon },
                { name: 'Programmes', href: route('admin.programmes.index'), match: 'admin.programmes.*', icon: AcademicCapIcon },
                { name: 'Curricula', href: route('admin.curricula.index'), match: 'admin.curricula.*|curricula.show', icon: BookOpenIcon },
                { name: 'Intake mapping', href: route('admin.intakes.index'), match: 'admin.intakes.*', icon: ArrowsRightLeftIcon },
                { name: 'Sessions', href: route('admin.sessions.index'), match: 'admin.sessions.*', icon: CalendarDaysIcon },
                { name: 'Grading', href: route('admin.grading.index'), match: 'admin.grading.*', icon: ScaleIcon },
                { name: 'Signatories', href: route('admin.signatories.index'), match: 'admin.signatories.*', icon: PencilSquareIcon },
            ],
        });
    } else if (user.is_kasu) {
        // KASU officers: curricula are visible to all, editable with the manage_curriculum duty.
        groups.push({
            label: 'Setup',
            items: [
                { name: 'Curricula', href: route('admin.curricula.index'), match: 'admin.curricula.*|curricula.show', icon: BookOpenIcon },
                { name: 'Intake mapping', href: route('admin.intakes.index'), match: 'admin.intakes.*', icon: ArrowsRightLeftIcon },
            ],
        });
    }
    if (user.role === 'school_admin') {
        groups.push({
            label: 'My college',
            items: [
                { name: 'College profile', href: route('school.profile'), match: 'school.profile', icon: BuildingLibraryIcon },
                { name: 'Result officers', href: route('school.officers.index'), match: 'school.officers.*', icon: UsersIcon },
            ],
        });
    }
    // School result officers only enter scores and view results: no student registration or course registration.
    const studentItems = [{ name: 'Students', href: route('students.index'), match: 'students.index|students.show', icon: UserGroupIcon }];
    if (!user.is_school_officer) studentItems.push({ name: 'Course registration', href: route('students.electives'), match: 'students.electives', icon: QueueListIcon });
    if (user.letters_enabled) studentItems.push({ name: 'Letters', href: route('letters.index'), match: 'letters.*|admin.letters.*', icon: EnvelopeIcon });
    groups.push({ label: 'Students', items: studentItems });
    const score = [
        { name: 'By course', href: route('scores.course'), match: 'scores.course', icon: TableCellsIcon },
        { name: 'By student', href: route('scores.student'), match: 'scores.student', icon: IdentificationIcon },
        { name: 'Broadsheet grid', href: route('scores.broadsheet'), match: 'scores.broadsheet', icon: Squares2X2Icon },
        { name: 'Excel upload', href: route('scores.upload'), match: 'scores.upload', icon: DocumentArrowUpIcon },
    ];
    if (user.is_kasu) score.push({ name: 'Double entry', href: route('scores.double'), match: 'scores.double', icon: ArrowsRightLeftIcon });
    groups.push({ label: 'Score entry', items: score });
    const res = [
        { name: 'Approvals', href: route('approvals.index'), match: 'approvals.*', icon: ClipboardDocumentCheckIcon },
        { name: 'Results', href: route('results.index'), match: 'results.*', icon: DocumentTextIcon },
    ];
    if (user.is_kasu) res.push({ name: 'Amendments', href: route('amendments.index'), match: 'amendments.*', icon: CheckBadgeIcon });
    groups.push({ label: 'Results', items: res });
    if (user.is_kasu_admin) {
        const items = [{ name: 'Settings', href: route('admin.settings.index'), match: 'admin.settings.*', icon: Cog6ToothIcon }];
        if (user.is_super) items.unshift({ name: 'Users & roles', href: route('admin.users.index'), match: 'admin.users.*', icon: UsersIcon });
        items.push({ name: 'Audit log', href: route('admin.audit.index'), match: 'admin.audit.*', icon: ShieldCheckIcon });
        if (user.is_super) items.push({ name: 'Backups', href: route('admin.backups.index'), match: 'admin.backups.*', icon: ArchiveBoxIcon });
        groups.push({ label: 'Administration', items });
    }
    // Help is the last item for every role.
    groups.push({ label: null, items: [{ name: 'Help', href: route('help.index'), match: 'help.*', icon: QuestionMarkCircleIcon }] });
    return groups;
}

function isActive(match) {
    return match.split('|').some((m) => route().current(m));
}

function Toasts() {
    const { flash } = usePage().props;
    const [items, setItems] = useState([]);
    const push = (message, type) => {
        if (!message) return;
        const id = Math.random();
        setItems((x) => [...x, { id, message, type }]);
        setTimeout(() => setItems((x) => x.filter((t) => t.id !== id)), 5000);
    };
    useEffect(() => {
        push(flash?.success, 'success');
        push(flash?.error, 'error');
    }, [flash?.success, flash?.error]);
    useEffect(() => {
        const h = (e) => push(e.detail.message, e.detail.type);
        window.addEventListener('app-toast', h);
        return () => window.removeEventListener('app-toast', h);
    }, []);
    return (
        <div className="no-print fixed right-4 top-4 z-[60] flex w-96 max-w-[90vw] flex-col gap-2">
            {items.map((t) => (
                <div key={t.id} className={`flex items-start gap-2 rounded-lg px-4 py-3 text-sm font-medium shadow-lg ring-1 ${t.type === 'error' ? 'bg-red-50 text-red-800 ring-red-200' : 'bg-white text-gray-800 ring-brand-200'}`}>
                    <span className={`mt-1 h-2 w-2 flex-none rounded-full ${t.type === 'error' ? 'bg-red-500' : 'bg-brand-500'}`} />
                    <span className="flex-1">{t.message}</span>
                    <button className="text-gray-400 hover:text-gray-600" onClick={() => setItems((x) => x.filter((y) => y.id !== t.id))}>✕</button>
                </div>
            ))}
        </div>
    );
}

/** Asks for the password again before a sensitive action, then lets the action continue. */
function PasswordConfirmModal() {
    const { errors } = usePage().props;
    const [request, setRequest] = useState(null); // { visit } or { resolve, reject }
    const [password, setPassword] = useState('');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState(false);

    // The server stopped an action: ask for the password, then repeat that action.
    useEffect(() => {
        if (needsConfirmation(errors)) {
            const visit = takeLastVisit();
            if (visit) setRequest({ visit });
        }
    }, [errors]);
    useEffect(() => onPasswordConfirmRequest((r) => setRequest(r)), []);

    const close = () => {
        request?.reject?.(new Error('cancelled'));
        setRequest(null);
        setPassword('');
        setError('');
    };
    const submit = (e) => {
        e.preventDefault();
        setBusy(true);
        setError('');
        axios.post(route('password.confirm'), { password }, { headers: { Accept: 'application/json' } })
            .then(() => {
                const r = request;
                setRequest(null);
                setPassword('');
                if (r.visit) replay(r.visit);
                r.resolve?.();
            })
            .catch((err) => setError(err.response?.data?.errors?.password?.[0] || err.response?.data?.message || 'Could not confirm the password.'))
            .finally(() => setBusy(false));
    };

    return (
        <Modal show={!!request} onClose={close} maxWidth="md">
            <form onSubmit={submit} className="p-6">
                <h3 className="text-base font-semibold text-gray-900">Confirm your password</h3>
                <p className="mt-1 text-sm text-gray-600">This is a sensitive action. Enter your password to continue. You will not be asked again for 15 minutes.</p>
                <input type="password" autoFocus autoComplete="current-password" className="input mt-4 w-full" value={password} onChange={(e) => setPassword(e.target.value)} aria-label="Password" />
                {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
                <div className="mt-5 flex justify-end gap-2">
                    <button type="button" className="btn-secondary" onClick={close}>Cancel</button>
                    <button type="submit" className="btn-primary" disabled={busy || !password}>{busy ? 'Checking…' : 'Confirm and continue'}</button>
                </div>
            </form>
        </Modal>
    );
}

export { confirmPassword };

function CredentialsModal() {
    const { flash } = usePage().props;
    const [open, setOpen] = useState(false);
    useEffect(() => setOpen(!!flash?.credentials), [flash?.credentials]);
    const c = flash?.credentials;
    if (!c) return null;
    return (
        <Modal show={open} onClose={() => setOpen(false)} maxWidth="md">
            <div className="p-6">
                <h3 className="text-base font-semibold text-gray-900">Login details</h3>
                <p className="mt-1 text-sm text-gray-600">{c.school ? `For ${c.school}. ` : ''}These details were also emailed. The password is shown only once and must be changed at first login.</p>
                <dl className="mt-4 space-y-2 rounded-lg bg-gray-50 p-4 font-mono text-sm">
                    <div><dt className="inline text-gray-500">Email: </dt><dd className="inline font-semibold">{c.email}</dd></div>
                    <div><dt className="inline text-gray-500">Password: </dt><dd className="inline font-semibold">{c.password}</dd></div>
                </dl>
                <div className="mt-5 flex justify-end"><button className="btn-primary" onClick={() => setOpen(false)}>Done</button></div>
            </div>
        </Modal>
    );
}

export default function AppLayout({ title, children }) {
    const { auth, app } = usePage().props;
    const user = auth.user;
    const [open, setOpen] = useState(false);
    const groups = navFor(user);
    const roleLabel = { super_admin: 'Super admin', kasu_admin: 'KASU result admin', kasu_officer: 'KASU result officer', school_admin: 'College admin', school_officer: 'College result officer' }[user.role];
    // KASU has not enabled result entry for this school: shown on the dashboard and every score page.
    const entryBlock = auth.entry_block && isActive('dashboard|scores.*|approvals.*') ? auth.entry_block : null;

    // Floating sidebar: rounded, padded off the left edge, its own scroll.
    const sidebar = (
        <div className="flex h-full flex-col overflow-hidden rounded-2xl bg-brand-800 text-brand-50 shadow-lg ring-1 ring-black/5">
            <nav className="sidebar-scroll flex-1 space-y-4 overflow-y-auto px-3 py-4">
                {groups.map((g, i) => (
                    <div key={i}>
                        {g.label && <div className="mb-1 px-3 text-[11px] font-semibold uppercase tracking-wider text-brand-300">{g.label}</div>}
                        {g.items.map((it) => {
                            const active = isActive(it.match);
                            return (
                                <Link key={it.name} href={it.href} onClick={() => setOpen(false)} className={`group flex items-center gap-3 rounded-xl px-3 py-2 text-sm font-medium transition ${active ? 'bg-white text-brand-800 shadow' : 'text-brand-100 hover:bg-white/10 hover:text-white'}`}>
                                    <it.icon className={`h-5 w-5 flex-none ${active ? 'text-gold-500' : 'text-brand-300 group-hover:text-white'}`} />
                                    {it.name}
                                </Link>
                            );
                        })}
                    </div>
                ))}
            </nav>
            <div className="border-t border-white/10 px-4 py-3 text-xs text-brand-200">
                {user.school ? user.school.name : 'Kaduna State University'}
            </div>
        </div>
    );

    return (
        <div className="min-h-screen bg-gray-100">
            <Toasts />
            <CredentialsModal />
            <PasswordConfirmModal />
            {/* Full-width top bar, separate from the sidebar */}
            <header className="no-print fixed inset-x-0 top-0 z-40 flex h-16 items-center gap-3 border-b border-gray-200 bg-white px-4 shadow-sm sm:px-6">
                <button className="rounded-lg p-1.5 text-gray-600 hover:bg-gray-100 lg:hidden" onClick={() => setOpen(true)} aria-label="Open menu"><Bars3Icon className="h-6 w-6" /></button>
                <Link href={route('dashboard')} className="flex min-w-0 items-center gap-3">
                    <img src={app.logo || '/images/kasu-logo.png'} alt="" className="h-11 w-auto object-contain" />
                    <div className="hidden min-w-0 leading-tight sm:block">
                        <div className="truncate text-sm font-bold text-brand-800">{app.university}</div>
                        <div className="truncate text-xs text-gray-500">{app.institute} · Affiliated colleges result processing</div>
                    </div>
                </Link>
                <div className="ml-4 hidden flex-1 truncate border-l border-gray-200 pl-4 text-sm font-semibold text-gray-700 md:block">{title}</div>
                <div className="flex-1 md:hidden" />
                {app.current_session && (
                    <span className="hidden items-center gap-1.5 rounded-full bg-brand-50 px-3 py-1 text-xs font-semibold text-brand-700 ring-1 ring-brand-200 sm:inline-flex">
                        <CalendarDaysIcon className="h-4 w-4" /> {app.current_session.name} session
                    </span>
                )}
                <div className="flex items-center gap-2 border-l border-gray-200 pl-3">
                    <UserCircleIcon className="h-8 w-8 text-gray-400" />
                    <div className="hidden text-right leading-tight sm:block">
                        <Link href={route('profile.edit')} className="block text-sm font-semibold text-gray-800 hover:text-brand-700">{user.name}</Link>
                        <div className="text-xs text-gray-500">{roleLabel}</div>
                    </div>
                    <button onClick={() => router.post(route('logout'))} className="ml-1 rounded-lg p-2 text-gray-500 hover:bg-gray-100 hover:text-red-600" title="Log out">
                        <ArrowRightOnRectangleIcon className="h-5 w-5" />
                    </button>
                </div>
            </header>

            {open && (
                <div className="no-print fixed inset-0 z-50 lg:hidden">
                    <div className="absolute inset-0 bg-black/40" onClick={() => setOpen(false)} />
                    <div className="absolute inset-y-0 left-0 w-72 p-3">{sidebar}</div>
                    <button className="absolute left-72 top-4 rounded-full bg-white p-1.5 shadow" onClick={() => setOpen(false)} aria-label="Close menu"><XMarkIcon className="h-5 w-5" /></button>
                </div>
            )}

            <div className="flex pt-16">
                <aside className="no-print hidden w-72 flex-none py-4 pl-4 pr-1 lg:block">
                    <div className="sticky top-20 h-[calc(100vh-6rem)]">{sidebar}</div>
                </aside>
                <main className="min-w-0 flex-1 p-4 sm:p-6">
                    {entryBlock && (
                        <div className="no-print mb-4 flex items-start gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" role="status">
                            <NoSymbolIcon className="mt-0.5 h-5 w-5 flex-none text-amber-600" />
                            <span>{entryBlock}</span>
                        </div>
                    )}
                    {children}
                </main>
            </div>
        </div>
    );
}
