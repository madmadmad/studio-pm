import { Head } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import { Plus, X } from '@phosphor-icons/react';
import AppLayout from '../../Layouts/AppLayout';
import Badge from '../../Components/Badge';
import PageHeader from '../../Components/PageHeader';
import { api } from '../../lib/api';
import { useReadOnly } from '../../lib/permissions';
import { formatShortDate } from '../../lib/format';

const NOT_BILLED = 'not_billed';
const SHARED = 'shared';
const ACCOUNTS = { main: 'Main account', andersons: 'The Andersons’ account' };

// The select's value for a server: a client id, Not billed, Shared, or ''.
const assignment = (s) => (s.shared ? SHARED : s.not_billed ? NOT_BILLED : s.company_id ? String(s.company_id) : '');

// Bookkeeping > Hosting > Servers: who each Linode server's cost is for.
// Each month's Linode bill splits by its own lines (hosting:split-linode,
// daily): a server's lines go to its client, a shared server's divide
// evenly between the clients of its sites (each client once; a brand
// guide or our own site is Not billed). A bill with a server nobody's
// said yet waits -- those servers are listed first. Built by
// BookkeepingPageController::hostingServers.
export default function HostingServers(props) {
    const readOnly = useReadOnly();
    const [servers, setServers] = useState(props.servers);
    const [error, setError] = useState('');
    const [showRetired, setShowRetired] = useState(false);
    const { companies, retiredBefore } = props;

    const replace = (server) => setServers((list) => list.map((s) => (s.id === server.id ? server : s)));
    async function call(request) {
        setError('');
        try {
            replace(await request);
        } catch (err) {
            setError(err.message || 'Could not save that.');
        }
    }
    const assign = (server, value) => call(api.patch(`/api/hosting-servers/${server.id}`, ['', NOT_BILLED, SHARED].includes(value)
        ? { assign: value || null, company_id: null }
        : { assign: 'client', company_id: Number(value) }));

    const waiting = servers.filter((s) => !s.assigned || (s.shared && s.sites.length === 0));
    const retired = (s) => s.last_billed_on && s.last_billed_on < retiredBefore;
    const current = servers.filter((s) => !waiting.includes(s) && !retired(s));
    const old = servers.filter((s) => !waiting.includes(s) && retired(s));

    const table = (rows) => (
        <div className="card card--flush page-section">
            <table className="table">
                <thead>
                    <tr>
                        <th>Server</th>
                        <th>Account</th>
                        <th>Last billed</th>
                        <th>For</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((server) => (
                        <Fragment key={server.id}>
                            <tr>
                                <td className="table__cell--strong">
                                    {server.label}
                                    <div className="table__note">Linode {server.linode_id}</div>
                                </td>
                                <td className="table__cell--muted">{ACCOUNTS[server.account] ?? server.account}</td>
                                <td className="table__cell--muted">{server.last_billed_on ? formatShortDate(server.last_billed_on) : '—'}</td>
                                <td className="table__cell--tight">
                                    <select value={assignment(server)} onChange={(e) => assign(server, e.target.value)} disabled={readOnly} aria-label={`${server.label}: for`} className="input">
                                        <option value="">Choose…</option>
                                        <option value={NOT_BILLED}>Not billed (ours, or free)</option>
                                        <option value={SHARED}>Shared, by site</option>
                                        {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                                    </select>
                                </td>
                            </tr>
                            {server.shared && (
                                <tr className="sales-tax__payment">
                                    <td colSpan={4}>
                                        <SharedSites server={server} companies={companies} readOnly={readOnly} call={call} />
                                    </td>
                                </tr>
                            )}
                        </Fragment>
                    ))}
                </tbody>
            </table>
        </div>
    );

    return (
        <AppLayout>
            <Head title="Hosting servers" />
            <PageHeader
                back={{ href: '/bookkeeping/hosting', label: 'Hosting profitability' }}
                title="Hosting servers"
                subtitle="Who each Linode server's cost is for. Each month's bill splits by its own lines; a shared server's cost divides evenly between its sites' clients, each once."
            />
            {error && <div className="form-message form-message--error page-section page-section--tight">{error}</div>}

            {waiting.length > 0 && (
                <>
                    <div className="section-label section-label--ruled">
                        Waiting <Badge tone="warning" label={waiting.length} />
                    </div>
                    <p className="form-hint page-section page-section--tight">Bills with these servers on them wait to be split until each says who it&rsquo;s for.</p>
                    {table(waiting)}
                </>
            )}

            <div className="section-label section-label--ruled">Servers</div>
            {table(current)}

            {old.length > 0 && (
                <>
                    <button type="button" className="btn btn--ghost page-section" onClick={() => setShowRetired(!showRetired)}>
                        {showRetired ? 'Hide' : 'Show'} {old.length} retired servers
                    </button>
                    {showRetired && table(old)}
                </>
            )}
        </AppLayout>
    );
}

// A shared server's sites, each with its client (or Not billed), and a
// row to add one. Test copies are left off.
function SharedSites({ server, companies, readOnly, call }) {
    const [name, setName] = useState('');
    const [company, setCompany] = useState('');
    const clients = new Set(server.sites.map((s) => s.company_id ?? 'nb')).size;

    function add(e) {
        e.preventDefault();
        if (!name.trim()) return;
        call(api.post(`/api/hosting-servers/${server.id}/sites`, { name: name.trim(), company_id: company ? Number(company) : null }));
        setName('');
        setCompany('');
    }

    return (
        <div className="hosting-sites">
            <p className="form-hint">{server.sites.length} sites, split {clients} {clients === 1 ? 'way' : 'ways'}.</p>
            {server.sites.map((site) => (
                <div key={site.id} className="hosting-sites__row">
                    <span className="u-truncate">{site.name}</span>
                    <select
                        value={site.company_id ?? ''}
                        onChange={(e) => call(api.patch(`/api/hosting-server-sites/${site.id}`, { company_id: e.target.value ? Number(e.target.value) : null }))}
                        disabled={readOnly}
                        aria-label={`${site.name}: client`}
                        className="input"
                    >
                        <option value="">Not billed</option>
                        {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                    {!readOnly && (
                        <button type="button" onClick={() => call(api.delete(`/api/hosting-server-sites/${site.id}`))} title={`Remove ${site.name}`} aria-label={`Remove ${site.name}`} className="icon-btn icon-btn--danger">
                            <X />
                        </button>
                    )}
                </div>
            ))}
            {!readOnly && (
                <form onSubmit={add} className="hosting-sites__row">
                    <input value={name} onChange={(e) => setName(e.target.value)} placeholder="Add a site (example.com)" aria-label="New site" className="input" />
                    <select value={company} onChange={(e) => setCompany(e.target.value)} aria-label="New site: client" className="input">
                        <option value="">Not billed</option>
                        {companies.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                    </select>
                    <button type="submit" title="Add site" aria-label="Add site" className="icon-btn"><Plus /></button>
                </form>
            )}
        </div>
    );
}
