import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { X } from '@phosphor-icons/react';
import Button from './Button';
import SettingsSection from './SettingsSection';
import { api } from '../lib/api';
import { formatDate, formatRelativeTime } from '../lib/format';

const LINK_SCRIPT = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';

// Plaid Link's script, loaded the first time a bank is connected.
function loadPlaidLink() {
    if (window.Plaid) return Promise.resolve(window.Plaid);
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = LINK_SCRIPT;
        script.onload = () => resolve(window.Plaid);
        script.onerror = () => reject(new Error('Could not load Plaid.'));
        document.head.appendChild(script);
    });
}

// Plaid Link's token and the chosen start date, kept for the trip to a
// bank's own sign-in page and back (OAuth: Capital One).
const PENDING_KEY = 'plaid-link-pending';

function savePending(pending) {
    try {
        window.sessionStorage.setItem(PENDING_KEY, JSON.stringify(pending));
    } catch {
        // Without it, a bank that signs in on its own site can't finish; others still can.
    }
}

function takePending() {
    try {
        const pending = JSON.parse(window.sessionStorage.getItem(PENDING_KEY) || 'null');
        window.sessionStorage.removeItem(PENDING_KEY);
        return pending;
    } catch {
        return null;
    }
}

function today() {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'America/New_York' }).format(new Date());
}

function summary({ added, updated, removed, matched = 0 }) {
    const parts = [`${added} new expense${added === 1 ? '' : 's'}`];
    if (matched) parts.push(`${matched} matched to expenses already entered`);
    if (updated) parts.push(`${updated} updated`);
    if (removed) parts.push(`${removed} removed`);
    return parts.join(', ');
}

