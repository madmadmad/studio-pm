import { Head, Link, router } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import Badge from '../../Components/Badge';
import Button from '../../Components/Button';
import Drawer from '../../Components/Drawer';
import EmptyState from '../../Components/EmptyState';
import PageHeader from '../../Components/PageHeader';
import RichTextEditor from '../../Components/RichTextEditor';
import RichTextView from '../../Components/RichTextView';
import SettingsSection from '../../Components/SettingsSection';
import { api } from '../../lib/api';
import { formatDateTime } from '../../lib/format';
import { isBlankRichText } from '../../lib/richText';

const BACK = { href: '/client-updates', label: 'Client updates' };

// One client update: while a draft, the subject, message and the hosting
// contacts it goes to, with a preview, a test to yourself and Send; once
// sent, what went out and to whom.
export default function ClientUpdateShow({ update, audience }) {
    return update.status === 'draft'
        ? <DraftEditor update={update} audience={audience} />
        : <SentUpdate update={update} />;
}

function DraftEditor({ update, audience }) {
    const [form, setForm] = useState({ subject: update.subject, body: update.body, contact_ids: update.contact_ids });
    const [savedForm, setSavedForm] = useState(form);
    const [busy, setBusy] = useState('');
    const [message, setMessage] = useState(null); // { tone, text }
    const [previewHtml, setPreviewHtml] = useState(null);

    const dirty = JSON.stringify(form) !== JSON.stringify(savedForm);
    // Who it can actually go to: picked, with an email, still subscribed.
    const pickable = useMemo(() => new Map(audience.companies.flatMap((company) => company.contacts
        .filter((c) => c.email && !c.unsubscribed_at)
        .map((c) => [c.id, company.id]))), [audience]);
    const picked = form.contact_ids.filter((id) => pickable.has(id));
    const pickedClients = new Set(picked.map((id) => pickable.get(id))).size;
    const ready = form.subject.trim() !== '' && !isBlankRichText(form.body) && picked.length > 0;

    async function save() {
        const saved = await api.patch(`/api/client-updates/${update.id}`, form);
        setSavedForm(form);
        return saved;
    }

    async function run(label, action) {
        setBusy(label);
        setMessage(null);
        try {
            await action();
        } catch (err) {
            setMessage({ tone: 'error', text: err.message || 'Something went wrong.' });
        } finally {
            setBusy('');
        }
    }

    const saveDraft = () => run('save', async () => {
        await save();
        setMessage({ tone: 'success', text: 'Draft saved.' });
    });

    const preview = () => run('preview', async () => {
        const { html } = await api.post('/api/client-updates/preview', form);
        setPreviewHtml(html);
    });

    const sendTest = () => run('test', async () => {
        await save();
        const { sent_to: to } = await api.post(`/api/client-updates/${update.id}/test`);
        setMessage({ tone: 'success', text: `Test sent to ${to}.` });
    });

    const send = () => {
        const who = `${picked.length} contact${picked.length === 1 ? '' : 's'} at ${pickedClients} client${pickedClients === 1 ? '' : 's'}`;
        if (!confirm(`Send “${form.subject.trim()}” to ${who}? Each gets their own email. This can’t be undone.`)) return;
        run('send', async () => {
            await save();
            await api.post(`/api/client-updates/${update.id}/send`, { count: picked.length });
            router.reload();
        });
    };

    const saveAsDefault = () => {
        if (!confirm('Start every new update with this message? Updates already written keep theirs.')) return;
        run('default', async () => {
            await api.put('/api/client-updates/default-message', { body: form.body });
            setMessage({ tone: 'success', text: 'New updates will start with this message.' });
        });
    };

    const discard = () => {
        if (!confirm('Delete this draft?')) return;
        run('delete', async () => {
            await api.delete(`/api/client-updates/${update.id}`);
            router.visit('/client-updates');
        });
    };

    function setPicked(ids) {
        setForm({ ...form, contact_ids: [...new Set(ids)] });
    }

    return (
        <AppLayout>
            <Head title={form.subject || 'New update'} />
            <PageHeader
                back={BACK}
                title={form.subject.trim() || 'New update'}
                subtitle={`Draft${update.created_by ? ` by ${update.created_by}` : ''}`}
                actions={(
                    <>
                        <Button variant="link" onClick={discard} disabled={!!busy}>Delete draft</Button>
                        <Button variant="secondary" onClick={saveDraft} disabled={!!busy || !dirty}>{dirty ? 'Save draft' : 'Saved'}</Button>
                    </>
                )}
            />

            <SettingsSection title="Message">
                <div className="form-panel form-stack">
                    <div>
                        <div className="section-label section-label--tight">Subject</div>
                        <input
                            value={form.subject}
                            onChange={(e) => setForm({ ...form, subject: e.target.value })}
                            maxLength={200}
                            placeholder="e.g. Security patches applied to your website’s server"
                            className="input"
                        />
                    </div>
                    <div>
                        <div className="section-label section-label--tight">Message</div>
                        <RichTextEditor value={form.body} onChange={(body) => setForm({ ...form, body })} />
                        <div className="form-hint form-hint--attached">
                            Everyone gets the same message. Type <code>:first_name</code> or <code>:company</code> to fill in each contact’s first name or client, e.g. “Hi :first_name,”.
                            {' '}<Button variant="link" onClick={saveAsDefault} disabled={!!busy || isBlankRichText(form.body)}>Save as default message</Button>
                        </div>
                    </div>
                </div>
            </SettingsSection>

            <SettingsSection title="Recipients">
                <RecipientPicker audience={audience} pickedIds={form.contact_ids} onChange={setPicked} />
            </SettingsSection>

            <div className="client-update__actions">
                {message && <span className={`form-message form-message--${message.tone}`}>{message.text}</span>}
                <Button variant="secondary" onClick={preview} disabled={!!busy || isBlankRichText(form.body)}>Preview</Button>
                <Button variant="secondary" onClick={sendTest} disabled={!!busy || !form.subject.trim() || isBlankRichText(form.body)}>Send me a test</Button>
                <Button variant="confirm" onClick={send} disabled={!!busy || !ready}>
                    {picked.length > 0 ? `Send to ${picked.length} contact${picked.length === 1 ? '' : 's'}` : 'Send'}
                </Button>
            </div>

            {previewHtml && (
                <Drawer size="wide" onClose={() => setPreviewHtml(null)}>
                    <h2 className="drawer__title">Preview</h2>
                    <p className="form-hint">As the first contact picked will get it. The unsubscribe link works in the real email.</p>
                    <iframe title="Email preview" srcDoc={previewHtml} className="client-update__frame" />
                </Drawer>
            )}
        </AppLayout>
    );
}

