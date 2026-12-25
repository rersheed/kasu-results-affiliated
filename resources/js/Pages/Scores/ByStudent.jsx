import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import ScoreTabs from '@/Components/ScoreTabs';
import BatchBanner from '@/Components/BatchBanner';
import ScoreGrid from '@/Components/ScoreGrid';
import { Card, Empty, PageHeader } from '@/Components/UI';

export default function ByStudent(props) {
    const { scope, filterOptions, students = [], student_id, rows, result: initialResult, mode, scale, codes, caMax, examMax, batch, blockReason, stageLabel } = props;
    const [result, setResult] = useState(initialResult);
    const idx = students.findIndex((s) => s.id === student_id);
    const go = (id) => router.get(route('scores.student'), { ...scope, student_id: id }, { preserveScroll: true });
    const onResults = (data) => {
        const r = data.results.find((x) => x.student_id === student_id && x.academic_session_id === Number(scope.session_id) && x.semester === Number(scope.semester));
        if (r) setResult(r);
    };
    return (
        <AppLayout title="Score entry · By student">
            <Head title="Score entry by student" />
            <PageHeader title="Score entry by student" subtitle="Enter all of one student's courses for the semester, from their result slip." />
            <ScoreTabs scope={scope} />
            <FilterBar options={filterOptions} value={scope} routeName="scores.student">
                {scope && (
                    <div className="min-w-[260px] flex-1">
                        <label className="label">Student</label>
                        <select className="input" value={student_id || ''} onChange={(e) => go(e.target.value)}>
                            <option value="">Choose student…</option>
                            {students.map((s) => <option key={s.id} value={s.id}>{s.reg_no} — {s.full_name}</option>)}
                        </select>
                    </div>
                )}
            </FilterBar>
            {scope && <BatchBanner batch={batch} blockReason={blockReason} stageLabel={stageLabel} />}
            {!scope ? <Card><Empty title="Choose what to enter">Pick the college, programme, session, level and semester above.</Empty></Card>
                : !rows ? <Card><Empty title="Choose a student">{students.length} students have courses this semester.</Empty></Card>
                : (
                    <Card title={students[idx] ? `${students[idx].full_name} · ${students[idx].reg_no}` : 'Student'}
                        actions={<>
                            <button className="btn-secondary btn-sm" disabled={idx <= 0} onClick={() => go(students[idx - 1].id)}>← Previous</button>
                            <span className="text-xs text-gray-500">{idx + 1} of {students.length}</span>
                            <button className="btn-secondary btn-sm" disabled={idx >= students.length - 1} onClick={() => go(students[idx + 1].id)}>Next →</button>
                        </>}>
                        <ScoreGrid key={student_id} rows={rows} mode={mode} scale={scale} codes={codes} caMax={caMax} examMax={examMax} readOnly={!!blockReason} onResults={onResults}
                            lead={[
                                { key: 'course', label: 'Course', className: 'font-semibold whitespace-nowrap', render: (r) => <>{r.course}{r.carry && <span className="ml-2 rounded bg-orange-100 px-1.5 py-0.5 text-[10px] font-bold text-orange-700">CARRY-OVER</span>}</> },
                                { key: 'title', label: 'Title' },
                                { key: 'cu', label: 'CU', className: 'text-center' },
                            ]} />
                        {result && (
                            <div className="mt-4 grid grid-cols-2 gap-3 rounded-lg bg-brand-50 p-4 text-sm sm:grid-cols-4">
                                <div><div className="text-xs uppercase text-gray-500">GPA</div><div className="text-lg font-bold">{Number(result.gpa).toFixed(2)}</div></div>
                                <div><div className="text-xs uppercase text-gray-500">CGPA</div><div className="text-lg font-bold">{Number(result.cgpa).toFixed(2)}</div></div>
                                <div className="col-span-2"><div className="text-xs uppercase text-gray-500">Remark</div><div className="font-semibold">{result.remark}</div></div>
                            </div>
                        )}
                    </Card>
                )}
        </AppLayout>
    );
}