// Settings' bank feeds: each connected bank with when it last synced,
// Connect bank (Plaid Link) and Sync now. Synced charges land in the
// Expenses list as unbilled expenses.
export default function BankFeeds({ items: initialItems, configured, resumeOauth = false }) {
    const [items, setItems] = useState(initialItems);
    const [busy, setBusy] = useState(null);
    const [message, setMessage] = useState('');
    const [error, setError] = useState('');
    // Charges before this date came over from Bonsai.
    const [importFrom, setImportFrom] = useState(today());

    // Back from the bank's own sign-in page: Link carries on where it left off.
    useEffect(() => {
        if (!resumeOauth) return;
        const pending = takePending();
        // Plaid needs the address exactly as the bank sent it back (its
        // oauth_state_id); then the address bar can go back to plain Settings.
        const returnedTo = window.location.href;
        window.history.replaceState(null, '', '/settings?tab=Expenses');
        if (!pending?.token) {
            setError('The bank connection didn’t finish. Connect the bank again.');
            return;
        }
        setImportFrom(pending.importFrom);
        run('connect', () => openLink(pending.token, pending.importFrom, returnedTo));
        // Once, on arrival.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    async function run(kind, task) {
        setBusy(kind);
        setError('');
        setMessage('');
        try {
            await task();
        } catch (err) {
            setError(err.message || 'Something went wrong with the bank feed.');
        } finally {
            setBusy(null);
        }
    }

    // Plaid Link, new or resumed after a bank's own sign-in page
    // (receivedRedirectUri: the address it came back to).
    async function openLink(token, from, receivedRedirectUri = null) {
        const Plaid = await loadPlaidLink();
        await new Promise((resolve, reject) => {
            const handler = Plaid.create({
                token,
                ...(receivedRedirectUri ? { receivedRedirectUri } : {}),
                onSuccess: async (publicToken, metadata) => {
                    try {
                        const { item, result } = await api.post('/api/plaid/items', {
                            public_token: publicToken,
                            institution_name: metadata?.institution?.name ?? null,
                            import_from: from,
                        });
                        setItems((current) => [...current.filter((i) => i.id !== item.id), item]);
                        setMessage(`Connected ${item.institution_name ?? 'the bank'}: ${summary(result)}.`);
                        resolve();
                    } catch (err) {
                        reject(err);
                    }
                },
                onExit: (err) => (err ? reject(new Error(err.display_message || err.error_message || 'Plaid closed with an error.')) : resolve()),
            });
            handler.open();
        });
    }

    function connect() {
        if (!importFrom) {
            setError('Pick the date to import charges from.');
            return;
        }
        run('connect', async () => {
            const { link_token: token } = await api.post('/api/plaid/link-token');
            savePending({ token, importFrom });
            await openLink(token, importFrom);
        });
    }

    function changeStart(item, value) {
        if (!value || value === item.import_from) return;
        run(`start-${item.id}`, async () => {
            const { item: fresh, result } = await api.patch(`/api/plaid/items/${item.id}`, { import_from: value });
            setItems((current) => current.map((i) => (i.id === fresh.id ? fresh : i)));
            setMessage(`${fresh.institution_name ?? 'The bank'} now imports charges from ${formatDate(value)}: ${summary(result)}.`);
        });
    }

    function syncNow() {
        run('sync', async () => {
            const { items: fresh, result } = await api.post('/api/plaid/sync');
            setItems(fresh);
            setMessage(`Synced: ${summary(result)}.`);
        });
    }

    function disconnect(item) {
        if (!confirm(`Disconnect ${item.institution_name ?? 'this bank'}? Its new charges stop syncing; expenses already imported stay.`)) return;
        run(`remove-${item.id}`, async () => {
            await api.delete(`/api/plaid/items/${item.id}`);
            setItems((current) => current.filter((i) => i.id !== item.id));
        });
    }

    return (
        <SettingsSection
            title="Bank feeds"
            description={<>Charges from connected banks sync every morning into <Link href="/expenses">Expenses</Link> as unbilled expenses, with the bank as their source. Refunds and credits to a card come in as money back, in the category of that vendor&rsquo;s last charge; deposits, transfers and card payments are left out. Deleting an imported expense dismisses it: it won&rsquo;t sync back. A charge that matches an expense already entered by hand (same amount, within 5 days) is linked to it instead of added twice. Charges before a bank&rsquo;s start date aren&rsquo;t imported: that history came over from Bonsai.</>}
        >
        <div className="card card--padded form-stack settings__card">
            {!configured ? (
                <p className="form-hint">Add PLAID_CLIENT_ID and PLAID_SECRET to .env to connect a bank.</p>
            ) : (
                <>
                    {items.length > 0 && (
                        <div className="settings__categories">
                            {items.map((item) => (
                                <div key={item.id} className="settings__category">
                                    <span>
                                        {item.institution_name ?? 'Bank'}{' '}
                                        <span className="settings__category-note">
                                            {item.last_error ? `sync failed (${item.last_error})` : `synced ${formatRelativeTime(item.last_synced_at)}`}
                                        </span>
                                    </span>
                                    <label className="settings__category-note bank-feeds__start">
                                        Charges from
                                        <input
                                            type="date"
                                            id={`bank-start-${item.id}`}
                                            defaultValue={item.import_from ?? ''}
                                            disabled={busy !== null}
                                            onBlur={(e) => changeStart(item, e.target.value)}
                                            className="input input--sm"
                                        />
                                    </label>
                                    <button type="button" onClick={() => disconnect(item)} disabled={busy !== null} title="Disconnect" aria-label={`Disconnect ${item.institution_name ?? 'bank'}`} className="icon-btn icon-btn--danger">
                                        <X />
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                    <div className="form-actions">
                        {message && <span className="form-message form-message--success">{message}</span>}
                        {/* The day after the last expense brought over from Bonsai. */}
                        <label className="settings__category-note bank-feeds__start">
                            Import charges from
                            <input type="date" id="bank-start-new" value={importFrom} onChange={(e) => setImportFrom(e.target.value)} disabled={busy !== null} className="input input--sm" />
                        </label>
                        <Button variant="secondary" onClick={connect} disabled={busy !== null}>{busy === 'connect' ? 'Connecting…' : 'Connect bank'}</Button>
                        {items.length > 0 && (
                            <Button variant="confirm" onClick={syncNow} disabled={busy !== null}>{busy === 'sync' ? 'Syncing…' : 'Sync now'}</Button>
                        )}
                    </div>
                </>
            )}
            {error && <div className="form-error">{error}</div>}
        </div>
        </SettingsSection>
    );
}
