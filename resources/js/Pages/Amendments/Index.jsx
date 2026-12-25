import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ConfirmModal, Empty, PageHeader, Pagination, StatusBadge } from '@/Components/UI';
import { fmt } from '@/lib/grading';

const v = (x, mode) => !x ? '—' : x.special_code || (mode === 'split' && x.ca !== null && x.ca !== undefined ? `${fmt(x.ca)} + ${fmt(x.exam)} = ${fmt(x.total)}` : fmt(x.total));

export default function Amendments({ amendments, filters, mode }) {
    const { auth } = usePage().props;
    const [decide, setDecide] = useState(null);
    return (
        <AppLayout title="Amendments">
            <Head title="Amendments" />
            <PageHeader title="Score amendments" subtitle="Changes to approved scores. Each needs a reason and the approval of a second KASU admin."
                actions={<select className="input w-40" value={filters.status} onChange={(e) => router.get(route('amendments.index'), { status: e.target.value })}>{['pending', 'approved', 'rejected', 'all'].map((s) => <option key={s} value={s}>{s[0].toUpperCase() + s.slice(1)}</option>)}</select>} />
            <Card bodyClass="p-0">
                {!amendments.data.length ? <Empty title="No amendments">Request one from a result sheet: open Results, choose Course result or Statement, and click Amend on an approved score.</Empty> : (
                    <div className="overflow-x-auto">
                        <table className="table-std">
                            <thead><tr><th>Student</th><th>Course</th><th className="text-center">Old</th><th className="text-center">New</th><th>Reason</th><th>Requested by</th><th>Status</th><th></th></tr></thead>
                            <tbody className="divide-y divide-gray-100">
                                {amendments.data.map((a) => {
                                    const r = a.score.registration;
                                    return (
                                        <tr key={a.id} className="align-top">
                                            <td><div className="font-semibold">{r.student.full_name}</div><div className="font-mono text-xs text-gray-500">{r.student.number || r.student.reg_no} · {r.student.school.code}</div></td>
                                            <td><div className="font-semibold">{r.course.code}</div><div className="text-xs text-gray-500">{r.session.name}, sem {r.semester}</div></td>
                                            <td className="text-center text-gray-500">{v(a.old_values, mode)} {a.old_values.grade && <b>({a.old_values.grade})</b>}</td>
                                            <td className="text-center font-semibold">{v(a.new_values, mode)}</td>
                                            <td className="max-w-xs text-sm">{a.reason}</td>
                                            <td className="text-xs">{a.requester.name}<div className="text-gray-400">{new Date(a.created_at).toLocaleString()}</div></td>
                                            <td><StatusBadge status={a.status} />{a.decider && <div className="mt-1 text-[11px] text-gray-500">by {a.decider.name}</div>}</td>
                                            <td className="whitespace-nowrap text-right">
                                                {a.status === 'pending' && auth.user.is_kasu_admin && a.requested_by !== auth.user.id && <>
                                                    <button className="btn-primary btn-sm" onClick={() => setDecide({ a, decision: 'approved' })}>Approve</button>{' '}
                                                    <button className="btn-secondary btn-sm" onClick={() => setDecide({ a, decision: 'rejected' })}>Reject</button></>}
                                                {a.status === 'pending' && a.requested_by === auth.user.id && <span className="text-xs text-gray-500">Waiting for another admin</span>}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
                <Pagination links={amendments.links} />
            </Card>
            <ConfirmModal show={!!decide} onClose={() => setDecide(null)} title={decide?.decision === 'approved' ? 'Approve amendment?' : 'Reject amendment?'} confirmLabel={decide?.decision === 'approved' ? 'Approve and apply' : 'Reject'} tone={decide?.decision === 'approved' ? 'primary' : 'danger'}
                onConfirm={() => router.post(route('amendments.decide', decide.a.id), { decision: decide.decision }, { preserveScroll: true, onFinish: () => setDecide(null) })}>
                {decide?.decision === 'approved' ? 'The score will change, GPA and CGPA will be recalculated, and the change is recorded in the audit log.' : 'The score stays as it is.'}
            </ConfirmModal>
        </AppLayout>
    );
}
