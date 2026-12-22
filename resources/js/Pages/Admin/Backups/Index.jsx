import { Head } from '@inertiajs/react';
import { ArrowDownTrayIcon } from '@heroicons/react/24/outline';
import AppLayout, { confirmPassword } from '@/Layouts/AppLayout';
import { Card, Empty, PageHeader } from '@/Components/UI';

const size = (b) => (b > 1048576 ? `${(b / 1048576).toFixed(1)} MB` : `${Math.max(1, Math.round(b / 1024))} KB`);

export default function Backups({ backups, passwordConfirmed, schedule }) {
    const download = (b) => {
        const url = route('admin.backups.download', { file: b.path });
        // A full page load, not an Inertia visit, so the browser saves the zip.
        if (passwordConfirmed) window.location.href = url;
        else confirmPassword().then(() => { window.location.href = url; }).catch(() => {});
    };
    return (
        <AppLayout title="Backups">
            <Head title="Backups" />
            <PageHeader title="Backups" subtitle={`The database and uploaded images (signatures and logos). ${schedule}`} />
            <Card bodyClass="p-0">
                {backups.length === 0 ? (
                    <Empty title="No backups yet">The first backup is made tonight at 01:30, or run <code>php artisan backup:run</code> on the server.</Empty>
                ) : (
                    <table className="table-std">
                        <thead><tr><th>File</th><th>Made</th><th className="text-right">Size</th><th></th></tr></thead>
                        <tbody className="divide-y divide-gray-100">
                            {backups.map((b) => (
                                <tr key={b.path}>
                                    <td className="font-mono text-xs">{b.name}</td>
                                    <td>{b.date} <span className="text-xs text-gray-500">({b.age})</span></td>
                                    <td className="text-right">{size(b.size)}</td>
                                    <td className="text-right"><button className="btn-secondary btn-sm" onClick={() => download(b)}><ArrowDownTrayIcon className="h-4 w-4" /> Download</button></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </Card>
            <p className="mt-3 text-xs text-gray-500">Downloads ask for your password and are written to the audit log. Keep downloaded backups somewhere safe: they contain every student's results.</p>
        </AppLayout>
    );
}
