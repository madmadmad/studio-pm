import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { DownloadSimple, Paperclip, Trash, X } from '@phosphor-icons/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import Button from '../../Components/Button';
import Badge from '../../Components/Badge';
import Drawer from '../../Components/Drawer';
import EmptyState from '../../Components/EmptyState';
import MetricCard from '../../Components/MetricCard';
import Toggle from '../../Components/Toggle';
import { api } from '../../lib/api';
import { formatCurrency } from '../../lib/format';
import { useReadOnly } from '../../lib/permissions';

// Expenses → Vendors: who the studio pays, and a year's payments to each
// for the CPA's 1099s. Only what was paid from checking (check or ACH)
// counts toward a 1099 -- the card company reports card payments itself --
// and payroll never shows here (employees get W-2s). Built by
// App\Services\Vendors\Vendors1099Report.

const money = (cents) => formatCurrency(cents / 100);
const FORMS = { nec: '1099-NEC', misc: '1099-MISC' };

const FILTERS = [
    { value: 'all', label: 'All' },
    { value: '1099', label: '1099 vendors' },
    { value: 'attention', label: 'Needs attention' },
];

function emptyVendor(name = '') {
    return { name, legal_name: '', email: '', address: '', is_1099: false, form_1099: 'nec', notes: '' };
}

function VendorDrawer({ vendor, year, onClose, onSaved }) {
    const readOnly = useReadOnly();
    const [form, setForm] = useState(() => (vendor.id ? {
        ...emptyVendor(),
        ...Object.fromEntries(['name', 'legal_name', 'email', 'address', 'notes'].map((k) => [k, vendor[k] ?? ''])),
        is_1099: vendor.is_1099,
        form_1099: vendor.form_1099 || 'nec',
    } : emptyVendor(vendor.name)));
    const [hasW9, setHasW9] = useState(!!vendor.has_w9);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    async function submit(e) {
        e.preventDefault();
        setSaving(true);
        setError('');
        try {
            const payload = { ...form, form_1099: form.is_1099 ? form.form_1099 : null };
            const { linked } = vendor.id ? await api.put(`/api/vendors/${vendor.id}`, payload) : await api.post('/api/vendors', payload);
            onSaved(linked);
        } catch (err) {
            setError(err.message || 'Could not save this vendor.');
        } finally {
            setSaving(false);
        }
    }

    async function remove() {
        if (!confirm(`Delete ${vendor.name}? Their expenses stay, without a vendor.`)) return;
        await api.delete(`/api/vendors/${vendor.id}`);
        onSaved(0);
    }

    async function uploadW9(file) {
        if (!file) return;
        const fd = new FormData();
        fd.append('w9', file);
        try {
            await api.postForm(`/api/vendors/${vendor.id}/w9`, fd);
            setHasW9(true);
        } catch (err) {
            setError(err.message || 'Could not upload the W-9.');
        }
    }

    async function removeW9() {
        if (!confirm('Remove this vendor’s W-9?')) return;
        await api.delete(`/api/vendors/${vendor.id}/w9`);
        setHasW9(false);
    }

    return (
        <Drawer
            onClose={() => onClose(hasW9 !== !!vendor.has_w9)}
            actions={vendor.id && !readOnly && (
                <button onClick={remove} title="Delete vendor" aria-label="Delete vendor" className="icon-btn icon-btn--danger drawer__action">
                    <Trash />
                </button>
            )}
        >
            <h2 className="drawer__title">{vendor.id ? vendor.name : 'New vendor'}</h2>
            {vendor.id && (
                <p className="form-hint drawer__section">
                    {year}: {money(vendor.checking_cents)} by check or ACH, {money(vendor.card_cents)} by card
                    {' '}({vendor.expense_count} expense{vendor.expense_count === 1 ? '' : 's'}).
                </p>
            )}
            <form onSubmit={submit}>
                {error && <div className="form-message form-message--error form-message--spaced">{error}</div>}
                <fieldset disabled={readOnly} className="drawer__fieldset">
                    <div className="form-grid">
                        <input required placeholder="Name (as it shows on expenses)" aria-label="Name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className="input form-grid__full" />
                        <input placeholder="Legal name, for the 1099 (if different)" aria-label="Legal name" value={form.legal_name} onChange={(e) => setForm({ ...form, legal_name: e.target.value })} className="input form-grid__full" />
                        <input type="email" placeholder="Email" aria-label="Email" value={form.email} onChange={(e) => setForm({ ...form, email: e.target.value })} className="input form-grid__full" />
                        <textarea rows={3} placeholder="Mailing address" aria-label="Mailing address" value={form.address} onChange={(e) => setForm({ ...form, address: e.target.value })} className="input form-grid__full" />
                        <Toggle checked={form.is_1099} onChange={(is_1099) => setForm({ ...form, is_1099 })} label="Gets a 1099" />
                        <select aria-label="Which 1099" disabled={!form.is_1099} value={form.form_1099} onChange={(e) => setForm({ ...form, form_1099: e.target.value })} className="input">
                            <option value="nec">1099-NEC (contractors, services)</option>
                            <option value="misc">1099-MISC (rent, other)</option>
                        </select>
                        <textarea rows={2} placeholder="Notes" aria-label="Notes" value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} className="input form-grid__full" />
                    </div>
                </fieldset>

                {vendor.id && (
                    <div className="form-panel vendors__w9">
                        <div className="vendors__w9-row">
                            <span>
                                <strong>W-9</strong>{' '}
                                {hasW9 ? <a href={`/expenses/vendors/${vendor.id}/w9`} target="_blank" rel="noopener">View</a> : <span className="form-hint">Not on file</span>}
                            </span>
                            {!readOnly && (
                                <span className="vendors__w9-actions">
                                    <label className="btn btn--secondary btn--sm">
                                        <Paperclip /> {hasW9 ? 'Replace' : 'Upload'}
                                        <input type="file" accept=".pdf,image/*" hidden onChange={(e) => uploadW9(e.target.files[0])} />
                                    </label>
                                    {hasW9 && (
                                        <button type="button" onClick={removeW9} title="Remove W-9" aria-label="Remove W-9" className="icon-btn icon-btn--danger"><X /></button>
                                    )}
                                </span>
                            )}
                        </div>
                        <p className="form-hint">Keep the signed W-9 here; the CPA reads the tax ID from it. It isn&rsquo;t typed into the app.</p>
                    </div>
                )}

                {!readOnly && (
                    <div className="form-actions form-actions--spaced">
                        <Button type="button" variant="secondary" onClick={() => onClose(false)}>Cancel</Button>
                        <Button type="submit" variant="confirm" disabled={saving}>{vendor.id ? 'Save' : 'Add vendor'}</Button>
                    </div>
                )}
            </form>
        </Drawer>
    );
}

