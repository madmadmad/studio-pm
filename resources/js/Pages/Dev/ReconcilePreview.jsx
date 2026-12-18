import { Head } from '@inertiajs/react';
import { useState } from 'react';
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

// Local only (/dev/reconcile): every part a reconciliation page can show,
// with made-up figures, for styling. The first block stacks them as an open
// statement would, with nothing in between, so the spacing is the real
// page's; the variations follow, each under a caption. Built from the same
// parts as the page (Components/ledger/ReconcileParts), so a style change
// shows in both. Nothing here saves anything.

const OPEN = { starting_cents: 31504672, cleared_balance_cents: 32287410, ending_cents: 32315001, difference_cents: -27591 };
const BALANCED = { starting_cents: 31504672, cleared_balance_cents: 32315001, ending_cents: 32315001, difference_cents: 0 };

const MISSING = [
    { index: 4, date: '2026-11-03', description: 'BANK SERVICE CHARGE', cents: -1500 },
    { index: 9, date: '2026-11-18', description: 'MOBILE DEPOSIT REF 88421', cents: 26091 },
];

const LINES = [
    { id: 1, memo: 'Payment on invoice #1696', entry_number: 2744, date: '2026-11-02', cents: 555000, cleared: true, checked: false },
    { id: 2, memo: 'Payment on invoice #1708', entry_number: 2745, date: '2026-11-09', cents: 45500, cleared: false, checked: false },
    { id: 3, memo: 'Payment on invoice #1709', entry_number: 2746, date: '2026-11-21', cents: 45500, cleared: false, checked: true },
    { id: 4, memo: 'Buckeye Broadband', entry_number: 1988, date: '2026-11-25', cents: -10330, cleared: true, checked: false },
    { id: 5, memo: 'Payroll: DATA SERVICE CEN PAYROLL', entry_number: 2957, date: '2026-11-27', cents: -1549070, cleared: false, checked: false },
    { id: 6, memo: 'Columbia Gas', entry_number: 2012, date: '2026-11-28', cents: -8412, cleared: false, checked: true },
];

const noop = () => {};

function Variation({ title, children }) {
    return (
        <section className="reconcile-preview__variation">
            <h2 className="panel-title reconcile-preview__caption">{title}</h2>
            {children}
        </section>
    );
}

export default function ReconcilePreview() {
    // Ticking and "Not on statement" work here, on the sample lines only.
    const [lines, setLines] = useState(LINES);
    const toggle = (line) => setLines((all) => all.map((l) => (l.id === line.id ? { ...l, cleared: !l.cleared, checked: false } : l)));
    const check = (line) => setLines((all) => all.map((l) => (l.id === line.id ? { ...l, checked: !l.checked } : l)));
    const checklists = (editable) => (
        <>
            <ReconcileChecklist title="Deposits" rows={lines.filter((l) => l.cents > 0)} editable={editable} onToggle={toggle} onCheck={check} />
            <ReconcileChecklist title="Payments out" rows={lines.filter((l) => l.cents <= 0)} editable={editable} onToggle={toggle} onCheck={check} />
        </>
    );

    return (
        <AppLayout>
            <Head title="Reconcile preview" />
            <PageHeader
                back={{ href: '/bookkeeping/reconcile', label: 'Reconcile' }}
                title="Checking – Waterford Bank, Nov 30, 2026"
                subtitle="Tick each entry that’s on the statement. It’s done when the difference is $0.00."
            />

            {/* An open statement with everything showing, in the page's order. */}
            <ReconcileFigures summary={OPEN} isCard={false} />
            <StartOffNotice beginningOffCents={31512672} startingCents={OPEN.starting_cents} followsOne />
            <FirstDayOffNotice firstDayOff={{ date: '2026-11-18', bank_cents: 32041118, books_cents: 32015027 }} />
            <ReconcileError error="Couldn’t change that." />
            <FinishActions canFinish={false} busy={false} onFinish={noop} onCancel={noop} />
            <MissingLines rows={MISSING} busy={false} onAdd={noop} />
            {checklists(true)}

            <div className="reconcile-preview__variations">
                <Variation title="Statement starts off, before any month is reconciled">
                    <StartOffNotice beginningOffCents={31512672} startingCents={OPEN.starting_cents} followsOne={false} />
                </Variation>

                <Variation title="Cancel reconciliation, clicked">
                    <FinishActions canFinish={false} busy={false} onFinish={noop} onCancel={noop} confirming />
                </Variation>

                <Variation title="Difference at $0.00: Finish turns on">
                    <ReconcileFigures summary={BALANCED} isCard={false} />
                    <FinishActions canFinish busy={false} onFinish={noop} onCancel={noop} />
                </Variation>

                <Variation title="Credit card wording">
                    <ReconcileFigures summary={OPEN} isCard />
                </Variation>

                <Variation title="Finished: the latest statement, with Reopen">
                    {/* The page header's subtitle, with its own spacing below. */}
                    <div className="page-header">
                        <p className="page-header__subtitle">Reconciled Dec 9, 2026 by Liz Allen.</p>
                    </div>
                    <ReconcileFigures summary={BALANCED} isCard={false} />
                    <ReopenActions busy={false} onReopen={noop} />
                    {checklists(false)}
                </Variation>

                <Variation title="No entries up to the statement date">
                    <p className="form-hint">No entries on this account up to the statement date.</p>
                </Variation>
            </div>
        </AppLayout>
    );
}
