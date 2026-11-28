import { Head, router, usePage } from '@inertiajs/react';
import { X } from '@phosphor-icons/react';
import { useEffect, useRef, useState } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import Button from '../../Components/Button';
import { api } from '../../lib/api';
import PageHeader from '../../Components/PageHeader';
import AutoResizeTextarea from '../../Components/AutoResizeTextarea';
import BankFeeds from '../../Components/BankFeeds';
import RichTextEditor from '../../Components/RichTextEditor';
import SettingsSection from '../../Components/SettingsSection';
import { toRichText } from '../../lib/richText';
import { formatDate } from '../../lib/format';
import TabBar from '../../Components/TabBar';
import { useRememberedTab } from '../../lib/useRememberedTab';

// What invoices can be for beyond project work (Hosting...): added and
// removed here, saved as you go. Removing one leaves its invoices as
// project work.
function InvoiceCategories() {
    const [categories, setCategories] = useState(usePage().props.invoiceCategories || []);
    const [name, setName] = useState('');
    const [error, setError] = useState('');

    async function add(e) {
        e.preventDefault();
        if (!name.trim()) return;
        setError('');
        try {
            const created = await api.post('/api/invoice-categories', { name: name.trim() });
            setCategories((current) => [...current, created].sort((a, b) => a.name.localeCompare(b.name)));
            setName('');
        } catch (err) {
            setError(err.errors?.name?.[0] || err.message);
        }
    }

    async function remove(category) {
        if (!confirm(`Remove the "${category.name}" category? Its invoices become project work.`)) return;
        await api.delete(`/api/invoice-categories/${category.id}`);
        setCategories((current) => current.filter((c) => c.id !== category.id));
    }

    return (
        <SettingsSection
            title="Invoice categories"
            description={<>For invoices that aren&rsquo;t project work, like hosting. They need no project, stay off the project boards, and add up by year in Bookkeeping&rsquo;s Invoices by category report.</>}
        >
        <form onSubmit={add} className="card card--padded form-stack settings__card">
            <div className="settings__categories">
                <div className="settings__category settings__category--fixed">Project work <span className="settings__category-note">every other invoice</span></div>
                {categories.map((category) => (
                    <div key={category.id} className="settings__category">
                        {category.name}
                        <button type="button" onClick={() => remove(category)} title={`Remove ${category.name}`} aria-label={`Remove ${category.name}`} className="icon-btn icon-btn--danger">
                            <X />
                        </button>
                    </div>
                ))}
            </div>
            <div className="inline-form">
                <input placeholder="New category, e.g. Maintenance" value={name} onChange={(e) => setName(e.target.value)} aria-label="New category" className="input inline-form__grow" />
                <Button type="submit" variant="secondary">Add</Button>
            </div>
            {error && <div className="form-error">{error}</div>}
        </form>
        </SettingsSection>
    );
}

// How long after the last move in the color picker a tag's color saves.
const COLOR_SAVE_AFTER_MS = 500;

// One tag in the list: its color (a swatch opening the system picker,
// saved a moment after picking stops), its name (renamed in place, saved
// on Enter or leaving the field), its project count and remove.
function TagRow({ tag, onSaved, onRemove }) {
    const [name, setName] = useState(tag.name);
    const [color, setColor] = useState(tag.color);
    const [error, setError] = useState('');
    const timer = useRef(null);
    useEffect(() => () => clearTimeout(timer.current), []);

    async function save(changes) {
        setError('');
        try {
            onSaved(await api.patch(`/api/tags/${tag.id}`, changes));
        } catch (err) {
            setError(err.errors?.name?.[0] || err.message);
            setName(tag.name);
        }
    }

    function rename() {
        const next = name.trim();
        if (!next) { setName(tag.name); return; }
        if (next !== tag.name) save({ name: next });
    }

    function pick(raw) {
        const next = raw.toUpperCase();
        setColor(next);
        clearTimeout(timer.current);
        timer.current = setTimeout(() => save({ color: next }), COLOR_SAVE_AFTER_MS);
    }

    const count = tag.projects_count ?? 0;
    return (
        <>
            <div className="tag-setting" style={{ '--tag-color': color }}>
                <label className="tag-setting__swatch" title="Change color">
                    <input type="color" value={color} onChange={(e) => pick(e.target.value)} aria-label={`Change the color of "${tag.name}"`} />
                </label>
                <input
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    onBlur={rename}
                    onKeyDown={(e) => { if (e.key === 'Enter') { e.preventDefault(); e.currentTarget.blur(); } }}
                    aria-label={`Rename "${tag.name}"`}
                    className="tag-setting__name"
                />
                <span className="tag-setting__count">{count} {count === 1 ? 'project' : 'projects'}</span>
                <button type="button" onClick={() => onRemove(tag)} title={`Remove ${tag.name}`} aria-label={`Remove ${tag.name}`} className="icon-btn icon-btn--danger">
                    <X />
                </button>
            </div>
            {error && <div className="form-error">{error}</div>}
        </>
    );
}

