import Modal from '@/Components/Modal';
import { Link } from '@inertiajs/react';
import { ExclamationTriangleIcon, InboxIcon } from '@heroicons/react/24/outline';

export function PageHeader({ title, subtitle, actions }) {
    return (
        <div className="mb-5 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 className="text-xl font-bold text-gray-900">{title}</h1>
                {subtitle && <p className="mt-0.5 text-sm text-gray-500">{subtitle}</p>}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
    );
}

export function Card({ title, actions, children, className = '', bodyClass = 'p-5' }) {
    return (
        <div className={`card ${className}`}>
            {(title || actions) && (
                <div className="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-5 py-3">
                    <h2 className="text-sm font-semibold text-gray-800">{title}</h2>
                    {actions && <div className="flex items-center gap-2">{actions}</div>}
                </div>
            )}
            <div className={`overflow-x-auto ${bodyClass}`}>{children}</div>
        </div>
    );
}

const STATUS = {
    not_started: ['Not started', 'bg-gray-100 text-gray-600'],
    draft: ['Draft', 'bg-gray-200 text-gray-700'],
    submitted: ['Submitted', 'bg-blue-100 text-blue-700'],
    returned: ['Returned', 'bg-amber-100 text-amber-800'],
    approved: ['Approved', 'bg-green-100 text-green-700'],
    pending: ['Pending', 'bg-amber-100 text-amber-800'],
    rejected: ['Rejected', 'bg-red-100 text-red-700'],
    active: ['Active', 'bg-green-100 text-green-700'],
    graduated: ['Graduated', 'bg-brand-100 text-brand-800'],
    spillover: ['Spillover', 'bg-orange-100 text-orange-800'],
    withdrawn: ['Withdrawn', 'bg-red-100 text-red-700'],
    deferred: ['Deferred', 'bg-purple-100 text-purple-700'],
    suspended: ['Suspended', 'bg-red-100 text-red-700'],
    open: ['Open', 'bg-green-100 text-green-700'],
    closed: ['Closed', 'bg-gray-200 text-gray-700'],
    retired: ['Retired', 'bg-gray-200 text-gray-500'],
};

export function StatusBadge({ status, className = '' }) {
    const [label, cls] = STATUS[status] || [status, 'bg-gray-100 text-gray-700'];
    return <span className={`inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ${cls} ${className}`}>{label}</span>;
}

export function Field({ label, error, children, hint, className = '' }) {
    return (
        <div className={className}>
            {label && <label className="label">{label}</label>}
            {children}
            {hint && !error && <p className="mt-1 text-xs text-gray-500">{hint}</p>}
            {error && <p className="mt-1 text-xs font-medium text-red-600">{error}</p>}
        </div>
    );
}

export function Input({ className = '', ...props }) {
    return <input className={`input ${className}`} {...props} />;
}

export function Select({ options = [], placeholder, className = '', ...props }) {
    return (
        <select className={`input ${className}`} {...props}>
            {placeholder !== undefined && <option value="">{placeholder}</option>}
            {options.map((o) => (
                <option key={o.value} value={o.value}>{o.label}</option>
            ))}
        </select>
    );
}

export function Empty({ title = 'Nothing here yet', children }) {
    return (
        <div className="flex flex-col items-center justify-center px-6 py-12 text-center">
            <InboxIcon className="h-10 w-10 text-gray-300" />
            <p className="mt-3 text-sm font-semibold text-gray-700">{title}</p>
            {children && <div className="mt-1 max-w-md text-sm text-gray-500">{children}</div>}
        </div>
    );
}

export function Notice({ tone = 'warning', children }) {
    const cls = {
        warning: 'border-amber-200 bg-amber-50 text-amber-900',
        info: 'border-blue-200 bg-blue-50 text-blue-900',
        danger: 'border-red-200 bg-red-50 text-red-900',
        success: 'border-green-200 bg-green-50 text-green-900',
    }[tone];
    return (
        <div className={`flex items-start gap-2 rounded-lg border px-4 py-3 text-sm ${cls}`}>
            <ExclamationTriangleIcon className="mt-0.5 h-4 w-4 flex-none" />
            <div>{children}</div>
        </div>
    );
}

export function FormModal({ show, onClose, title, children, footer, maxWidth = '2xl' }) {
    return (
        <Modal show={show} onClose={onClose} maxWidth={maxWidth}>
            <div className="flex items-center justify-between border-b border-gray-100 bg-brand-700 px-5 py-3 text-white">
                <h3 className="text-base font-semibold">{title}</h3>
                <button type="button" onClick={onClose} className="rounded p-1 text-white/80 hover:bg-white/10 hover:text-white" aria-label="Close">✕</button>
            </div>
            <div className="max-h-[75vh] overflow-y-auto p-5">{children}</div>
            {footer && <div className="flex justify-end gap-2 border-t border-gray-100 bg-gray-50 px-5 py-3">{footer}</div>}
        </Modal>
    );
}

export function ConfirmModal({ show, onClose, onConfirm, title = 'Are you sure?', children, confirmLabel = 'Confirm', tone = 'primary', processing = false }) {
    return (
        <Modal show={show} onClose={onClose} maxWidth="md">
            <div className="p-6">
                <h3 className="text-base font-semibold text-gray-900">{title}</h3>
                <div className="mt-2 text-sm text-gray-600">{children}</div>
                <div className="mt-6 flex justify-end gap-2">
                    <button type="button" className="btn-secondary" onClick={onClose}>Cancel</button>
                    <button type="button" disabled={processing} className={tone === 'danger' ? 'btn-danger' : 'btn-primary'} onClick={onConfirm}>{confirmLabel}</button>
                </div>
            </div>
        </Modal>
    );
}

export function ProgressBar({ value }) {
    return (
        <div className="h-2 w-full overflow-hidden rounded-full bg-gray-200">
            <div className="h-full rounded-full bg-brand-600 transition-all" style={{ width: `${Math.min(100, Math.max(0, value))}%` }} />
        </div>
    );
}

export function StatCard({ label, value, icon: Icon, tone = 'brand', hint }) {
    const tones = { brand: 'bg-brand-50 text-brand-700', blue: 'bg-blue-50 text-blue-700', amber: 'bg-amber-50 text-amber-700', red: 'bg-red-50 text-red-700', gold: 'bg-yellow-50 text-gold-600' };
    return (
        <div className="card flex items-center gap-4 p-4">
            {Icon && <div className={`rounded-xl p-3 ${tones[tone]}`}><Icon className="h-6 w-6" /></div>}
            <div>
                <div className="text-2xl font-bold text-gray-900">{value ?? '—'}</div>
                <div className="text-xs font-medium uppercase tracking-wide text-gray-500">{label}</div>
                {hint && <div className="text-xs text-gray-400">{hint}</div>}
            </div>
        </div>
    );
}

export function Pagination({ links }) {
    if (!links || links.length <= 3) return null;
    return (
        <div className="flex flex-wrap gap-1 border-t border-gray-100 px-4 py-3">
            {links.map((l, i) => (
                <Link key={i} href={l.url || '#'} preserveScroll className={`rounded px-2.5 py-1 text-xs ${l.active ? 'bg-brand-600 text-white' : l.url ? 'text-gray-700 hover:bg-gray-100' : 'text-gray-300'}`} dangerouslySetInnerHTML={{ __html: l.label }} />
            ))}
        </div>
    );
}

export function toast(message, type = 'success') {
    window.dispatchEvent(new CustomEvent('app-toast', { detail: { message, type } }));
}