// The hosting contacts, by client, each with a checkbox; a client's own
// checkbox picks or clears all of its contacts. Pick everyone, everyone on
// one server, or clear. Unsubscribed contacts and ones with no email are
// shown but can't be picked.
function RecipientPicker({ audience, pickedIds, onChange }) {
    const picked = new Set(pickedIds);
    const pickableIn = (company) => company.contacts.filter((c) => c.email && !c.unsubscribed_at).map((c) => c.id);
    const all = audience.companies.flatMap(pickableIn);

    function toggleCompany(company) {
        const ids = pickableIn(company);
        const allOn = ids.length > 0 && ids.every((id) => picked.has(id));
        onChange(allOn ? pickedIds.filter((id) => !ids.includes(id)) : [...pickedIds, ...ids]);
    }

    function toggleContact(id) {
        onChange(picked.has(id) ? pickedIds.filter((p) => p !== id) : [...pickedIds, id]);
    }

    function addServer(serverId) {
        const server = audience.servers.find((s) => String(s.id) === serverId);
        if (!server) return;
        const ids = audience.companies.filter((c) => server.company_ids.includes(c.id)).flatMap(pickableIn);
        onChange([...pickedIds, ...ids]);
    }

    return (
        <div className="form-panel">
            {audience.companies.length === 0 ? (
                <EmptyState text="No hosting contacts yet. Mark them on each client’s Contacts tab (Make hosting)." />
            ) : (
                <>
                    <div className="client-update__picker-tools">
                        <Button variant="secondary" onClick={() => onChange([...pickedIds, ...all])}>Pick everyone</Button>
                        {audience.servers.length > 0 && (
                            <select value="" onChange={(e) => addServer(e.target.value)} className="input input--sm input--inline" aria-label="Add everyone on a server">
                                <option value="">Add everyone on a server…</option>
                                {audience.servers.map((s) => <option key={s.id} value={s.id}>{s.label}</option>)}
                            </select>
                        )}
                        <Button variant="link" onClick={() => onChange([])} disabled={pickedIds.length === 0}>Clear</Button>
                    </div>

                    <div className="client-update__companies">
                        {audience.companies.map((company) => {
                            const ids = pickableIn(company);
                            const on = ids.filter((id) => picked.has(id)).length;
                            return (
                                <div key={company.id} className="client-update__company">
                                    <label className="choice client-update__company-name">
                                        <input
                                            type="checkbox"
                                            checked={ids.length > 0 && on === ids.length}
                                            ref={(el) => { if (el) el.indeterminate = on > 0 && on < ids.length; }}
                                            disabled={ids.length === 0}
                                            onChange={() => toggleCompany(company)}
                                        />
                                        {company.name}
                                    </label>
                                    {company.contacts.map((c) => {
                                        const blocked = !c.email || c.unsubscribed_at;
                                        return (
                                            <label key={c.id} className={`choice client-update__contact${blocked ? ' choice--muted' : ''}`}>
                                                <input type="checkbox" checked={!blocked && picked.has(c.id)} disabled={!!blocked} onChange={() => toggleContact(c.id)} />
                                                <span>{c.name}</span>
                                                <span className="client-update__email">{c.email || 'No email'}</span>
                                                {c.unsubscribed_at && <Badge tone="warning" label="Unsubscribed" />}
                                            </label>
                                        );
                                    })}
                                </div>
                            );
                        })}
                    </div>
                </>
            )}

            {audience.missing.length > 0 && (
                <p className="form-hint client-update__missing">
                    Hosting, but no hosting contact with an email:{' '}
                    {audience.missing.map((c, i) => (
                        <span key={c.id}>{i > 0 && ', '}<Link href={`/clients/${c.id}`} className="link">{c.name}</Link></span>
                    ))}
                </p>
            )}
        </div>
    );
}

