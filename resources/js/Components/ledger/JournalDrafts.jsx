import { useState } from 'react';
import Badge from '../Badge';
import Button from '../Button';
import { api } from '../../lib/api';
import { formatCurrency, formatDate } from '../../lib/format';

const money = (cents) => (cents ? formatCurrency(cents / 100) : '');

// Journal entries drafted through the studio connector (Claude, working
// with someone on the team), above the journal until someone decides. A
// super admin or the accountant (never whoever drafted it) posts one -- it goes into the books as
// written, under their name -- or discards it. Decided ones stay listed a
// while, linked to what they became.
export default function JournalDrafts({ drafts, canDecide, onDecided }) {
    const [busy, setBusy] = useState(null);
    const [error, setError] = useState('');
    const pending = drafts.filter((d) => d.status === 'pending');
    const decided = drafts.filter((d) => d.status !== 'pending').slice(0, 5);
    if (drafts.length === 0) return null;

    async function decide(draft, action) {
        if (action === 'discard' && !confirm('Discard this draft? Nothing is posted.')) return;
        setBusy(draft.id);
        setError('');
        try {
            await api.post(`/api/journal-drafts/${draft.id}/${action}`);
            onDecided();
        } catch (err) {
            setError(err.message || 'Could not do that.');
        } finally {
            setBusy(null);
        }
    }

    return (
        <section className="page-section journal-drafts">
            <h2 className="section-heading">Drafts to review{pending.length ? ` (${pending.length})` : ''}</h2>
            {error && <div className="form-message form-message--error form-message--spaced">{error}</div>}
            {pending.length === 0 && <p className="form-hint">Nothing waiting.</p>}
            {pending.map((draft) => (
                <div key={draft.id} className="card journal-drafts__card">
                    <div className="journal-drafts__head">
                        <div>
                            <strong>{draft.memo}</strong>
                            <div className="table__note">
                                {formatDate(draft.entry_date)} &middot; drafted by {draft.created_by ?? 'someone'} with Claude
                                {draft.statement_line && <> &middot; settles &ldquo;{draft.statement_line.description}&rdquo; ({formatCurrency(Math.abs(draft.statement_line.cents) / 100)}) on the {formatDate(draft.statement_line.statement_date)} statement</>}
                            </div>
                        </div>
                        {canDecide && draft.can_decide && (
                            <div className="journal-drafts__actions">
                                <Button variant="secondary" disabled={busy === draft.id} onClick={() => decide(draft, 'discard')}>Discard</Button>
                                <Button variant="confirm" disabled={busy === draft.id} onClick={() => decide(draft, 'post')}>Post</Button>
                            </div>
                        )}
                    </div>
                    {draft.reason && <p className="journal-drafts__reason">{draft.reason}</p>}
                    <table className="table">
                        <thead>
                            <tr>
                                <th>Account</th>
                                <th className="table__secondary">Description</th>
                                <th className="table__cell--end">Debit</th>
                                <th className="table__cell--end">Credit</th>
                            </tr>
                        </thead>
                        <tbody>
                            {draft.lines.map((line, i) => (
                                <tr key={i}>
                                    <td>{line.account ? `${line.account.code} ${line.account.name}` : 'Missing account'}</td>
                                    <td className="table__secondary table__cell--muted">{line.description}</td>
                                    <td className="table__cell--end table__cell--numeric">{money(line.debit_cents)}</td>
                                    <td className="table__cell--end table__cell--numeric">{money(line.credit_cents)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    {!(canDecide && draft.can_decide) && <p className="form-hint">{canDecide ? 'You drafted this, so someone else (Bill or the accountant) posts or discards it.' : 'A super admin or the accountant posts or discards it.'}</p>}
                </div>
            ))}
            {decided.length > 0 && (
                <ul className="journal-drafts__decided">
                    {decided.map((draft) => (
                        <li key={draft.id}>
                            <Badge tone={draft.status === 'posted' ? 'success' : 'neutral'} label={draft.status === 'posted' ? `Posted #${draft.entry_number ?? ''}` : 'Discarded'} />
                            {' '}{draft.memo} <span className="table__cell--muted">({draft.decided_by})</span>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