// Project tags (Brand, Website...): added, renamed, recolored and removed
// here, saved as you go. A project can have any number, picked in its
// settings; they filter the Projects list and don't touch the books.
function ProjectTagSettings() {
    const [tags, setTags] = useState(usePage().props.tags || []);
    const [name, setName] = useState('');
    const [error, setError] = useState('');
    const sorted = (list) => [...list].sort((a, b) => a.name.localeCompare(b.name));

    async function add(e) {
        e.preventDefault();
        if (!name.trim()) return;
        setError('');
        try {
            const created = await api.post('/api/tags', { name: name.trim() });
            setTags((current) => sorted([...current, { ...created, projects_count: 0 }]));
            setName('');
        } catch (err) {
            setError(err.errors?.name?.[0] || err.message);
        }
    }

    async function remove(tag) {
        const count = tag.projects_count ?? 0;
        const note = count ? ` It comes off ${count} ${count === 1 ? 'project' : 'projects'}.` : '';
        if (!confirm(`Remove the "${tag.name}" tag?${note}`)) return;
        await api.delete(`/api/tags/${tag.id}`);
        setTags((current) => current.filter((t) => t.id !== tag.id));
    }

    function saved(tag) {
        setTags((current) => sorted(current.map((t) => (t.id === tag.id ? { ...t, ...tag } : t))));
    }

    return (
        <SettingsSection
            title="Project tags"
            description={<>For sorting projects by the kind of work, like Brand or Website. A project can have several, chosen in its settings, and the Projects list filters by them. Tags don&rsquo;t change the books: what an invoice counts as is its category.</>}
        >
        <form onSubmit={add} className="card card--padded form-stack settings__card">
            {tags.length > 0 && (
                <div className="settings__categories">
                    {tags.map((tag) => <TagRow key={tag.id} tag={tag} onSaved={saved} onRemove={remove} />)}
                </div>
            )}
            <div className="inline-form">
                <input placeholder="New tag, e.g. Packaging" value={name} onChange={(e) => setName(e.target.value)} aria-label="New tag" className="input inline-form__grow" />
                <Button type="submit" variant="secondary">Add</Button>
            </div>
            {error && <div className="form-error">{error}</div>}
        </form>
        </SettingsSection>
    );
}

// One settings section: its heading and what it's for, then a card with
// its fields and a Save for the studio profile.
function SettingsCard({ id, title, description, onSubmit, saving, saved, children }) {
    return (
        <SettingsSection title={title} description={description}>
            <form onSubmit={(e) => onSubmit(e, id)} className="card card--padded form-stack settings__card">
                {children}
                <div className="form-actions form-stack__footer">
                    {saved === id && <span className="form-message form-message--success">Saved</span>}
                    <Button type="submit" variant="confirm" disabled={saving}>
                        Save
                    </Button>
                </div>
            </form>
        </SettingsSection>
    );
}

