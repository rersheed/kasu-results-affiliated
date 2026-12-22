// Remembers the filter bar between visits. Browser storage can be missing or blocked, so every call is guarded.
const KEY = 'kasu.filters';

export function loadFilters() {
    try {
        return JSON.parse(window.localStorage.getItem(KEY) || '{}');
    } catch (e) {
        return {};
    }
}

export function saveFilters(values) {
    try {
        window.localStorage.setItem(KEY, JSON.stringify({ ...loadFilters(), ...values }));
    } catch (e) {
        /* ignore */
    }
}
