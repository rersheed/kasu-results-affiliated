import { router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import { FunnelIcon } from '@heroicons/react/24/outline';
import { loadFilters, saveFilters } from '@/lib/remember';

/**
 * One row of dropdowns shared by score entry, approvals and results: School, Programme, Session, Level, Semester.
 * Values are kept in the URL and remembered in the browser, so every screen opens where the user left off.
 */
export default function FilterBar({ options, value = {}, routeName, fields = ['school', 'programme', 'session', 'level', 'semester'], extra = {}, children, keep = [] }) {
    const fixedSchool = options.fixed_school_id;
    const initial = useMemo(() => ({
        school_id: fixedSchool || value?.school_id || '',
        programme_id: value?.programme_id || '',
        session_id: value?.session_id || '',
        level: value?.level || '',
        semester: value?.semester || '',
    }), [JSON.stringify(value)]);
    const [f, setF] = useState(initial);
    useEffect(() => setF(initial), [initial]);

    // Restore remembered filters when the page opens without any.
    useEffect(() => {
        const hasAny = value && Object.values(value).some((v) => v);
        if (hasAny) return;
        const saved = loadFilters();
        const next = {
            school_id: fixedSchool || saved.school_id || '',
            programme_id: saved.programme_id || '',
            session_id: saved.session_id || options.current_session_id || '',
            level: saved.level || '',
            semester: saved.semester || '',
        };
        if (next.school_id && next.programme_id && next.session_id && next.level && next.semester) {
            go(next, true);
        } else {
            setF(next);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const school = options.schools.find((s) => String(s.id) === String(f.school_id));
    const programmes = school ? school.programmes : [];

    function go(next, replace = false) {
        saveFilters(next);
        const params = { ...next, ...extra };
        keep.forEach((k) => {
            const v = new URLSearchParams(window.location.search).get(k);
            if (v && params[k] === undefined) params[k] = v;
        });
        Object.keys(params).forEach((k) => (params[k] === '' || params[k] === null || params[k] === undefined) && delete params[k]);
        router.get(route(routeName), params, { preserveScroll: true, replace });
    }

    function change(key, val) {
        const next = { ...f, [key]: val };
        if (key === 'school_id') next.programme_id = '';
        setF(next);
        const complete = fields.every((fl) => next[fl === 'school' ? 'school_id' : fl === 'programme' ? 'programme_id' : fl === 'session' ? 'session_id' : fl]);
        if (complete) go(next);
        else saveFilters(next);
    }

    return (
        <div className="card no-print mb-4 flex flex-wrap items-end gap-3 p-3">
            <FunnelIcon className="mb-2 h-5 w-5 text-brand-600" />
            {fields.includes('school') && !fixedSchool && (
                <div className="min-w-[220px] flex-1">
                    <label className="label">College</label>
                    <select className="input" value={f.school_id} onChange={(e) => change('school_id', e.target.value)}>
                        <option value="">Choose college…</option>
                        {options.schools.map((s) => <option key={s.id} value={s.id}>{s.name} ({s.code})</option>)}
                    </select>
                </div>
            )}
            {fields.includes('programme') && (
                <div className="min-w-[220px] flex-1">
                    <label className="label">Programme</label>
                    <select className="input" value={f.programme_id} onChange={(e) => change('programme_id', e.target.value)}>
                        <option value="">Choose programme…</option>
                        {programmes.map((p) => <option key={p.id} value={p.id}>{p.code} — {p.name}</option>)}
                    </select>
                </div>
            )}
            {fields.includes('session') && (
                <div className="w-36">
                    <label className="label">Session</label>
                    <select className="input" value={f.session_id} onChange={(e) => change('session_id', e.target.value)}>
                        <option value="">Session…</option>
                        {options.sessions.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                    </select>
                </div>
            )}
            {fields.includes('level') && (
                <div className="w-36">
                    <label className="label">Level</label>
                    <select className="input" value={f.level} onChange={(e) => change('level', e.target.value)}>
                        <option value="">Level…</option>
                        <option value="1">Diploma 1</option>
                        <option value="2">Diploma 2</option>
                    </select>
                </div>
            )}
            {fields.includes('semester') && (
                <div className="w-44">
                    <label className="label">Semester</label>
                    <select className="input" value={f.semester} onChange={(e) => change('semester', e.target.value)}>
                        <option value="">Semester…</option>
                        <option value="1">First semester</option>
                        <option value="2">Second semester</option>
                    </select>
                </div>
            )}
            {children}
        </div>
    );
}