// Every notification email's wording (new message, invites, password
// reset...), one at a time: pick the email, edit its subject, heading,
// message, button and note. :placeholders are listed for each; Reset
// puts back the default. Saved with the rest of the profile, keeping only
// what differs from the default.
function NotificationEmails({ definitions, templates, onChange }) {
    const keys = Object.keys(definitions);
    const [key, setKey] = useState(keys[0]);
    const definition = definitions[key];
    const fields = templates[key];
    const isDefault = Object.keys(definition.defaults).every((field) => fields[field] === definition.defaults[field]);

    function set(field, value) {
        onChange({ ...templates, [key]: { ...fields, [field]: value } });
    }

    return (
        <>
            <div className="settings__email-pick">
                <select value={key} onChange={(e) => setKey(e.target.value)} aria-label="Email" className="input">
                    {keys.map((k) => <option key={k} value={k}>{definitions[k].label}</option>)}
                </select>
                <span className="settings__category-note">To: {definition.audience}</span>
            </div>
            <p className="form-hint">
                Fills in: {definition.placeholders.map((p, i) => <span key={p}>{i > 0 && ', '}<code>:{p}</code></span>)}
            </p>
            <label className="section-label section-label--tight form-stack__break" htmlFor="email-subject">Subject</label>
            <input id="email-subject" value={fields.subject} onChange={(e) => set('subject', e.target.value)} className="input" />
            <label className="section-label section-label--tight form-stack__break" htmlFor="email-heading">Heading</label>
            <input id="email-heading" value={fields.heading} onChange={(e) => set('heading', e.target.value)} placeholder="No heading" className="input" />
            <label className="section-label section-label--tight form-stack__break" htmlFor="email-message">Message</label>
            <AutoResizeTextarea id="email-message" value={fields.message} onChange={(e) => set('message', e.target.value)} rows={3} className="input" />
            <label className="section-label section-label--tight form-stack__break" htmlFor="email-button">Button</label>
            <input id="email-button" value={fields.button} onChange={(e) => set('button', e.target.value)} className="input" />
            <label className="section-label section-label--tight form-stack__break" htmlFor="email-note">Note below the button</label>
            <AutoResizeTextarea id="email-note" value={fields.note} onChange={(e) => set('note', e.target.value)} placeholder="No note" rows={2} className="input" />
            {!isDefault && (
                <div>
                    <button type="button" onClick={() => onChange({ ...templates, [key]: { ...definition.defaults } })} className="text-action text-action--xs">
                        Reset {definition.label.toLowerCase()} to the default
                    </button>
                </div>
            )}
        </>
    );
}

// The studio's logo, in its two versions -- each shown on the background it's
// for, with Upload (SVG or PNG) and, once one's uploaded, Use default. It
// replaces the logo everywhere: sidebar, sign-in, public invoice and
// proposal pages, emails and PDFs. Saves as soon as a file is picked.
function StudioLogo({ initial }) {
    const [logos, setLogos] = useState(initial);
    const [busy, setBusy] = useState(null);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');

    async function run(variant, task) {
        setBusy(variant);
        setError('');
        setMessage('');
        try {
            const result = await task();
            setLogos(result);
            if (result.warning) setMessage(result.warning);
            // The sidebar's logo comes from the shared props.
            router.reload({ only: ['branding'] });
        } catch (err) {
            setError(err.message || 'Could not update the logo.');
        } finally {
            setBusy(null);
        }
    }

    function upload(variant, file) {
        if (!file) return;
        const fd = new FormData();
        fd.append('logo', file);
        run(variant, () => api.postForm(`/api/studio-profile/logo/${variant}`, fd));
    }

    const versions = [
        { variant: 'light', label: 'For light backgrounds', src: logos.logo, custom: logos.custom_light },
        { variant: 'dark', label: 'For dark backgrounds', src: logos.logo_dark, custom: logos.custom_dark },
    ];

    return (
        <SettingsSection
            title="Logo"
            description="Used across the app, on sign-in screens, client links, emails and PDFs. Upload an SVG or PNG; the dark-background version is the one for dark mode."
        >
        <div className="card card--padded form-stack settings__card">
            <div className="settings__logos">
                {versions.map((v) => (
                    <div key={v.variant} className="settings__logo">
                        <div className={`settings__logo-preview settings__logo-preview--${v.variant}`}>
                            <img src={v.src} alt="" />
                        </div>
                        <div className="settings__logo-label">{v.label}</div>
                        <div className="settings__logo-actions">
                            <label className={`btn btn--secondary settings__upload${busy ? ' settings__upload--busy' : ''}`}>
                                {busy === v.variant ? 'Uploading…' : 'Upload'}
                                <input
                                    type="file"
                                    accept=".svg,.png,image/svg+xml,image/png"
                                    disabled={busy !== null}
                                    onChange={(e) => { upload(v.variant, e.target.files[0]); e.target.value = ''; }}
                                    hidden
                                />
                            </label>
                            {v.custom && (
                                <button type="button" disabled={busy !== null} onClick={() => run(v.variant, () => api.delete(`/api/studio-profile/logo/${v.variant}`))} className="text-action text-action--xs">
                                    Use default
                                </button>
                            )}
                        </div>
                    </div>
                ))}
            </div>
            {message && <div className="form-hint">{message}</div>}
            {error && <div className="form-error">{error}</div>}
        </div>
        </SettingsSection>
    );
}

