import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { DownloadSimple, FilePdf } from '@phosphor-icons/react';
import AppLayout from '../../Layouts/AppLayout';
import PageHeader from '../../Components/PageHeader';
import {
    FinishActions,
    FirstDayOffNotice,
    MissingLines,
    ReconcileChecklist,
    ReconcileError,
    ReconcileFigures,
    ReopenActions,
    StartOffNotice,
} from '../../Components/ledger/ReconcileParts';
import { api } from '../../lib/api';
import { formatDate } from '../../lib/format';
import { useReadOnly } from '../../lib/permissions';

// One statement being reconciled (or once reconciled). The account's
// entries up to the statement date that no earlier statement covers, each
// ticked once it's on this one -- the export's matches already ticked --
// and the running difference from the statement's ending balance. Lines on
// the export the books don't have can be added from here. It finishes at a
// difference of $0.00; the latest finished one can be reopened to fix.
export default function Reconciliation({ reconciliation: r, summary: initialSummary, lines: initialLines, missing, has_export: hasExport, first_day_off: firstDayOff }) {
    const readOnly = useReadOnly();
    const editable = !readOnly && !r.completed_at;
    const [lines, setLines] = useState(initialLines);
    const [summary, setSummary] = useState(initialSummary);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const inLabel = r.is_card ? 'Payments & credits' : 'Deposits';
    const outLabel = r.is_card ? 'Charges' : 'Payments out';

    async function run(action) {
        setBusy(true);
        setError('');
        try {
            await action();
        } catch (err) {
            setError(err.message || 'That didn’t work.');
        } finally {
            setBusy(false);
        }
    }

    async function toggle(line) {
        const cleared = !line.cleared;
        // Ticked, it's on the statement after all: no longer "not on it".
        setLines((current) => current.map((l) => (l.id === line.id ? { ...l, cleared, checked: cleared ? false : l.checked } : l)));
        try {
            setSummary(await api.post(`/api/reconciliations/${r.id}/lines/${line.id}`, { cleared }));
        } catch (err) {
            setLines((current) => current.map((l) => (l.id === line.id ? { ...l, cleared: line.cleared, checked: line.checked } : l)));
            setError(err.message || 'Couldn’t change that.');
        }
    }

    // Looked at, and not on this statement: marked so it isn't looked up
    // again (or the mark taken off).
    async function check(line) {
        const checked = !line.checked;
        setLines((current) => current.map((l) => (l.id === line.id ? { ...l, checked } : l)));
        try {
            await api.post(`/api/reconciliations/${r.id}/lines/${line.id}/checked`, { checked });
        } catch (err) {
            setLines((current) => current.map((l) => (l.id === line.id ? { ...l, checked: !checked } : l)));
            setError(err.message || 'Couldn’t change that.');
        }
    }

    // Fresh state, not just fresh props: lines and summary are held in
    // state, so a line just added (or a finish/reopen) shows at once.
    const reload = () => router.reload({ preserveState: false, preserveScroll: true });
    const finish = () => run(async () => { await api.post(`/api/reconciliations/${r.id}/finish`); reload(); });
    const reopen = () => run(async () => { await api.post(`/api/reconciliations/${r.id}/reopen`); reload(); });
    const cancel = () => run(async () => { await api.delete(`/api/reconciliations/${r.id}`); router.visit('/bookkeeping/reconcile'); });
    const add = (row) => run(async () => { await api.post(`/api/reconciliations/${r.id}/rows/${row.index}/add`); reload(); });

    const difference = summary.difference_cents;

    return (
        <AppLayout>
            <Head title={`Reconcile ${r.account}`} />
            <PageHeader
                back={{ href: '/bookkeeping/reconcile', label: 'Reconcile' }}
                title={`${r.account}, ${formatDate(r.statement_date)}`}
                subtitle={r.completed_at
                    ? `Reconciled ${formatDate(r.completed_at)}${r.completed_by ? ` by ${r.completed_by}` : ''}.`
                    : 'Tick each entry that’s on the statement. It’s done when the difference is $0.00.'}
                actions={(
                    <>
                        {r.has_statement_file && (
                            <a href={`/bookkeeping/reconcile/${r.id}/statement`} target="_blank" rel="noopener" className="btn btn--secondary">
                                <FilePdf /> Statement (PDF)
                            </a>
                        )}
                        <a href={`/bookkeeping/reconcile/${r.id}.csv`} className="btn btn--secondary">
                            <DownloadSimple /> Report (CSV)
                        </a>
                    </>
                )}
            />

            <ReconcileFigures summary={summary} isCard={r.is_card} />

            {r.beginning_off_cents !== null && (
                <StartOffNotice beginningOffCents={r.beginning_off_cents} startingCents={summary.starting_cents} followsOne={r.follows_one} />
            )}
            {firstDayOff && difference !== 0 && <FirstDayOffNotice firstDayOff={firstDayOff} />}

            {error && <ReconcileError error={error} />}

            {editable && <FinishActions canFinish={difference === 0} busy={busy} onFinish={finish} onCancel={cancel} />}
            {!readOnly && r.can_reopen && <ReopenActions busy={busy} onReopen={reopen} />}

            {editable && hasExport && missing.length > 0 && <MissingLines rows={missing} busy={busy} onAdd={add} />}

            <ReconcileChecklist title={inLabel} rows={lines.filter((l) => l.cents > 0)} editable={editable} onToggle={toggle} onCheck={check} />
            <ReconcileChecklist title={outLabel} rows={lines.filter((l) => l.cents <= 0)} editable={editable} onToggle={toggle} onCheck={check} />
            {lines.length === 0 && <p className="form-hint">No entries on this account up to the statement date.</p>}
        </AppLayout>
    );
}