export default function Vendors({ year, threshold, vendors, unassigned }) {
    const readOnly = useReadOnly();
    const [filter, setFilter] = useState('all');
    const [open, setOpen] = useState(null);
    const [message, setMessage] = useState('');
    const currentYear = new Date().getFullYear();
    const years = Array.from({ length: currentYear - 2023 }, (_, i) => currentYear - i);

    const shown = vendors.filter((v) => (filter === '1099' ? v.is_1099 : filter === 'attention' ? v.missing_w9 || v.review : v.is_1099 || v.expense_count > 0));
    const needs = vendors.filter((v) => v.needs_1099);
    const missingW9 = vendors.filter((v) => v.missing_w9);
    const review = vendors.filter((v) => v.review);

    function reload() {
        router.reload({ only: ['vendors', 'unassigned'] });
    }

    function saved(linked) {
        setOpen(null);
        setMessage(linked ? `Saved, and linked ${linked} past expense${linked === 1 ? '' : 's'} with that name.` : '');
        reload();
    }

    async function addFrom(row) {
        const { vendor, linked } = await api.post('/api/vendors', { name: row.name });
        setMessage(`Added ${vendor.name}, and linked ${linked} expense${linked === 1 ? '' : 's'}.`);
        reload();
    }

    return (
        <AppLayout>
            <Head title="Vendors" />
            <PageHeader
                back={{ href: '/expenses', label: 'Expenses' }}
                title="Vendors"
                subtitle={`Payments in ${year}. A 1099 is due for ${money(threshold * 100)} or more paid by check or ACH.`}
                actions={(
                    <>
                        <select aria-label="Year" value={year} onChange={(e) => router.get('/expenses/vendors', { year: e.target.value }, { preserveScroll: true })} className="input input--inline">
                            {years.map((y) => <option key={y} value={y}>{y}</option>)}
                        </select>
                        <a href={`/expenses/vendors/1099.csv?year=${year}`} className="btn btn--secondary"><DownloadSimple /> 1099 list for the CPA</a>
                        {!readOnly && <Button onClick={() => setOpen({})}>New vendor</Button>}
                    </>
                )}
            />

            <div className="metric-grid">
                <MetricCard tone="primary" label={`Need a ${year} 1099`} value={String(needs.length)} />
                <MetricCard label="Of those, no W-9 yet" value={String(missingW9.length)} />
                <MetricCard label="Paid that much, not marked for a 1099" value={String(review.length)} />
            </div>

            {message && <div role="status" className="alert alert--success page-section">{message}</div>}

            <div className="filter-bar">
                <div className="filter-bar__pills">
                    {FILTERS.map((f) => (
                        <button key={f.value} onClick={() => setFilter(f.value)} className={`filter-bar__pill${filter === f.value ? ' filter-bar__pill--active' : ''}`}>{f.label}</button>
                    ))}
                </div>
            </div>

            <div className="card card--flush page-section">
                {shown.length === 0 ? (
                    <EmptyState text={vendors.length === 0 ? 'No vendors yet. Add them with New vendor, or from the names below.' : `No vendors to show for ${year}.`} />
                ) : (
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Vendor</th>
                                <th>1099</th>
                                <th className="table__secondary">W-9</th>
                                <th className="table__cell--end">Check / ACH</th>
                                <th className="table__cell--end table__secondary">Card</th>
                            </tr>
                        </thead>
                        <tbody>
                            {shown.map((v) => (
                                <tr key={v.id} onClick={() => setOpen(v)} className="table__row--link">
                                    <td>
                                        {v.name}
                                        {v.legal_name && <div className="table__note">{v.legal_name}</div>}
                                    </td>
                                    <td>
                                        {v.is_1099
                                            ? <Badge tone={v.needs_1099 ? 'primary' : 'neutral'} label={FORMS[v.form_1099] ?? '1099'} title={v.needs_1099 ? `Over the ${year} threshold` : `Under the ${year} threshold`} />
                                            : v.review ? <Badge tone="warning" label="Review" title="Paid over the threshold by check or ACH, but not marked for a 1099" /> : <span className="table__cell--muted">&mdash;</span>}
                                    </td>
                                    <td className="table__secondary">
                                        {v.has_w9 ? 'On file' : v.missing_w9 ? <Badge tone="danger" label="Missing" /> : <span className="table__cell--muted">&mdash;</span>}
                                    </td>
                                    <td className="table__cell--end table__cell--numeric">{money(v.checking_cents)}</td>
                                    <td className="table__cell--end table__cell--numeric table__secondary">{money(v.card_cents)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </div>

            {unassigned.length > 0 && (
                <section className="page-section">
                    <h2 className="section-heading">Paid from checking in {year}, no vendor yet</h2>
                    <p className="form-hint">Add the ones you pay as vendors. Each takes on every expense with its name, from any year.</p>
                    <div className="card card--flush">
                        <table className="table">
                            <tbody>
                                {unassigned.map((row) => (
                                    <tr key={row.name}>
                                        <td>{row.name}<div className="table__note">{row.count} expense{row.count === 1 ? '' : 's'}</div></td>
                                        <td className="table__cell--end table__cell--numeric">{money(row.checking_cents)}</td>
                                        <td className="table__cell--end">
                                            {!readOnly && <Button variant="link-accent" onClick={() => addFrom(row)}>Add as vendor</Button>}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            {open && (
                <VendorDrawer
                    vendor={open}
                    year={year}
                    onClose={(changed) => { setOpen(null); if (changed) reload(); }}
                    onSaved={saved}
                />
            )}
        </AppLayout>
    );
}