// The contract every proposal links to (a PDF): accepting a proposal is
// agreeing to it. A new upload applies to proposals sent from then on;
// those already sent keep the version their client got.
function StudioContract({ initial }) {
    const [contract, setContract] = useState(initial);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    async function run(task) {
        setBusy(true);
        setError('');
        try {
            setContract(await task());
        } catch (err) {
            setError(err.message || 'Could not update the contract.');
        } finally {
            setBusy(false);
        }
    }

    function upload(file) {
        if (!file) return;
        const fd = new FormData();
        fd.append('contract', file);
        run(() => api.postForm('/api/studio-profile/contract', fd));
    }

    return (
        <SettingsSection
            title="Contract"
            description={<>Every proposal links to this PDF, with a line saying that accepting the proposal is agreeing to its terms. Uploading a new version applies to proposals sent from then on; proposals already sent keep the version their client was sent.</>}
        >
        <div className="card card--padded form-stack settings__card">
            {contract.has_contract ? (
                <div className="settings__contract">
                    <a href="/settings/contract" target="_blank" rel="noopener" className="settings__contract-name">{contract.contract_filename || 'Contract.pdf'}</a>
                    {contract.contract_updated_at && <span className="form-hint">Uploaded {formatDate(contract.contract_updated_at)}</span>}
                </div>
            ) : (
                <div className="form-hint">No contract yet: proposals don&rsquo;t link to one.</div>
            )}
            <div className="settings__logo-actions">
                <label className={`btn btn--secondary settings__upload${busy ? ' settings__upload--busy' : ''}`}>
                    {busy ? 'Uploading…' : contract.has_contract ? 'Upload a new version' : 'Upload PDF'}
                    <input type="file" accept=".pdf,application/pdf" disabled={busy} onChange={(e) => { upload(e.target.files[0]); e.target.value = ''; }} hidden />
                </label>
                {contract.has_contract && (
                    <button type="button" disabled={busy} onClick={() => run(async () => { await api.delete('/api/studio-profile/contract'); return { has_contract: false }; })} className="text-action text-action--xs">
                        Stop linking a contract
                    </button>
                )}
            </div>
            {error && <div className="form-error">{error}</div>}
        </div>
        </SettingsSection>
    );
}

// Settings by the part of the app they shape, a tab each (linkable as
// ?tab=Expenses).
const TABS = ['General', 'Projects', 'Proposals', 'Invoices & payments', 'Expenses', 'Notifications'];

// Each template's wording: what was changed in Settings, else the default.
function initialTemplates(definitions, saved) {
    return Object.fromEntries(Object.entries(definitions).map(([key, definition]) => [
        key,
        Object.fromEntries(Object.entries(definition.defaults).map(([field, value]) => [field, saved?.[key]?.[field] ?? value])),
    ]));
}

