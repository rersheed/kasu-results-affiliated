// Live grade shown as a score is typed, using the session's grading scale.
export function gradeFor(total, scale) {
    if (total === '' || total === null || total === undefined || isNaN(Number(total))) return null;
    const t = Number(total);
    for (const b of scale || []) {
        if (t >= b.min && t <= b.max + 0.0049) return b;
    }
    for (const b of scale || []) if (t >= b.min) return b;
    return null;
}

export function fmt(v) {
    if (v === null || v === undefined || v === '') return '';
    const n = Number(v);
    return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
}

export function computeTotal(row, mode) {
    if (row.code) return null;
    if (mode === 'split') {
        if ((row.ca === '' || row.ca === null || row.ca === undefined) && (row.exam === '' || row.exam === null || row.exam === undefined)) return null;
        return Number(row.ca || 0) + Number(row.exam || 0);
    }
    return row.total === '' || row.total === null || row.total === undefined ? null : Number(row.total);
}

export const levelLabel = (l) => `Diploma ${l}`;
export const semLabel = (s) => (Number(s) === 1 ? 'First Semester' : 'Second Semester');
