import { useEffect, useState } from 'react';
import { PencilSimple, X } from '@phosphor-icons/react';
import Button from './Button';
import Toggle from './Toggle';
import { api } from '../lib/api';

// The bank feed's rules (Expenses → Rules): what to do with a card charge
// whose name contains some text. Each new charge from the bank is sorted by
// the longest rule it matches; saving a rule also sorts the bank charges
// already in that nobody has given a category yet.

export function emptyRule(match = '') {
    return { match, name: '', category_id: '', project_id: '', vendor_id: '', is_billable: false, dismiss: false };
}

// What a rule does, in a line.
function summary(rule, categories, projects, vendors = []) {
    if (rule.dismiss) return 'Dismissed (never imported)';
    const parts = [];
    if (rule.name) parts.push(`renamed “${rule.name}”`);
    const category = categories.find((c) => c.id === rule.category_id);
    if (category) parts.push(category.name);
    const project = projects.find((p) => p.id === rule.project_id);
    if (project) parts.push(project.client ? `${project.name} (${project.client})` : project.name);
    const vendor = vendors.find((v) => v.id === rule.vendor_id);
    if (vendor) parts.push(`vendor ${vendor.name}`);
    if (rule.is_billable) parts.push('billable');
    return parts.join(' · ') || 'Does nothing yet';
}

// Saves a rule (new, or `rule.id` to change one); resolves with
// { rule, applied }.
export function saveRule(rule) {
    const payload = {
        match: rule.match,
        name: rule.name || null,
        category_id: rule.category_id || null,
        project_id: rule.project_id || null,
        vendor_id: rule.vendor_id || null,
        is_billable: !!rule.is_billable && !!rule.project_id,
        dismiss: !!rule.dismiss,
    };
    return rule.id ? api.put(`/api/expense-rules/${rule.id}`, payload) : api.post('/api/expense-rules', payload);
}

