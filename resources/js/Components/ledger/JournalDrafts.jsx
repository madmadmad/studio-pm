import { useState } from 'react';
import Badge from '../Badge';
import Button from '../Button';
import { api } from '../../lib/api';
import { formatCurrency, formatDate, formatShortDate } from '../../lib/format';

const money = (cents) => (cents ? formatCurrency(cents / 100) : '');

// Journal entries drafted through the studio connector (Claude, working
// with someone on the team), above the journal until someone decides. A
// super admin or the accountant (never whoever drafted it) posts one -- it goes into the books as
// written, under their name -- or discards it. The last few decided stay
// listed under Recently decided, a posted one opening its entry
// (`onOpenEntry`, given the entry's id) when it's one of `entryIds`.
export default function JournalDrafts({ drafts, canDecide, onDecided, onOpenEntry, entryIds }) {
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
            <div className="journal-drafts__title">
                <h2 className="section-heading journal-drafts__heading">Drafts to review</h2>
                {pending.length > 0
                    ? <span className="count">{pending.length}</span>
                    : <span className="journal-drafts__none">Nothing waiting</span>}
            </div>
            {error && <div className="form-message form-message--error form-message--spaced">{error}</div>}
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
                <>
                    <div className="section-label section-label--tight journal-drafts__label">Recently decided</div>
                    <div className="card card--flush">
                        <table className="table">
                            <thead>
                                <tr>
                                    <th>No.</th>
                                    <th>Decided</th>
                                    <th>Memo</th>
                                    <th>Status</th>
                                    <th className="table__secondary">Drafted by</th>
                                    <th className="table__secondary">Decided by</th>
                                </tr>
                            </thead>
                            <tbody>
                                {decided.map((draft) => {
                                    const posted = draft.status === 'posted';
                                    const opens = posted && onOpenEntry && entryIds?.has(draft.entry_id);
                                    return (
                                        <tr key={draft.id} onClick={opens ? () => onOpenEntry(draft.entry_id) : undefined} className={opens ? 'table__row--link' : undefined}>
                                            <td className="table__cell--muted u-tabular-nums">{posted ? draft.entry_number : '—'}</td>
                                            <td>{draft.decided_at ? formatShortDate(draft.decided_at) : '—'}</td>
                                            <td className="table__cell--strong">{draft.memo}</td>
                                            <td><Badge tone={posted ? 'success' : 'neutral'} label={posted ? 'Posted' : 'Discarded'} /></td>
                                            <td className="table__secondary table__cell--muted">{draft.created_by ?? '—'}</td>
                                            <td className="table__secondary table__cell--muted">{draft.decided_by ?? '—'}</td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                </>
            )}
        </section>
    );
}
