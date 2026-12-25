import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { useState } from 'react';
import { ClipboardDocumentIcon, ArrowDownTrayIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import FilterBar from '@/Components/FilterBar';
import ScoreTabs from '@/Components/ScoreTabs';
import BatchBanner from '@/Components/BatchBanner';
import ScoreGrid from '@/Components/ScoreGrid';
import { Card, Empty, FormModal, Notice, PageHeader, toast } from '@/Components/UI';
import { fmt } from '@/lib/grading';

function PasteModal({ show, onClose, scope, course, mode, onDone }) {
    const [text, setText] = useState('');
    const [preview, setPreview] = useState(null);
    const [busy, setBusy] = useState(false);
    async function check() {
        setBusy(true);
        try {
            const { data } = await axios.post(route('scores.paste'), { ...scope, course_id: course.id, text });
            setPreview(data);
        } catch (e) { toast(e.response?.data?.message || 'Could not read the pasted text.', 'error'); }
        setBusy(false);
    }
    async function saveAll() {
        setBusy(true);
        try {
            const entries = preview.entries.map(({ registration_id, ca, exam, total, code }) => ({ registration_id, ca, exam, total, code }));
            const { data } = await axios.post(route('scores.save'), { entries, via: 'paste' });
            toast(`${data.saved} scores saved from the pasted list.`);
            if (Object.keys(data.errors).length) toast(`${Object.keys(data.errors).length} rows could not be saved.`, 'error');
            setText(''); setPreview(null); onClose(); onDone();
        } catch (e) { toast(e.response?.data?.message || 'Save failed.', 'error'); }
        setBusy(false);
    }
    return (
        <FormModal show={show} onClose={onClose} title={`Paste scores by matric number — ${course?.code}`} maxWidth="3xl"
            footer={<>
                <button className="btn-secondary" onClick={onClose}>Cancel</button>
                {!preview ? <button className="btn-primary" disabled={!text.trim() || busy} onClick={check}>Check rows</button>
                    : <button className="btn-primary" disabled={!preview.entries.length || busy} onClick={saveAll}>Save {preview.entries.length} scores</button>}
            </>}>
            {!preview ? (
                <>
                    <p className="mb-2 text-sm text-gray-600">Copy two {mode === 'split' ? 'or three ' : ''}columns from Excel — matric number, then {mode === 'split' ? 'CA and exam' : 'the score'} — and paste them here. Rows are matched by matric number (or the old registration number), so the order does not matter. Type ABS or INC instead of a score where needed.</p>
                    <textarea className="input h-64 font-mono" value={text} onChange={(e) => setText(e.target.value)} placeholder={mode === 'split' ? 'KASU/IOE/UCZ/2024/0001\t25\t48\nKASU/IOE/UCZ/2024/0002\tABS' : 'KASU/IOE/UCZ/2024/0001\t73\nKASU/IOE/UCZ/2024/0002\tABS'} />
                </>
            ) : (
                <div className="space-y-3">
                    <Notice tone={preview.errors.length ? 'warning' : 'success'}>{preview.entries.length} rows matched. {preview.errors.length} rows have problems and will be skipped.</Notice>
                    {preview.errors.length > 0 && (
                        <ul className="max-h-32 overflow-y-auto rounded border border-red-200 bg-red-50 p-2 text-xs text-red-800">
                            {preview.errors.map((e, i) => <li key={i}>Line {e.line}: {e.message} — <span className="font-mono">{e.text}</span></li>)}
                        </ul>
                    )}
                    <div className="max-h-72 overflow-y-auto rounded border">
                        <table className="table-std"><thead><tr><th>Matric no</th><th>Name</th><th className="text-center">Value</th></tr></thead>
                            <tbody>{preview.entries.map((e) => <tr key={e.registration_id}><td className="font-mono text-xs">{e.reg_no}</td><td>{e.name}</td><td className="text-center font-semibold">{e.preview.special_code || (mode === 'split' ? `${fmt(e.preview.ca)} + ${fmt(e.preview.exam)} = ${fmt(e.preview.total)}` : fmt(e.preview.total))}</td></tr>)}</tbody>
                        </table>
                    </div>
                </div>
            )}
        </FormModal>
    );
}

export default function ByCourse(props) {
    const { scope, filterOptions, courses = [], course, rows, mode, scale, codes, caMax, examMax, batch, blockReason, courseBlocked, stageLabel } = props;
    const [paste, setPaste] = useState(false);
    const readOnly = !!blockReason || !!courseBlocked;
    return (
        <AppLayout title="Score entry · By course">
            <Head title="Score entry by course" />
            <PageHeader title="Score entry by course" subtitle="Type the scores for one course from its score sheet. Changes save automatically." />
            <ScoreTabs scope={scope} />
            <FilterBar options={filterOptions} value={scope} routeName="scores.course" keep={['course_id']}>
                {scope && (
                    <div className="min-w-[240px] flex-1">
                        <label className="label">Course</label>
                        <select className="input" value={course?.id || ''} onChange={(e) => router.get(route('scores.course'), { ...scope, course_id: e.target.value })}>
                            <option value="">Choose course…</option>
                            {courses.filter((c) => c.editable !== false || !props.officer).map((c) => <option key={c.id} value={c.id}>{c.code} — {c.title} ({c.credit_units} CU){c.level !== scope.level ? ' · carry-over' : c.type === 'elective' ? ' · elective' : ''}</option>)}
                        </select>
                    </div>
                )}
            </FilterBar>
            {scope && <BatchBanner batch={batch} blockReason={blockReason || courseBlocked} stageLabel={stageLabel} />}
            {!scope ? <Card><Empty title="Choose what to enter">Pick the college, programme, session, level and semester above.</Empty></Card>
                : !course ? <Card><Empty title="Choose a course">{courses.length ? 'Select a course from the list above.' : 'No students are registered for courses in this semester yet.'}</Empty></Card>
                : (
                    <Card title={`${course.code} — ${course.title} · ${course.credit_units} credit units · ${rows.length} students`}
                        actions={<>
                            <a className="btn-secondary btn-sm" href={route('scores.template', { type: 'course', ...scope, course_id: course.id })}><ArrowDownTrayIcon className="h-4 w-4" /> Excel template</a>
                            {!readOnly && <button className="btn-secondary btn-sm" onClick={() => setPaste(true)}><ClipboardDocumentIcon className="h-4 w-4" /> Paste by reg no</button>}
                        </>}>
                        {rows.length ? (
                            <ScoreGrid rows={rows} mode={mode} scale={scale} codes={codes} caMax={caMax} examMax={examMax} readOnly={readOnly}
                                lead={[
                                    { key: 'reg_no', label: 'Matric no', className: 'font-mono text-xs whitespace-nowrap' },
                                    { key: 'name', label: 'Name', render: (r) => <span className="whitespace-nowrap">{r.name}{r.carry && <span className="ml-2 rounded bg-orange-100 px-1.5 py-0.5 text-[10px] font-bold text-orange-700">CARRY-OVER</span>}</span> },
                                ]} />
                        ) : <Empty title="No students registered for this course" />}
                        <p className="mt-3 text-xs text-gray-500">Tip: copy a column of scores from Excel and paste it into the first cell to fill the whole column. Press Enter to move down.</p>
                    </Card>
                )}
            {course && <PasteModal show={paste} onClose={() => setPaste(false)} scope={scope} course={course} mode={mode} onDone={() => router.reload({ only: ['rows'] })} />}
        </AppLayout>
    );
}