export function RuleFields({ rule, onChange, categories, projects, vendors = [] }) {
    return (
        <div className="form-grid">
            <input
                required
                placeholder="When the bank's name contains… (e.g. Google Ads)"
                aria-label="When the bank's name contains"
                value={rule.match}
                onChange={(e) => onChange({ ...rule, match: e.target.value })}
                className="input form-grid__full"
            />
            <Toggle checked={rule.dismiss} onChange={(dismiss) => onChange({ ...rule, dismiss })} label="Dismiss it (not a business expense, or a payment)" className="form-grid__full" />
            {!rule.dismiss && (
                <>
                    <input placeholder="Rename it to (optional)" aria-label="Rename it to" value={rule.name ?? ''} onChange={(e) => onChange({ ...rule, name: e.target.value })} className="input" />
                    <select aria-label="Category" value={rule.category_id ?? ''} onChange={(e) => onChange({ ...rule, category_id: e.target.value ? Number(e.target.value) : '' })} className="input">
                        <option value="">Category&hellip;</option>
                        {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                    <select aria-label="Project" value={rule.project_id ?? ''} onChange={(e) => onChange({ ...rule, project_id: e.target.value ? Number(e.target.value) : '', is_billable: e.target.value ? rule.is_billable : false })} className="input form-grid__full">
                        <option value="">No project</option>
                        {projects.map((p) => <option key={p.id} value={p.id}>{p.client ? `${p.name} (${p.client})` : p.name}</option>)}
                    </select>
                    <select aria-label="Vendor" value={rule.vendor_id ?? ''} onChange={(e) => onChange({ ...rule, vendor_id: e.target.value ? Number(e.target.value) : '' })} className="input form-grid__full">
                        <option value="">No vendor</option>
                        {vendors.map((v) => <option key={v.id} value={v.id}>{v.name}</option>)}
                    </select>
                    <Toggle checked={rule.is_billable} disabled={!rule.project_id} onChange={(is_billable) => onChange({ ...rule, is_billable })} label="Billable to the project" className="form-grid__full" />
                </>
            )}
        </div>
    );
}

// The drawer's list and form. `onApplied` runs after a save sorted some
// charges already in (the list behind it reloads).
export default function ExpenseRules({ categories, projects, vendors = [], onApplied }) {
    const [rules, setRules] = useState(null);
    const [form, setForm] = useState(emptyRule());
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    useEffect(() => {
        api.get('/api/expense-rules').then(setRules).catch(() => setRules([]));
    }, []);

    async function submit(e) {
        e.preventDefault();
        if (!form.match.trim()) return;
        setSaving(true);
        setError('');
        setMessage('');
        try {
            const { rule, applied } = await saveRule(form);
            setRules((current) => [...(current || []).filter((r) => r.id !== rule.id), rule].sort((a, b) => a.match.localeCompare(b.match)));
            setForm(emptyRule());
            setMessage(applied ? `Saved, and sorted ${applied} bank charge${applied === 1 ? '' : 's'} already in.` : 'Saved. It sorts charges as they come in from the bank.');
            if (applied) onApplied?.();
        } catch (err) {
            setError(err.message || 'Could not save this rule.');
        } finally {
            setSaving(false);
        }
    }

    async function remove(rule) {
        if (!confirm(`Delete the rule for “${rule.match}”? Charges it already sorted stay as they are.`)) return;
        await api.delete(`/api/expense-rules/${rule.id}`);
        setRules((current) => current.filter((r) => r.id !== rule.id));
        if (form.id === rule.id) setForm(emptyRule());
    }

    return (
        <div className="expenses__manager">
            <p className="form-hint">
                Sorts card charges as they come in from the bank: when a charge&rsquo;s name contains the text, it gets the rule&rsquo;s category and project (and name), or is dismissed. The longest matching text wins, so &ldquo;Google Workspace&rdquo; beats &ldquo;Google&rdquo;. Expenses entered by hand are never changed.
            </p>
            <div className="form-panel">
                <h3 className="expenses__manager-title">Rules</h3>
                <div className="expenses__manager-list">
                    {rules === null && <span className="form-hint">Loading&hellip;</span>}
                    {rules?.length === 0 && <span className="form-hint">No rules yet.</span>}
                    {rules?.map((rule) => (
                        <div key={rule.id} className="expenses__manager-item">
                            <span>
                                <strong>{rule.match}</strong>
                                <span className="expenses__rule-summary"> &rarr; {summary(rule, categories, projects, vendors)}</span>
                            </span>
                            <span className="expenses__rule-actions">
                                <button type="button" onClick={() => { setForm({ ...emptyRule(), ...rule, name: rule.name ?? '', category_id: rule.category_id ?? '', project_id: rule.project_id ?? '', vendor_id: rule.vendor_id ?? '' }); setMessage(''); }} title="Edit" aria-label={`Edit the rule for ${rule.match}`} className="icon-btn">
                                    <PencilSimple />
                                </button>
                                <button type="button" onClick={() => remove(rule)} title="Delete" aria-label={`Delete the rule for ${rule.match}`} className="icon-btn icon-btn--danger">
                                    <X />
                                </button>
                            </span>
                        </div>
                    ))}
                </div>
            </div>
            <form onSubmit={submit} className="form-panel">
                <h3 className="expenses__manager-title">{form.id ? `Edit the rule for “${form.match}”` : 'New rule'}</h3>
                {error && <div className="form-message form-message--error form-message--spaced">{error}</div>}
                {message && <div className="form-message form-message--success form-message--spaced">{message}</div>}
                <RuleFields rule={form} onChange={setForm} categories={categories} projects={projects} vendors={vendors} />
                <div className="form-actions form-actions--spaced">
                    {form.id && <Button type="button" variant="secondary" onClick={() => setForm(emptyRule())}>Cancel</Button>}
                    <Button type="submit" variant="confirm" disabled={saving || !form.match.trim()}>{form.id ? 'Save rule' : 'Add rule'}</Button>
                </div>
            </form>
        </div>
    );
}
