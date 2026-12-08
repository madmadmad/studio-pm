import { Head, router } from '@inertiajs/react';
import { Fragment, useEffect, useMemo, useRef, useState } from 'react';
import { CaretDown, CaretRight, DownloadSimple, Paperclip, PaperclipHorizontal, Trash, X } from '@phosphor-icons/react';
import AppLayout from '../../Layouts/AppLayout';
import Button from '../../Components/Button';
import EmptyState from '../../Components/EmptyState';
import Badge from '../../Components/Badge';
import { ExpenseStatusBadge } from '../../Components/StatusBadges';
import { formatCurrency, formatFileSize, formatShortDate } from '../../lib/format';
import MetricCard from '../../Components/MetricCard';
import { useListMotion } from '../../lib/listMotion';
import { expenseCategoryIcon } from '../../lib/expenseCategoryIcon';
import { api } from '../../lib/api';
import { shrinkImage } from '../../lib/shrinkImage';
import PageHeader from '../../Components/PageHeader';
import Drawer, { DrawerByline, DrawerDate } from '../../Components/Drawer';
import Toggle from '../../Components/Toggle';
import CurrencyInput from '../../Components/CurrencyInput';
import TabToolbar from '../../Components/TabToolbar';
import YearChart from '../../Components/YearChart';
import LoadMore from '../../Components/LoadMore';
import MonthDivider from '../../Components/MonthDivider';
import { useReadOnly } from '../../lib/permissions';
import SettingsSection from '../../Components/SettingsSection';
import ExpenseRules, { emptyRule, saveRule } from '../../Components/ExpenseRules';

// `paidFrom` is the account a new expense starts out paid from (the
// Capital One card).
function emptyForm(paidFrom = '') {
    return {
        name: '',
        amount: '',
        // Money back (a vendor's refund or credit): saved as a negative
        // amount, which takes the cost back off its account.
        is_refund: false,
        currency: 'USD',
        category_id: '',
        project_id: '',
        vendor_id: '',
        is_billable: false,
        markup_percent: '0',
        tax_id: '',
        date: new Date().toISOString().slice(0, 10),
        is_recurring: false,
        recurrence_interval: 'monthly',
        source_label: '',
        paid_from_account_id: paidFrom,
    };
}

function toFormData(form, receiptFile) {
    const fd = new FormData();
    Object.entries(form).forEach(([key, value]) => {
        if (key === 'is_billable' || key === 'is_recurring') {
            fd.append(key, value ? '1' : '0');
        } else if (value !== '' && value !== null && value !== undefined) {
            fd.append(key, value);
        }
    });
    if (receiptFile) fd.append('receipt', receiptFile);
    return fd;
}

function CategoryPill({ category }) {
    if (!category) return <span className="expenses__no-category">&mdash;</span>;
    const Icon = expenseCategoryIcon(category.name);
    return (
        <span className="expenses__category">
            <Icon className="expenses__category-icon" />
            {category.name}
        </span>
    );
}

// The expense categories and taxes, in a drawer opened from the filter
// bar's "Categories & taxes" button.
function CategoryAndTaxManager({ categories, setCategories, taxes, setTaxes }) {
    const [categoryForm, setCategoryForm] = useState({ name: '', color: '#595F64' });
    const [taxForm, setTaxForm] = useState({ name: '', rate: '' });

    async function addCategory(e) {
        e.preventDefault();
        if (!categoryForm.name.trim()) return;
        const created = await api.post('/api/expense-categories', categoryForm);
        setCategories((current) => [...current, created].sort((a, b) => a.name.localeCompare(b.name)));
        setCategoryForm({ name: '', color: '#595F64' });
    }

    async function removeCategory(category) {
        if (!confirm(`Delete the "${category.name}" category?`)) return;
        await api.delete(`/api/expense-categories/${category.id}`);
        setCategories((current) => current.filter((c) => c.id !== category.id));
    }

    async function addTax(e) {
        e.preventDefault();
        if (!taxForm.name.trim() || taxForm.rate === '') return;
        const created = await api.post('/api/taxes', taxForm);
        setTaxes((current) => [...current, created].sort((a, b) => a.name.localeCompare(b.name)));
        setTaxForm({ name: '', rate: '' });
    }

    async function removeTax(tax) {
        if (!confirm(`Delete the "${tax.name}" tax?`)) return;
        await api.delete(`/api/taxes/${tax.id}`);
        setTaxes((current) => current.filter((t) => t.id !== tax.id));
    }

    return (
        <div className="expenses__manager">
            <div className="form-panel">
                <h3 className="expenses__manager-title">Categories</h3>
                <div className="expenses__manager-list">
                    {categories.map((category) => (
                        <div key={category.id} className="expenses__manager-item">
                            <CategoryPill category={category} />
                            <button onClick={() => removeCategory(category)} className="icon-btn icon-btn--danger">
                                <X />
                            </button>
                        </div>
                    ))}
                </div>
                <form onSubmit={addCategory} className="inline-form">
                    <input type="color" value={categoryForm.color} onChange={(e) => setCategoryForm({ ...categoryForm, color: e.target.value })} className="expenses__swatch-input" />
                    <input placeholder="New category" value={categoryForm.name} onChange={(e) => setCategoryForm({ ...categoryForm, name: e.target.value })} className="input inline-form__grow" />
                    <Button type="submit">Add</Button>
                </form>
            </div>
            <div className="form-panel">
                <h3 className="expenses__manager-title">Taxes</h3>
                <div className="expenses__manager-list">
                    {taxes.map((tax) => (
                        <div key={tax.id} className="expenses__manager-item">
                            <span>{tax.name} <span className="expenses__rate">({tax.rate}%)</span></span>
                            <button onClick={() => removeTax(tax)} className="icon-btn icon-btn--danger">
                                <X />
                            </button>
                        </div>
                    ))}
                </div>
                <form onSubmit={addTax} className="inline-form">
                    <input placeholder="Tax name" value={taxForm.name} onChange={(e) => setTaxForm({ ...taxForm, name: e.target.value })} className="input inline-form__grow" />
                    <input type="number" min="0" max="100" step="0.01" placeholder="Rate %" value={taxForm.rate} onChange={(e) => setTaxForm({ ...taxForm, rate: e.target.value })} className="input u-tabular-nums expenses__rate-input" />
                    <Button type="submit">Add</Button>
                </form>
            </div>
        </div>
    );
}

