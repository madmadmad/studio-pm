import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '../../Layouts/AppLayout';
import Badge from '../../Components/Badge';
import Button from '../../Components/Button';
import EmptyState from '../../Components/EmptyState';
import PageHeader from '../../Components/PageHeader';
import { api } from '../../lib/api';
import { formatDate } from '../../lib/format';

// Client updates: emails to hosting contacts about their servers. Drafts
// first, then what's been sent, newest first. "New update" starts a draft
// and opens it.
export default function ClientUpdatesIndex({ updates }) {
    const [creating, setCreating] = useState(false);

    async function create() {
        setCreating(true);
        try {
            const update = await api.post('/api/client-updates');
            router.visit(`/client-updates/${update.id}`);
        } catch (err) {
            alert(err.message || 'Could not start an update.');
            setCreating(false);
        }
    }

    return (
        <AppLayout>
            <Head title="Client updates" />
            <PageHeader
                title="Client updates"
                subtitle="Email hosting contacts about their servers: updates, vulnerabilities and patches."
                actions={<Button onClick={create} disabled={creating}>New update</Button>}
            />

            <div className="card card--flush">
                {updates.length === 0 ? (
                    <EmptyState text="No updates yet." />
                ) : (
                    updates.map((u) => (
                        <Link key={u.id} href={`/client-updates/${u.id}`} className="list-row">
                            <span className="list-row__title">{u.subject || 'Untitled update'}</span>
                            <span className="list-row__meta client-updates__row-meta">
                                {u.status === 'draft' ? (
                                    <>
                                        <Badge label="Draft" />
                                        <span>{u.picked} picked · edited {formatDate(u.updated_at)}</span>
                                    </>
                                ) : (
                                    <>
                                        <Badge tone="success" label="Sent" />
                                        <span>{u.recipients} contact{u.recipients === 1 ? '' : 's'} · {formatDate(u.sent_at)}</span>
                                    </>
                                )}
                            </span>
                        </Link>
                    ))
                )}
            </div>
        </AppLayout>
    );
}