export default function SettingsIndex({ studioProfile, logos, contract = { has_contract: false }, bankFeedReturn = false, emailTemplates = {}, plaidItems = [], plaidConfigured = false }) {
    const [form, setForm] = useState({
        name: studioProfile.name ?? '',
        address: studioProfile.address ?? '',
        email: studioProfile.email ?? '',
        phone: studioProfile.phone ?? '',
        website: studioProfile.website ?? '',
        payment_instructions: studioProfile.payment_instructions ?? '',
        proposal_disclaimer: studioProfile.proposal_disclaimer ?? '',
        proposal_about_heading: studioProfile.proposal_about_heading ?? '',
        proposal_about: toRichText(studioProfile.proposal_about ?? ''),
        proposal_email_message: studioProfile.proposal_email_message ?? '',
        invoice_email_message: studioProfile.invoice_email_message ?? '',
        email_templates: initialTemplates(emailTemplates, studioProfile.email_templates),
        sales_tax_name: studioProfile.sales_tax_name ?? '',
        sales_tax_rate: studioProfile.sales_tax_rate != null ? String(parseFloat(studioProfile.sales_tax_rate)) : '',
    });
    const [rememberedTab, setTab] = useRememberedTab('settings-page-tab', TABS, { param: 'tab' });
    // Back from a bank's own sign-in (Capital One): the bank feeds, to finish connecting.
    const [returning, setReturning] = useState(bankFeedReturn);
    const tab = returning ? 'Expenses' : rememberedTab;
    const [saving, setSaving] = useState(false);
    // The card whose Save was pressed, while its "Saved" shows.
    const [saved, setSaved] = useState(null);

    async function submit(e, card) {
        e.preventDefault();
        setSaving(true);
        setSaved(null);
        try {
            await api.patch('/api/studio-profile', { ...form, sales_tax_rate: form.sales_tax_rate === '' ? null : form.sales_tax_rate });
            setSaved(card);
            setTimeout(() => setSaved(null), 1500);
        } finally {
            setSaving(false);
        }
    }

    return (
        <AppLayout>
            <Head title="Settings" />
            <PageHeader title="Settings" />

            {/* Each card saves the studio profile (the whole form, so a save
                never loses another card's unsaved edits). */}
            <TabBar tabs={TABS} tab={tab} setTab={(next) => { setReturning(false); setTab(next); }} size="lg" />

            {tab === 'General' && (
                <div className="settings-sections">
                    <SettingsCard id="studio" title="Studio information" description={<>Your studio&rsquo;s name and contact details, for invoices, proposals and the emails the app sends.</>} onSubmit={submit} saving={saving} saved={saved}>
                        <input
                            required
                            placeholder="Studio name"
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="input"
                        />
                        <textarea
                            placeholder="Address"
                            value={form.address}
                            onChange={(e) => setForm({ ...form, address: e.target.value })}
                            rows={3}
                            className="input"
                        />
                        <input
                            type="email"
                            placeholder="Email"
                            value={form.email}
                            onChange={(e) => setForm({ ...form, email: e.target.value })}
                            className="input"
                        />
                        <input
                            placeholder="Phone"
                            value={form.phone}
                            onChange={(e) => setForm({ ...form, phone: e.target.value })}
                            className="input"
                        />
                        <input
                            placeholder="Website"
                            value={form.website}
                            onChange={(e) => setForm({ ...form, website: e.target.value })}
                            className="input"
                        />
                    </SettingsCard>
                    <StudioLogo initial={logos} />
                </div>
            )}

            {tab === 'Projects' && (
                <div className="settings-sections">
                    <ProjectTagSettings />
                </div>
            )}

            {tab === 'Proposals' && (
                <div className="settings-sections">
                    <SettingsCard
                        id="proposal-email"
                        title="Proposal email"
                        description={<>The message the Send Proposal dialog starts with; it can be edited before each send. <code>:firm_name</code>, <code>:contact_first_name</code> and <code>:proposal_title</code> are filled in for you. Leave it blank for the standard message.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <AutoResizeTextarea
                            placeholder="The standard message"
                            value={form.proposal_email_message}
                            onChange={(e) => setForm({ ...form, proposal_email_message: e.target.value })}
                            rows={4}
                            className="input"
                        />
                    </SettingsCard>
                    <StudioContract initial={contract} />
                    <SettingsCard
                        id="disclaimer"
                        title="Estimate disclaimer"
                        description={<>New proposals start with this below the scope of work, above the services. It can be edited on each proposal; changing it here doesn&rsquo;t change proposals already written. Leave it blank for none.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <AutoResizeTextarea
                            placeholder="No default disclaimer"
                            value={form.proposal_disclaimer}
                            onChange={(e) => setForm({ ...form, proposal_disclaimer: e.target.value })}
                            rows={3}
                            className="input"
                        />
                    </SettingsCard>
                    <SettingsCard
                        id="about"
                        title="About section"
                        description={<>Closes every proposal, after the team &mdash; unless a proposal switches it off. The heading is your studio&rsquo;s name unless you give it another.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <input
                            placeholder={studioProfile.name || 'Heading'}
                            value={form.proposal_about_heading}
                            onChange={(e) => setForm({ ...form, proposal_about_heading: e.target.value })}
                            aria-label="About heading"
                            className="input"
                        />
                        <RichTextEditor value={form.proposal_about} onChange={(proposal_about) => setForm({ ...form, proposal_about })} />
                    </SettingsCard>
                </div>
            )}

            {tab === 'Invoices & payments' && (
                <div className="settings-sections">
                    <SettingsCard
                        id="invoice-email"
                        title="Invoice email"
                        description={<>The message the Send Invoice dialog starts with; it can be edited before each send. <code>:firm_name</code>, <code>:contact_first_name</code>, <code>:invoice_number</code>, <code>:amount_due</code> and <code>:due_date</code> are filled in for you. Leave it blank for the standard message.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <AutoResizeTextarea
                            placeholder="The standard message"
                            value={form.invoice_email_message}
                            onChange={(e) => setForm({ ...form, invoice_email_message: e.target.value })}
                            rows={3}
                            className="input"
                        />
                    </SettingsCard>
                    <SettingsCard
                        id="payment"
                        title="Payment instructions"
                        description="Shown on sent invoices alongside the Pay Now button, for clients who'd rather pay by ACH or check."
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <textarea
                            placeholder={'e.g. To pay by ACH or check, contact us at hello@studio.com for our routing and account details, or mail a check to the address above.'}
                            value={form.payment_instructions}
                            onChange={(e) => setForm({ ...form, payment_instructions: e.target.value })}
                            rows={3}
                            className="input"
                        />
                    </SettingsCard>
                    <SettingsCard
                        id="tax"
                        title="Sales tax"
                        description={<>Charged on an invoice&rsquo;s taxable lines when Charge Tax is on. An invoice keeps the rate it was charged at, so changing it here only affects invoices you turn tax on for afterwards. Leave the rate blank to hide Charge Tax.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <div className="settings__tax">
                            <input
                                placeholder="Name, e.g. Ohio sales tax"
                                value={form.sales_tax_name}
                                onChange={(e) => setForm({ ...form, sales_tax_name: e.target.value })}
                                aria-label="Sales tax name"
                                className="input"
                            />
                            <div className="settings__rate">
                                <input
                                    type="number"
                                    min="0"
                                    max="100"
                                    step="0.001"
                                    placeholder="Rate"
                                    value={form.sales_tax_rate}
                                    onChange={(e) => setForm({ ...form, sales_tax_rate: e.target.value })}
                                    aria-label="Sales tax rate (%)"
                                    className="input u-tabular-nums"
                                />
                                <span className="settings__unit">%</span>
                            </div>
                        </div>
                    </SettingsCard>
                    <InvoiceCategories />
                </div>
            )}

            {tab === 'Expenses' && (
                <div className="settings-sections">
                    <BankFeeds items={plaidItems} configured={plaidConfigured} resumeOauth={bankFeedReturn} />
                </div>
            )}

            {tab === 'Notifications' && (
                <div className="settings-sections">
                    <SettingsCard
                        id="emails"
                        title="Notification emails"
                        description={<>The wording of the emails the app sends on its own. Words starting with a colon are filled in when it&rsquo;s sent; blank lines split the message into paragraphs. Clear the heading or note to leave it out.</>}
                        onSubmit={submit}
                        saving={saving}
                        saved={saved}
                    >
                        <NotificationEmails
                            definitions={emailTemplates}
                            templates={form.email_templates}
                            onChange={(email_templates) => setForm({ ...form, email_templates })}
                        />
                    </SettingsCard>
                </div>
            )}
        </AppLayout>
    );
}