// The expense's receipt, laid out like a task's Files: a panel with the
// paperclip to add (or replace) it, and the file as a row with its
// actions. A newly picked file is saved with the expense, so until then
// it can be taken off again; a saved one opens in a new tab.
function ReceiptPanel({ expense, file, onPick, onClear }) {
    const inputRef = useRef(null);
    const current = file
        ? { name: file.name, meta: `${formatFileSize(file.size)} · Saved with the expense`, pending: true }
        : expense?.receipt_url ? { name: expense.receipt_filename || 'Receipt', meta: 'Attached', url: expense.receipt_url } : null;

    return (
        <SettingsSection
            title="Receipt"
            action={(
                <>
                    <button
                        type="button"
                        onClick={() => inputRef.current.click()}
                        title={current ? 'Replace receipt' : 'Add receipt'}
                        aria-label={current ? 'Replace receipt' : 'Add receipt'}
                        className="icon-btn icon-btn--secondary"
                    >
                        <Paperclip />
                    </button>
                    <input
                        ref={inputRef}
                        type="file"
                        accept="image/*,.pdf"
                        onChange={async (e) => {
                            const picked = e.target.files?.[0] ?? null;
                            e.target.value = '';
                            // A phone photo of a receipt shrinks to a fraction of
                            // its size and stays legible at 2400px; PDFs go up as they are.
                            onPick(picked && await shrinkImage(picked, { maxSide: 2400 }));
                        }}
                        hidden
                    />
                </>
            )}
        >
        <div className="form-panel expenses__receipt">
            {!current ? (
                <EmptyState text="No receipt yet." />
            ) : (
                <div className="task-files__list">
                    <div className="task-files__item">
                        <div className="task-files__info">
                            <div className="task-files__name">{current.name}</div>
                            <div className="task-files__size">{current.meta}</div>
                        </div>
                        <div className="task-files__actions">
                            {current.url && (
                                <a href={current.url} target="_blank" rel="noopener" title="View receipt" className="icon-btn icon-btn--secondary task-files__action">
                                    <DownloadSimple />
                                </a>
                            )}
                            {current.pending && (
                                <button type="button" onClick={onClear} title="Remove" aria-label="Remove" className="icon-btn icon-btn--danger task-files__action">
                                    <X />
                                </button>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </div>
        </SettingsSection>
    );
}

// A split row's client: a company id, '' while unchosen, or NOT_BILLED
// for the share no client pays for (a saved row's null company_id).
const NOT_BILLED = 'not-billed';
const NEW_VENDOR = '__new_vendor__';
let splitKey = 0;
const splitRow = (companyId = '', amount = '') => ({
    key: `split-${++splitKey}`,
    company_id: companyId === null ? NOT_BILLED : companyId ? String(companyId) : '',
    amount: amount === '' ? '' : String(amount),
});

// The saved split a new bill starts from: of the recent ones, a bill of
// the same name with the nearest total -- so the Andersons' Linode bill
// and the main one, both "LINODE . AKAMAI", each start from their own.
function pickLastSplit(lastSplits, name, total) {
    if (!lastSplits.length) return null;
    const sameName = lastSplits.filter((s) => s.name.trim().toLowerCase() === (name || '').trim().toLowerCase());
    const pool = sameName.length ? sameName : lastSplits;
    const amount = parseFloat(total);
    if (!(amount > 0)) return pool[0];
    return pool.reduce((best, s) => (Math.abs(parseFloat(s.amount) - amount) < Math.abs(parseFloat(best.amount) - amount) ? s : best));
}

// A saved split ({ amount, splits }) fitted to a new total: each client's
// share scaled by the same proportion, in whole cents that add up to the
// total exactly (leftover cents to the shares that lost most to rounding).
function scaleSplit(saved, total) {
    const rows = saved.splits.map((s) => ({ company_id: s.company_id, amount: parseFloat(s.amount) }));
    const target = Math.round((parseFloat(total) || 0) * 100);
    const base = rows.reduce((sum, r) => sum + r.amount, 0);
    if (!(target > 0) || !(base > 0)) return rows.map((r) => splitRow(r.company_id, r.amount.toFixed(2)));
    const exact = rows.map((r) => (target * r.amount) / base);
    const cents = exact.map(Math.floor);
    let leftover = target - cents.reduce((a, b) => a + b, 0);
    exact.map((v, i) => ({ i, rem: v - Math.floor(v) })).sort((a, b) => b.rem - a.rem).forEach(({ i }) => {
        if (leftover-- > 0) cents[i] += 1;
    });
    return rows.map((r, i) => splitRow(r.company_id, (cents[i] / 100).toFixed(2)));
}

// "Split across clients": a shared cost (a month's Linode bill) divided
// between the clients it covers, for hosting profitability. A list of
// client and amount, adding up to the expense; "Use last split" fits the
// nearest recent one to this total. A share can be Not billed (servers no
// client pays for). A split cost is never billed. `rows` is null while off.
function SplitPanel({ rows, onChange, total, companies, lastSplit }) {
    const on = rows !== null;
    const sum = (rows || []).reduce((s, r) => s + (parseFloat(r.amount) || 0), 0);
    const left = Math.round(((parseFloat(total) || 0) - sum) * 100) / 100;
    const update = (key, field, value) => onChange(rows.map((r) => (r.key === key ? { ...r, [field]: value } : r)));
    const used = (rows || []).map((r) => r.company_id);

    return (
        <SettingsSection
            title="Split across clients"
            action={(
                <>
                    <Toggle
                        checked={on}
                        onChange={(value) => onChange(value ? (lastSplit ? scaleSplit(lastSplit, total) : [splitRow()]) : null)}
                        label="Split"
                    />
                </>
            )}
        >
        <div className="form-panel expenses__split">
            {!on ? (
                <p className="form-hint">For a shared cost, like one hosting bill covering several clients: each client&rsquo;s share counts against their hosting in the profitability report.</p>
            ) : (
                <>
                    <div className="expenses__split-rows">
                        {rows.map((row) => (
                            <div key={row.key} className="expenses__split-row">
                                <select value={row.company_id} onChange={(e) => update(row.key, 'company_id', e.target.value)} aria-label="Client" className="input">
                                    <option value="">Client&hellip;</option>
                                    <option value={NOT_BILLED} disabled={used.includes(NOT_BILLED) && row.company_id !== NOT_BILLED}>Not billed</option>
                                    {companies.map((c) => (
                                        <option key={c.id} value={c.id} disabled={used.includes(String(c.id)) && row.company_id !== String(c.id)}>{c.name}</option>
                                    ))}
                                </select>
                                <CurrencyInput value={row.amount} onChange={(value) => update(row.key, 'amount', value)} placeholder="Share" aria-label="Share" className="input expenses__split-amount" />
                                <button type="button" onClick={() => onChange(rows.filter((r) => r.key !== row.key))} title="Remove" aria-label="Remove client" className="icon-btn icon-btn--danger">
                                    <X />
                                </button>
                            </div>
                        ))}
                    </div>
                    <div className="expenses__split-foot">
                        <div className="expenses__split-actions">
                            <Button type="button" variant="link-accent" onClick={() => onChange([...rows, splitRow()])}>+ Add client</Button>
                            {lastSplit && <Button type="button" variant="link" onClick={() => onChange(scaleSplit(lastSplit, total))}>Use last split</Button>}
                        </div>
                        <span className={`expenses__split-left${Math.abs(left) > 0.004 ? ' expenses__split-left--off' : ''}`}>
                            {Math.abs(left) > 0.004
                                ? `${formatCurrency(Math.abs(left))} ${left > 0 ? 'left to split' : 'over the total'}`
                                : `${formatCurrency(sum)} split`}
                        </span>
                    </div>
                </>
            )}
        </div>
        </SettingsSection>
    );
}

const STATUS_FILTERS = [
    { value: 'all', label: 'All' },
    { value: 'unbilled', label: 'Unbilled' },
    { value: 'billed', label: 'Billed' },
    { value: 'billed_and_paid', label: 'Paid' },
];

// The list's views. The server does the filtering (App\Services\ExpenseList):
// All, Unbilled and Paid list a few months at a time; Billed -- invoiced,
// waiting on the client -- lists everything.
const MONTHS_STEP = 3;
const SEARCH_DELAY_MS = 300;

// The list's props, which every reload after a change brings back fresh:
// the figures and the chart count every expense.
const LIST_PROPS = ['expenses', 'filters', 'hasEarlier', 'metrics', 'spend', 'hasExpenses'];

// The filters as the page's address: defaults left out.
function addressFor({ status, q, category, months }) {
    const params = {};
    if (status && status !== 'all') params.status = status;
    if (q) params.q = q;
    if (category && category !== 'all') params.category = category;
    if (months && months > MONTHS_STEP) params.months = months;
    return params;
}

// The 'YYYY-MM' an expense is dated in ('' with no date).
function expenseMonth(expense) {
    return expense.date ? String(expense.date).slice(0, 7) : '';
}

// Each month's count and total, over the expenses listed (the server
// lists whole months, so these add up).
function totalsByMonth(expenses) {
    const months = {};
    for (const expense of expenses) {
        const key = expenseMonth(expense);
        months[key] ??= { count: 0, amount: 0 };
        months[key].count += 1;
        months[key].amount += parseFloat(expense.amount) || 0;
    }
    return months;
}

// The year's spending by month for the chart (worked out on the server,
// ExpenseList::yearSpend), split by who carries it: billed to clients and
// the studio's own cost.
const SPEND_SERIES = {
    bars: [
        { key: 'billable', label: 'Billed to clients', tone: 'primary' },
        { key: 'studio', label: 'Studio costs', tone: 'muted' },
    ],
    line: { key: 'total', label: 'Total' },
    ariaLabel: 'Expenses by month',
};

export default function ExpensesIndex({ expenses: expensesProp, filters, hasEarlier, metrics, spend, hasExpenses, categories: categoriesProp, taxes: taxesProp, projects, vendors: vendorsProp = [], draftInvoices, companies = [], lastSplits = [], paymentAccounts = [], defaultPaymentAccountId = '' }) {
    const [expenses, setExpenses] = useState(expensesProp);
    const [categories, setCategories] = useState(categoriesProp);
    const [taxes, setTaxes] = useState(taxesProp);
    const [vendors, setVendors] = useState(vendorsProp);
    useEffect(() => setVendors(vendorsProp), [vendorsProp]);
    const [search, setSearch] = useState(filters.q ?? '');
    const [loading, setLoading] = useState(false);
    const categoryFilter = filters.category;
    const statusFilter = filters.status;
    const [managing, setManaging] = useState(false);
    const [managingRules, setManagingRules] = useState(false);
    // "Always do this for charges like this": a rule saved with a bank
    // charge (null: not asked for).
    const [always, setAlways] = useState(null);
    const rowsRef = useListMotion();
    const [showForm, setShowForm] = useState(false);
    // The expense open in the drawer (null while creating).
    const [editing, setEditing] = useState(null);
    const editingId = editing?.id ?? null;
    // Billed expenses can't be changed (the API refuses) -- they open
    // read-only -- and nothing can be changed by the accountant.
    const readOnly = useReadOnly();
    const editable = !readOnly && (!editing || editing.billing_status === 'unbilled');
    const [form, setForm] = useState(emptyForm(defaultPaymentAccountId));
    const [receiptFile, setReceiptFile] = useState(null);
    const [showAdditional, setShowAdditional] = useState(false);
    const [saving, setSaving] = useState(false);
    const [attachingId, setAttachingId] = useState(null);
    const [error, setError] = useState('');

    useEffect(() => setExpenses(expensesProp), [expensesProp]);
    useEffect(() => setCategories(categoriesProp), [categoriesProp]);
    useEffect(() => setTaxes(taxesProp), [taxesProp]);

    // A new view of the list: the filters into the address, and the list
    // (only) fetched for it.
    function showList(changes) {
        router.get('/expenses', addressFor({ ...filters, ...changes }), {
            only: LIST_PROPS,
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => setLoading(true),
            onFinish: () => setLoading(false),
        });
    }

    // The same view, fresh -- the figures and chart too -- after a change.
    function reloadList() {
        router.reload({ only: LIST_PROPS });
    }

    // Search as you type, a moment after the typing stops.
    const firstSearch = useRef(true);
    useEffect(() => {
        if (firstSearch.current) {
            firstSearch.current = false;
            return undefined;
        }
        const timer = setTimeout(() => showList({ q: search.trim(), months: MONTHS_STEP }), SEARCH_DELAY_MS);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    // Already filtered by the server; newest first, under a heading per month.
    const filtered = expenses;
    const monthTotals = useMemo(() => totalsByMonth(filtered), [filtered]);

    // The open expense's split across clients (null: not split).
    const [split, setSplit] = useState(null);
    const hostingCategoryId = categories.find((c) => c.name.toLowerCase() === 'hosting')?.id;

    function changeCategory(value) {
        setForm({ ...form, category_id: value });
        // A new hosting bill starts from its last split, fitted to its total.
        const lastSplit = pickLastSplit(lastSplits, form.name, form.amount);
        if (!editing && split === null && lastSplit && String(value) === String(hostingCategoryId)) {
            setSplit(scaleSplit(lastSplit, form.amount));
        }
    }

    // A vendor added from the form: named (the expense's name to start),
    // added to the list, and picked.
    async function addVendor() {
        const name = window.prompt('New vendor’s name', form.name);
        if (!name?.trim()) return;
        try {
            const { vendor } = await api.post('/api/vendors', { name: name.trim() });
            setVendors((current) => [...current, vendor].sort((a, b) => a.name.localeCompare(b.name)));
            setForm((current) => ({ ...current, vendor_id: vendor.id }));
        } catch (err) {
            setError(err.message || 'Could not add the vendor.');
        }
    }

    function startCreate() {
        setAlways(null);
        setEditing(null);
        setSplit(null);
        setForm(emptyForm(defaultPaymentAccountId));
        setReceiptFile(null);
        setError('');
        setShowForm(true);
    }

    function startEdit(expense) {
        setAlways(null);
        setEditing(expense);
        setSplit(expense.splits?.length ? expense.splits.map((s) => splitRow(s.company_id, parseFloat(s.amount).toFixed(2))) : null);
        setForm({
            name: expense.name,
            amount: String(Math.abs(parseFloat(expense.amount))),
            is_refund: parseFloat(expense.amount) < 0,
            currency: expense.currency,
            category_id: expense.category_id ?? '',
            project_id: expense.project_id ?? '',
            vendor_id: expense.vendor_id ?? '',
            is_billable: expense.is_billable,
            markup_percent: expense.markup_percent,
            tax_id: expense.tax_id ?? '',
            date: expense.date?.slice(0, 10) ?? '', // a date input takes YYYY-MM-DD, not the full timestamp
            is_recurring: expense.is_recurring,
            recurrence_interval: expense.recurrence_interval ?? 'monthly',
            source_label: expense.source_label ?? '',
            paid_from_account_id: expense.paid_from_account_id ?? defaultPaymentAccountId,
        });
        setReceiptFile(null);
        setError('');
        setShowForm(true);
    }

    function cancel() {
        setAlways(null);
        setShowForm(false);
        setEditing(null);
        setForm(emptyForm(defaultPaymentAccountId));
        setReceiptFile(null);
        setError('');
    }

    async function submit(e) {
        e.preventDefault();
        if (form.is_billable && !form.project_id && split === null) {
            setError('A billable expense must be tied to a project.');
            return;
        }
        if (split !== null && split.some((r) => !r.company_id || !(parseFloat(r.amount) > 0))) {
            setError('Each row in the split needs a client (or Not billed) and a share.');
            return;
        }
        setSaving(true);
        setError('');
        try {
            const { is_refund: isRefund, ...fields } = form;
            const amount = Math.abs(parseFloat(fields.amount)) * (isRefund ? -1 : 1);
            const payload = { ...fields, amount, is_billable: isRefund || split !== null ? false : fields.is_billable };
            const fd = toFormData(payload, receiptFile);
            // Sent even when empty, so taking a vendor off sticks.
            fd.set('vendor_id', form.vendor_id || '');
            // Sent when split, and to clear one that was.
            if (split !== null || editing?.splits?.length) {
                fd.append('splits', JSON.stringify((split || []).map((r) => ({ company_id: r.company_id === NOT_BILLED ? null : Number(r.company_id), amount: parseFloat(r.amount) }))));
            }
            if (editingId) {
                fd.append('_method', 'put');
                const updated = await api.postForm(`/api/expenses/${editingId}`, fd);
                setExpenses((current) => current.map((x) => (x.id === editingId ? updated : x)));
                // Its rule, from what was just saved: charges like it to come
                // (and any waiting) are sorted the same way.
                if (always?.match.trim()) {
                    await saveRule({
                        ...emptyRule(always.match.trim()),
                        name: form.name !== editing.name ? form.name : '',
                        category_id: form.category_id,
                        project_id: form.project_id,
                        vendor_id: form.vendor_id,
                        is_billable: form.is_billable && split === null,
                    });
                }
            } else {
                const created = await api.postForm('/api/expenses', fd);
                setExpenses((current) => [created, ...current]);
            }
            cancel();
            reloadList();
        } catch (err) {
            setError(err.message || 'Could not save this expense.');
        } finally {
            setSaving(false);
        }
    }

    async function remove(expense) {
        if (!confirm(`Delete "${expense.name}"? This can't be undone.`)) return;
        try {
            await api.delete(`/api/expenses/${expense.id}`);
            setExpenses((current) => current.filter((x) => x.id !== expense.id));
            if (expense.id === editingId) cancel();
            reloadList();
        } catch (err) {
            alert(err.message || 'Could not delete this expense.');
        }
    }

    async function attach(expense, invoiceId) {
        if (!invoiceId) return;
        setAttachingId(expense.id);
        try {
            const updated = await api.post(`/api/expenses/${expense.id}/attach-to-invoice`, { invoice_id: invoiceId });
            setExpenses((current) => current.map((x) => (x.id === expense.id ? updated : x)));
            reloadList();
        } catch (err) {
            alert(err.message || 'Could not attach this expense.');
        } finally {
            setAttachingId(null);
        }
    }

    async function detach(expense) {
        if (!confirm('Detach this expense from its invoice? It will go back to unbilled.')) return;
        try {
            const updated = await api.post(`/api/expenses/${expense.id}/detach-from-invoice`);
            setExpenses((current) => current.map((x) => (x.id === expense.id ? updated : x)));
            reloadList();
        } catch (err) {
            alert(err.message || 'Could not detach this expense.');
        }
    }

    const projectById = useMemo(() => Object.fromEntries(projects.map((p) => [p.id, p])), [projects]);

    return (
        <AppLayout>
            <Head title="Expenses" />
            <PageHeader
                title="Expenses"
                actions={!readOnly && (
                    <>
                        <Button variant="secondary" onClick={() => router.visit('/expenses/vendors')}>
                            Vendors
                        </Button>
                        <Button variant="secondary" onClick={() => setManagingRules(true)}>
                            Rules
                        </Button>
                        <Button variant="secondary" onClick={() => setManaging(true)}>
                            Categories &amp; taxes
                        </Button>
                    </>
                )}
            />

            <div className="metric-grid">
                <MetricCard tone="primary" label={`Spent this month (${metrics.month.count})`} value={formatCurrency(metrics.month.amount)} />
                <MetricCard label={`Spent this year (${metrics.year.count})`} value={formatCurrency(metrics.year.amount)} />
                <MetricCard label={`Ready to bill (${metrics.ready.count})`} value={formatCurrency(metrics.ready.amount)} />
                <MetricCard label={`Billed, awaiting payment (${metrics.billed.count})`} value={formatCurrency(metrics.billed.amount)} />
            </div>

            <YearChart months={spend.months} year={spend.year} series={SPEND_SERIES} />

            <div className="filter-bar">
                <input
                    type="search"
                    placeholder="Search"
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    aria-label="Search expenses"
                    className="input filter-bar__search"
                />
                <select
                    value={categoryFilter}
                    onChange={(e) => showList({ category: e.target.value, months: MONTHS_STEP })}
                    aria-label="Category"
                    className="input input--inline"
                >
                    <option value="all">All categories</option>
                    <option value="uncategorized">Uncategorized</option>
                    {categories.map((c) => <option key={c.id} value={String(c.id)}>{c.name}</option>)}
                </select>
                <div className="filter-bar__pills">
                    {STATUS_FILTERS.map((f) => (
                        <button
                            key={f.value}
                            onClick={() => showList({ status: f.value, months: MONTHS_STEP })}
                            className={`filter-bar__pill${statusFilter === f.value ? ' filter-bar__pill--active' : ''}`}
                        >
                            {f.label}
                        </button>
                    ))}
                </div>
            </div>

            {managing && (
                <Drawer onClose={() => setManaging(false)}>
                    <h2 className="drawer__title">Categories &amp; taxes</h2>
                    <CategoryAndTaxManager categories={categories} setCategories={setCategories} taxes={taxes} setTaxes={setTaxes} />
                </Drawer>
            )}

            {managingRules && (
                <Drawer onClose={() => setManagingRules(false)}>
                    <h2 className="drawer__title">Rules for bank charges</h2>
                    <ExpenseRules categories={categories} projects={projects} vendors={vendors} onApplied={reloadList} />
                </Drawer>
            )}

            {showForm && (
                <Drawer
                    onClose={cancel}
                    actions={editing && editable && (
                        <button onClick={() => remove(editing)} title="Delete expense" aria-label="Delete expense" className="icon-btn icon-btn--danger drawer__action">
                            <Trash />
                        </button>
                    )}
                >
                    {editing && (
                        <DrawerByline>
                            <DrawerDate label="Created" date={editing.created_at} />
                            <ExpenseStatusBadge expense={editing} />
                        </DrawerByline>
                    )}
                    <h2 className="drawer__title">{editing ? editing.name : 'New expense'}</h2>
                    {!editable && !readOnly && (
                        <p className="form-hint drawer__section">
                            Billed expenses can't be edited. Detach it from its invoice first.
                        </p>
                    )}
                    <form onSubmit={submit}>
                        {error && <div className="form-message form-message--error form-message--spaced">{error}</div>}
                        <fieldset disabled={!editable} className="drawer__fieldset">
                            <div className="form-grid">
                                <input required placeholder="Name" value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} className="input form-grid__full" />
                                <select value={form.category_id} onChange={(e) => changeCategory(e.target.value)} className="input">
                                    <option value="">Category&hellip;</option>
                                    {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                                <input required type="number" min="0.01" step="0.01" placeholder="Amount" value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} className="input u-tabular-nums" />
                                <select value={form.tax_id} onChange={(e) => setForm({ ...form, tax_id: e.target.value })} className="input">
                                    <option value="">No tax</option>
                                    {taxes.map((t) => <option key={t.id} value={t.id}>{t.name} ({t.rate}%)</option>)}
                                </select>
                                <input required type="date" value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} className="input" />
                                {/* Card or bank: a card payment from checking is a transfer, not an expense. */}
                                <select aria-label="Paid from" value={form.paid_from_account_id} onChange={(e) => setForm({ ...form, paid_from_account_id: e.target.value })} className="input form-grid__full">
                                    {/* Payroll Clearing only for a pay run imported from Bonsai that already uses it; a pay run now is Bookkeeping's Payroll entry. */}
                                    {paymentAccounts
                                        .filter((a) => a.system_key !== 'payroll_clearing' || a.id === editing?.paid_from_account_id)
                                        .map((a) => <option key={a.id} value={a.id}>Paid from {a.name}</option>)}
                                </select>

                                {/* Who was paid: for the 1099 list (Expenses → Vendors). */}
                                <select
                                    aria-label="Vendor"
                                    value={form.vendor_id}
                                    onChange={(e) => (e.target.value === NEW_VENDOR ? addVendor() : setForm({ ...form, vendor_id: e.target.value }))}
                                    className="input form-grid__full"
                                >
                                    <option value="">No vendor</option>
                                    {vendors.map((v) => <option key={v.id} value={v.id}>{v.name}{v.is_1099 ? ' (1099)' : ''}</option>)}
                                    <option value={NEW_VENDOR}>+ New vendor&hellip;</option>
                                </select>

                                <select value={form.project_id} onChange={(e) => setForm({ ...form, project_id: e.target.value })} className="input form-grid__full">
                                    <option value="">No project</option>
                                    {projects.map((p) => <option key={p.id} value={p.id}>{p.client ? `${p.name} (${p.client})` : p.name}</option>)}
                                </select>

                                <Toggle
                                    checked={form.is_refund}
                                    onChange={(is_refund) => {
                                        setForm({ ...form, is_refund, is_billable: is_refund ? false : form.is_billable });
                                        if (is_refund) setSplit(null);
                                    }}
                                    label="Refund or credit (money back)"
                                    className="form-grid__full"
                                />
                                <Toggle checked={form.is_billable && split === null} disabled={split !== null || form.is_refund} onChange={(is_billable) => setForm({ ...form, is_billable })} label="Billable to project" />
                                <input
                                    type="number" min="0" step="0.01" placeholder="Markup %"
                                    value={form.markup_percent}
                                    disabled={!form.is_billable}
                                    onChange={(e) => setForm({ ...form, markup_percent: e.target.value })}
                                    className="input u-tabular-nums"
                                />

                            </div>

                            {!form.is_refund && <SplitPanel rows={split} onChange={setSplit} total={form.amount} companies={companies} lastSplit={pickLastSplit(lastSplits.filter((s) => s.id !== editing?.id), form.name, form.amount)} />}

                            <ReceiptPanel
                                expense={editing}
                                file={receiptFile}
                                onPick={setReceiptFile}
                                onClear={() => setReceiptFile(null)}
                            />

                            <button type="button" onClick={() => setShowAdditional((o) => !o)} className="disclosure expenses__more">
                                {showAdditional ? <CaretDown size={14} /> : <CaretRight size={14} />}
                                Additional fields
                            </button>
                            {/* Read-only (billed) shows them open -- the toggle is disabled with the rest. */}
                            {(showAdditional || !editable) && (
                                <div className="form-grid">
                                    <select value={form.currency} onChange={(e) => setForm({ ...form, currency: e.target.value })} className="input">
                                        <option value="USD">USD</option>
                                        <option value="CAD">CAD</option>
                                        <option value="EUR">EUR</option>
                                        <option value="GBP">GBP</option>
                                    </select>
                                    <input placeholder="Source label (e.g. bank/card name)" value={form.source_label} onChange={(e) => setForm({ ...form, source_label: e.target.value })} className="input" />
                                    <Toggle checked={form.is_recurring} onChange={(is_recurring) => setForm({ ...form, is_recurring })} label="Recurring expense" />
                                    <select
                                        value={form.recurrence_interval}
                                        disabled={!form.is_recurring}
                                        onChange={(e) => setForm({ ...form, recurrence_interval: e.target.value })}
                                        className="input"
                                    >
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="quarterly">Quarterly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                </div>
                            )}
                        </fieldset>

                        {/* A charge from the bank: sort the ones like it the same way from now on. */}
                        {editable && editing?.plaid_transaction_id && !editing.plaid_matched && parseFloat(form.amount) > 0 && !form.is_refund && (
                            <div className="expenses__always">
                                <Toggle
                                    checked={always !== null}
                                    onChange={(on) => setAlways(on ? { match: editing.name } : null)}
                                    label="Always do this for charges like this"
                                />
                                {always !== null && (
                                    <div className="form-grid">
                                        <input
                                            required
                                            aria-label="For charges whose name contains"
                                            placeholder="For charges whose name contains…"
                                            value={always.match}
                                            onChange={(e) => setAlways({ match: e.target.value })}
                                            className="input form-grid__full"
                                        />
                                        <p className="form-hint form-grid__full">
                                            Saves a rule: new charges whose name contains this get this expense&rsquo;s category and project{form.is_billable && split === null ? ' (billable)' : ''}{form.name !== editing.name ? ` and the name “${form.name}”` : ''}. Change it any time under Rules.
                                        </p>
                                    </div>
                                )}
                            </div>
                        )}

                        {editable && (
                            <div className="form-actions form-actions--spaced">
                                <Button type="button" variant="secondary" onClick={cancel}>Cancel</Button>
                                <Button type="submit" variant="confirm" disabled={saving}>{editing ? 'Save' : 'Add expense'}</Button>
                            </div>
                        )}
                    </form>
                </Drawer>
            )}

            {/* The add action, directly above the list it adds to. */}
            {!readOnly && <TabToolbar addLabel="New expense" onAdd={startCreate} />}
            <div className="card card--flush">
                {filtered.length === 0 ? (
                    <EmptyState text={!hasExpenses ? 'No expenses yet.' : 'No expenses match these filters.'} />
                ) : (
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th className="table__secondary">Project</th>
                                <th className="table__secondary">Date</th>
                                <th className="table__secondary">Category</th>
                                <th>Status</th>
                                <th className="table__cell--end">Amount</th>
                                <th className="table__secondary"></th>
                            </tr>
                        </thead>
                        <tbody ref={rowsRef}>
                            {filtered.map((expense, index) => {
                                const projectDraftInvoices = draftInvoices.filter((inv) => inv.project_id === expense.project_id);
                                const month = expenseMonth(expense);
                                const newMonth = index === 0 || expenseMonth(filtered[index - 1]) !== month;
                                return (
                                    <Fragment key={expense.id}>
                                        {newMonth && (
                                            <MonthDivider month={month} colSpan={7}>
                                                {monthTotals[month].count} {monthTotals[month].count === 1 ? 'expense' : 'expenses'} &middot; <strong>{formatCurrency(monthTotals[month].amount)}</strong>
                                            </MonthDivider>
                                        )}
                                        <tr onClick={() => startEdit(expense)} className="table__row--top table__row--link">
                                            <td>
                                                <div className="expenses__name">
                                                    {expense.name}
                                                    {expense.receipt_url && (
                                                        <a href={expense.receipt_url} target="_blank" rel="noopener" title="View receipt" onClick={(e) => e.stopPropagation()} className="icon-btn icon-btn--secondary">
                                                            <PaperclipHorizontal />
                                                        </a>
                                                    )}
                                                </div>
                                                <div className="table__note">
                                                    {expense.splits?.length
                                                        ? `Split across ${expense.splits.length} client${expense.splits.length === 1 ? '' : 's'}`
                                                        : expense.is_billable ? 'Billable' : 'Not billable'}
                                                    {expense.source_label ? ` · ${expense.source_label}` : ''}
                                                </div>
                                            </td>
                                            <td className="table__cell--muted table__secondary">{projectById[expense.project_id]?.name ?? '—'}</td>
                                            <td className="table__secondary">{formatShortDate(expense.date)}</td>
                                            <td className="table__secondary"><CategoryPill category={expense.category} /></td>
                                            <td><ExpenseStatusBadge expense={expense} /></td>
                                            <td className="table__cell--end table__cell--numeric">{formatCurrency(expense.amount)}</td>
                                            {/* On a phone the row opens the drawer instead. */}
                                            <td className="table__cell--end table__secondary">
                                                {/* Controls in the row act on their own, without opening the drawer. */}
                                                <div className="table__actions" onClick={(e) => e.stopPropagation()}>
                                                    {!readOnly && expense.billing_status === 'unbilled' && expense.is_billable && projectDraftInvoices.length > 0 && (
                                                        <select
                                                            disabled={attachingId === expense.id}
                                                            defaultValue=""
                                                            onChange={(e) => attach(expense, e.target.value)}
                                                            className="expenses__attach"
                                                        >
                                                            <option value="" disabled>Attach to invoice&hellip;</option>
                                                            {projectDraftInvoices.map((inv) => (
                                                                <option key={inv.id} value={inv.id}>Invoice #{inv.invoice_number}</option>
                                                            ))}
                                                        </select>
                                                    )}
                                                    {!readOnly && expense.billing_status === 'billed' && (
                                                        <button onClick={() => detach(expense)} className="text-action text-action--xs text-action--underline">Detach</button>
                                                    )}
                                                    {!readOnly && expense.billing_status === 'unbilled' && (
                                                        <button onClick={() => remove(expense)} title="Delete" className="icon-btn icon-btn--danger">
                                                            <Trash />
                                                        </button>
                                                    )}
                                                    {/* The keyboard way in; the row's own click does the same. */}
                                                    <button onClick={() => startEdit(expense)} title="Open expense" aria-label="Open expense" className="row-action">
                                                        <CaretRight size={14} weight="bold" />
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    </Fragment>
                                );
                            })}
                        </tbody>
                    </table>
                )}
            </div>
            {hasEarlier && (
                <LoadMore label="Show earlier months" loading={loading} onClick={() => showList({ months: filters.months + MONTHS_STEP })} />
            )}
        </AppLayout>
    );
}
