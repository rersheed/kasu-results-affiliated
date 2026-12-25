import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { LockClosedIcon } from '@heroicons/react/24/outline';
import AppLayout from '@/Layouts/AppLayout';
import ImportModal, { ImportButtons } from '@/Components/ImportExcel';
import FilterBar from '@/Components/FilterBar';
import { Card, Empty, Notice, PageHeader } from '@/Components/UI';

/** One table per curriculum: a class can hold students of different curricula (e.g. spillovers). */
function GroupTable({ group, students, sel, scored, carryOvers, toggle, column, showHeading }) {
    const { cores, electives, rule, curriculum } = group;
    const coreUnits = cores.reduce((a, c) => a + c.credit_units, 0);
    const electiveUnits = (sid) => (sel[sid] || []).reduce((a, cid) => a + (electives.find((e) => e.id === cid)?.credit_units || 0), 0);
    const carryUnits = (sid) => (carryOvers[sid] || []).reduce((a, c) => a + c.credit_units, 0);
    const outOfRange = (u) => rule && electives.length > 0 && (u < rule.min_units || (rule.max_units && u > rule.max_units));
    const ids = students.map((s) => s.id);
    const summary = `${students.length} students · ${cores.length} core (${coreUnits} units)${electives.length ? ` · ${electives.length} elective${rule ? `, ${rule.min_units}–${rule.max_units ?? 'any'} elective units allowed` : ''}` : ''}`;
    const title = showHeading
        ? <span>{curriculum ? <Link href={route('curricula.show', curriculum.id)} className="text-brand-700 hover:underline">{curriculum.name}</Link> : <span className="text-red-600">No curriculum</span>} <span className="font-normal text-gray-500">· {summary}</span></span>
        : summary;
    if (!curriculum) {
        return <Card title={title}><Notice>These students have no curriculum, so their courses cannot be registered. Ask KASU to map their intake to a curriculum.</Notice></Card>;
    }
    return (
        <Card bodyClass="p-0" title={title}>
            {!cores.length && !electives.length ? <Empty title="No courses in this semester of the curriculum" /> : (
                <table className="table-std">
                    <thead>
                        <tr>
                            <th rowSpan={2}>Matric no</th><th rowSpan={2}>Name</th>
                            {cores.length > 0 && <th colSpan={cores.length} className="border-l text-center !normal-case">Core <span className="font-normal text-gray-500">(automatic)</span></th>}
                            {electives.length > 0 && <th colSpan={electives.length} className="border-l text-center !normal-case">Electives</th>}
                            <th rowSpan={2} className="border-l">Carry-overs</th>
                            <th rowSpan={2} className="text-center">Total units</th>
                        </tr>
                        <tr>
                            {cores.map((c, i) => <th key={c.id} className={`text-center ${i === 0 ? 'border-l' : ''}`}>{c.code}<div className="font-normal normal-case text-gray-500">{c.credit_units} CU</div></th>)}
                            {electives.map((e, i) => <th key={e.id} className={`text-center ${i === 0 ? 'border-l' : ''}`}><div>{e.code}</div><div className="font-normal normal-case text-gray-500">{e.credit_units} CU</div><div className="mt-1 flex justify-center gap-2 font-normal normal-case"><button className="text-brand-700 hover:underline" onClick={() => column(e.id, true, ids)}>all</button><button className="text-gray-500 hover:underline" onClick={() => column(e.id, false, ids)}>none</button></div></th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-gray-100">
                        {students.map((s) => {
                            const eu = electiveUnits(s.id);
                            return (
                                <tr key={s.id}>
                                    <td className="font-mono text-xs">{s.number || s.reg_no}</td><td className="whitespace-nowrap">{s.full_name}</td>
                                    {cores.map((c, i) => <td key={c.id} className={`text-center ${i === 0 ? 'border-l' : ''}`}><LockClosedIcon className="mx-auto h-4 w-4 text-brand-600" title="Registered automatically" /></td>)}
                                    {electives.map((e, i) => { const locked = scored.has(`${s.id}-${e.id}`); return <td key={e.id} className={`text-center ${i === 0 ? 'border-l' : ''}`}><input type="checkbox" className="rounded text-brand-600 disabled:opacity-60" disabled={locked} title={locked ? 'Has a score; cannot be removed' : ''} checked={(sel[s.id] || []).includes(e.id)} onChange={() => toggle(s.id, e.id)} /></td>; })}
                                    <td className="border-l text-xs text-orange-700">{(carryOvers[s.id] || []).map((c) => c.code).join(', ')}</td>
                                    <td className={`text-center font-semibold ${outOfRange(eu) ? 'text-red-600' : ''}`} title={outOfRange(eu) ? 'Elective units outside the allowed range' : ''}>{coreUnits + eu + carryUnits(s.id)}</td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            )}
        </Card>
    );
}

export default function CourseRegistration({ scope, filterOptions, groups = [], students = [], selected = [], carryOvers = {} }) {
    const [importing, setImporting] = useState(false);
    const { auth } = usePage().props;
    const canManage = ['school_admin', 'super_admin', 'kasu_admin'].includes(auth.user.role);
    const [sel, setSel] = useState({});
    const scored = new Set(selected.filter((x) => x.scored).map((x) => `${x.student_id}-${x.course_id}`));
    useEffect(() => {
        const m = {};
        students.forEach((s) => (m[s.id] = selected.filter((x) => x.student_id === s.id).map((x) => x.course_id)));
        setSel(m);
    }, [students, selected]);
    const toggle = (sid, cid) => setSel((m) => ({ ...m, [sid]: m[sid].includes(cid) ? m[sid].filter((x) => x !== cid) : [...m[sid], cid] }));
    const column = (cid, on, ids) => setSel((m) => { const n = { ...m }; ids.forEach((id) => { if (on) n[id] = [...new Set([...(n[id] || []), cid])]; else if (!scored.has(`${id}-${cid}`)) n[id] = (n[id] || []).filter((x) => x !== cid); }); return n; });
    const hasElectives = groups.some((g) => g.electives.length > 0);
    const hasCourses = groups.some((g) => g.cores.length || g.electives.length);
    const byId = Object.fromEntries(students.map((s) => [s.id, s]));
    return (
        <AppLayout title="Course registration">
            <Head title="Course registration" />
            <PageHeader title="Course registration" subtitle="Each student takes the courses of their own curriculum. Core courses are registered automatically; tick the electives each student takes, or a whole column. Carry-overs are added automatically."
                actions={scope && hasElectives && <>{canManage && <ImportButtons type="electives" params={scope} title="electives" templateLabel="Download class sheet" onUpload={() => setImporting(true)} />}<button className="btn-primary" onClick={() => router.post(route('students.electives.save'), { ...scope, selections: Object.entries(sel).map(([student_id, course_ids]) => ({ student_id: Number(student_id), course_ids })) }, { preserveScroll: true })}>Save course registration</button></>} />
            <FilterBar options={filterOptions} value={scope} routeName="students.electives" />
            {!scope ? <Card><Empty title="Choose a class">Pick the college, programme, session, level and semester above.</Empty></Card>
                : !students.length ? <Card><Empty title="No students registered for this session and level" /></Card>
                : !hasCourses && groups.every((g) => g.curriculum) ? <Card><Empty title="No courses set for this semester">The students' curriculum has no courses for this semester yet. Ask KASU to complete it.</Empty></Card>
                : (
                    <div className="space-y-4">
                        {groups.length > 1 && <Notice tone="info">This class has students on {groups.length} curricula (for example spillovers or transferred students). Each group takes the courses of its own curriculum.</Notice>}
                        {groups.map((g) => (
                            <GroupTable key={g.curriculum?.id ?? 'none'} group={g} students={g.student_ids.map((id) => byId[id]).filter(Boolean)} sel={sel} scored={scored}
                                carryOvers={carryOvers} toggle={toggle} column={column} showHeading={groups.length > 1 || !!g.curriculum} />
                        ))}
                    </div>
                )}
            {scope && canManage && <ImportModal show={importing} onClose={() => setImporting(false)} type="electives" title="Electives" params={scope} reload={['selected', 'groups']}
                steps={['Download the class sheet: it lists every student with Yes/No for each elective.', 'Change Yes/No in Excel and save the file.', 'Upload it and check the preview. Electives that already have scores stay registered; elective-unit limits show warnings.']} />}
        </AppLayout>
    );
}
