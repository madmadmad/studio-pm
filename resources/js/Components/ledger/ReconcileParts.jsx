import { useState } from 'react';
import { Eye } from '@phosphor-icons/react';
import Button from '../Button';
import MetricCard from '../MetricCard';
import { formatCurrency, formatShortDate } from '../../lib/format';

// The parts of a reconciliation page (Pages/Bookkeeping/Reconciliation),
// top to bottom, shared with the local-only preview that shows every one
// at once for styling (Pages/Dev/ReconcilePreview, /dev/reconcile).

export const money = (cents) => formatCurrency(cents / 100);

// Where the statement started, the cleared balance, where it ended, and
// the difference -- $0.00 to finish.
export function ReconcileFigures({ summary, isCard }) {
    const difference = summary.difference_cents;
    return (
        <div className="metric-grid">
            <MetricCard label={isCard ? 'Owed at last statement' : 'Last statement balance'} value={money(summary.starting_cents)} />
            <MetricCard label="Cleared balance" value={money(summary.cleared_balance_cents)} />
            <MetricCard label={isCard ? 'Owed per statement' : 'Statement balance'} value={money(summary.ending_cents)} />
            {/* Off: the page's one loud figure, filled red, as elsewhere. At
                $0.00 it's done: grey like the rest. */}
            <MetricCard label="Difference" value={money(difference)} tone={difference === 0 ? null : 'primary'} />
        </div>
    );
}

function Notice({ children }) {
    return (
        <p className="reconcile__notice page-section">{children}</p>
    );
}

// The statement's own beginning balance isn't where the books start.
export function StartOffNotice({ beginningOffCents, startingCents, followsOne }) {
    return (
        <Notice>
            {followsOne ? (
                <>The statement starts at {money(beginningOffCents)}, but the last reconciled statement ended at {money(startingCents)}: off by {money(Math.abs(beginningOffCents - startingCents))} before anything’s ticked. Check the previous month.</>
            ) : (
                <>The statement starts at {money(beginningOffCents)}, but no earlier statement is reconciled here, so the books start at {money(startingCents)}. Reconcile the months before this one first.</>
            )}
        </Notice>
    );
}

// The first day the bank's running balance (from its export) and the
// books' cleared balance differ.
export function FirstDayOffNotice({ firstDayOff }) {
    return (
        <Notice>
            The books and the bank first part ways on {formatShortDate(firstDayOff.date)}: the bank had {money(firstDayOff.bank_cents)} at the end of that day, the books’ cleared balance {money(firstDayOff.books_cents)}. Start looking there.
        </Notice>
    );
}

export function ReconcileError({ error }) {
    return <div className="form-message form-message--error page-section">{error}</div>;
}

// While it's open: Finish (at a $0.00 difference), and Cancel, which asks
// first. `confirming` opens it already asking (the preview).
export function FinishActions({ canFinish, busy, onFinish, onCancel, confirming = false }) {
    const [confirmCancel, setConfirmCancel] = useState(confirming);
    return (
        <div className="reconcile__actions page-section">
            <Button variant="confirm" onClick={onFinish} disabled={busy || !canFinish}>Finish reconciliation</Button>
            {confirmCancel ? (
                <span className="reconcile__confirm">
                    Drop this statement and untick everything?{' '}
                    <Button variant="link-accent" onClick={onCancel} disabled={busy}>Drop it</Button>{' '}
                    <Button variant="link" onClick={() => setConfirmCancel(false)}>Keep it</Button>
                </span>
            ) : (
                <Button variant="link" onClick={() => setConfirmCancel(true)}>Cancel reconciliation</Button>
            )}
        </div>
    );
}

// The latest finished statement, when nothing else is open.
export function ReopenActions({ busy, onReopen }) {
    return (
        <div className="reconcile__actions page-section">
            <Button variant="secondary" onClick={onReopen} disabled={busy}>Reopen to fix</Button>
            <span className="form-hint">Its entries can be changed again until it’s finished.</span>
        </div>
    );
}

// Lines on the bank's export the books don't have, each to add.
export function MissingLines({ rows, busy, onAdd }) {
    return (
        <div className="card card--padded page-section">
            <div className="section-label">On the statement, not in the books</div>
            <p className="form-hint">Add what’s really missing; it comes in uncategorized, to sort on Expenses or Income. Leave anything that’s a match the dates hid, and tick its entry below instead.</p>
            <ul className="detail-list">
                {rows.map((row) => (
                    <li key={row.index} className="detail-list__item detail-list__item--split">
                        <span>{formatShortDate(row.date)} · {row.description}</span>
                        <span className="reconcile__missing-amount">
                            <span className="u-tabular-nums">{money(row.cents)}</span>
                            <Button variant="link-accent" onClick={() => onAdd(row)} disabled={busy}>Add</Button>
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

// One checklist (money in, or money out): tick what's on the statement;
// "Not on statement" marks one looked at and not there.
export function ReconcileChecklist({ title, rows, editable, onToggle, onCheck }) {
    if (rows.length === 0) return null;
    const toLookAt = rows.filter((l) => !l.cleared && !l.checked).length;
    const rowClass = (line) => (line.cleared ? 'reconcile__line--cleared' : line.checked ? 'reconcile__line--checked' : undefined);

    return (
        <div className="card card--flush page-section">
            <table className="table reconcile__lines">
                <thead>
                    <tr>
                        <th className="reconcile__tick" aria-label="Cleared" />
                        <th>
                            {title}
                            {editable && <span className="reconcile__left">{toLookAt === 0 ? 'all looked at' : `${toLookAt} to look at`}</span>}
                        </th>
                        <th>Date</th>
                        <th className="table__cell--end">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((line) => (
                        <tr key={line.id} className={rowClass(line)}>
                            <td className="reconcile__tick">
                                <input
                                    type="checkbox"
                                    checked={line.cleared}
                                    disabled={!editable}
                                    onChange={() => onToggle(line)}
                                    aria-label={`Cleared: ${line.memo}`}
                                />
                            </td>
                            <td>
                                {line.memo} <span className="table__cell--muted">#{line.entry_number}</span>
                                {editable && !line.cleared && (
                                    <button
                                        type="button"
                                        onClick={() => onCheck(line)}
                                        className={`reconcile__mark${line.checked ? ' reconcile__mark--on' : ''}`}
                                        title={line.checked ? 'Looked at: not on this statement. Click to undo.' : 'Looked at: not on this statement'}
                                    >
                                        {line.checked ? <><Eye weight="fill" /> Not on statement</> : 'Not on statement'}
                                    </button>
                                )}
                            </td>
                            <td className="table__cell--muted">{formatShortDate(line.date)}</td>
                            <td className="table__cell--end table__cell--numeric">{money(Math.abs(line.cents))}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