const STATUS = {
    sent: { tone: 'success', label: 'Sent' },
    pending: { tone: 'neutral', label: 'Sending' },
    failed: { tone: 'danger', label: 'Failed' },
    skipped: { tone: 'warning', label: 'Skipped' },
};

function SentUpdate({ update }) {
    const [retrying, setRetrying] = useState(false);
    const failed = update.recipients.filter((r) => r.status === 'failed').length;
    const pending = update.recipients.filter((r) => r.status === 'pending').length;

    async function retry() {
        setRetrying(true);
        try {
            await api.post(`/api/client-updates/${update.id}/retry`);
            router.reload();
        } catch (err) {
            alert(err.message || 'Could not retry.');
        } finally {
            setRetrying(false);
        }
    }

    return (
        <AppLayout>
            <Head title={update.subject} />
            <PageHeader
                back={BACK}
                title={update.subject}
                subtitle={`Sent ${formatDateTime(update.sent_at)}${update.sent_by ? ` by ${update.sent_by}` : ''} to ${update.recipients.length} contact${update.recipients.length === 1 ? '' : 's'}`}
                actions={(
                    <>
                        {pending > 0 && <Button variant="secondary" onClick={() => router.reload()}>Refresh</Button>}
                        {failed > 0 && <Button onClick={retry} disabled={retrying}>Retry {failed} failed</Button>}
                    </>
                )}
            />

            <SettingsSection title="Message">
                <div className="form-panel">
                    <RichTextView value={update.body} />
                </div>
            </SettingsSection>

            <SettingsSection title="Recipients">
                <div className="card card--flush">
                    {update.recipients.map((r) => (
                        <div key={r.id} className="list-row list-row--static">
                            <span>
                                <span className="list-row__title">{r.name}</span>
                                <span className="list-row__meta"> {r.email}{r.company_name ? ` · ${r.company_name}` : ''}</span>
                                {r.error && <span className="form-hint client-update__error">{r.error}</span>}
                            </span>
                            <Badge tone={STATUS[r.status]?.tone} label={STATUS[r.status]?.label ?? r.status} />
                        </div>
                    ))}
                </div>
            </SettingsSection>
        </AppLayout>
    );
}
