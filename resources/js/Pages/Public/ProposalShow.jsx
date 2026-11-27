import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { DownloadSimple, FilePdf } from '@phosphor-icons/react';
import DocumentFrom from '../../Components/DocumentFrom';
import { formatCurrency, formatDate } from '../../lib/format';
import { api } from '../../lib/api';
import { isBlankRichText } from '../../lib/richText';
import ProposalTeam from '../../Components/ProposalTeam';
import ProposalAbout from '../../Components/ProposalAbout';
import ProposalFeeSummary from '../../Components/ProposalFeeSummary';
import DetailField from '../../Components/DocumentDetailField';
import { useReportOpened } from '../../lib/reportOpened';

export default function ProposalShow({ proposal, token, studio }) {
    useReportOpened();
    const { branding } = usePage().props;
    const [status, setStatus] = useState(proposal.status);
    const [accepting, setAccepting] = useState(false);

    async function accept() {
        setAccepting(true);
        try {
            await api.post(`/api/proposals/${token}/accept`);
            setStatus('accepted');
        } finally {
            setAccepting(false);
        }
    }

    return (
        <div className="document-page">
            <Head title={proposal.title} />
            <div className="document">
                <a
                    href={`/p/${token}/pdf`}
                    title="Download PDF"
                    aria-label="Download PDF"
                    className="icon-btn icon-btn--secondary icon-btn--lg document__download"
                >
                    <DownloadSimple />
                </a>
                <img src={branding.logo} alt={branding.name} className="document__logo" />

                <h1 className="document__title document__title--spaced">
                    <span className="document__title-prefix">Proposal</span>
                    {proposal.title}
                </h1>

                {/* Same header as the public invoice. */}
                <div className="document__details">
                    <div className="document__details-row">
                        <DocumentFrom studio={studio} />
                        <div>
                            <div className="section-label section-label--ruled">Client</div>
                            <div className="document__party-name">{proposal.company.name}</div>
                            {proposal.project && <div className="document__muted">{proposal.project.name}</div>}
                        </div>
                    </div>
                    {/* When it's from, and how long it's good for (until it's accepted). */}
                    <div className="document__details-row document__details-row--fields">
                        <DetailField label="Date">{formatDate(proposal.dates.date)}</DetailField>
                        {status === 'accepted' ? (
                            <DetailField label="Accepted">{formatDate(proposal.dates.accepted_on ?? new Date().toISOString())}</DetailField>
                        ) : (
                            <DetailField label="Valid until">
                                {formatDate(proposal.dates.valid_until)}
                                <span className="document__muted"> ({proposal.dates.valid_days} days)</span>
                            </DetailField>
                        )}
                    </div>
                </div>

                {proposal.items.length === 0 && proposal.estimate_amount && (
                    <div className="document__estimate">Estimate: {formatCurrency(proposal.estimate_amount)}</div>
                )}

                {/* Only with a scope of work: its rule would otherwise sit
                    over nothing, above the estimate. */}
                {!isBlankRichText(proposal.body) && (
                    <div
                        className="prose document__body"
                        dangerouslySetInnerHTML={{ __html: proposal.body }}
                    />
                )}

                {proposal.disclaimer && <p className="document__disclaimer">{proposal.disclaimer}</p>}

                {proposal.items.length > 0 && <ProposalFeeSummary proposal={proposal} />}

                {status === 'accepted' ? (
                    <div className="document__notice">
                        Accepted{proposal.accepted_at ? ` on ${formatDate(proposal.accepted_at)}` : ''}. Thank you!
                    </div>
                ) : (
                    <button
                        onClick={accept}
                        disabled={accepting}
                        className="btn btn--lg btn--accent"
                    >
                        {accepting ? 'Accepting…' : 'Accept Proposal'}
                    </button>
                )}

                {/* The studio's contract: accepting the proposal is agreeing to it. */}
                {proposal.contract_url && (
                    <p className="document__contract">
                        {status === 'accepted'
                            ? <>This proposal was accepted under the terms of {studio.name || 'our'}{studio.name ? '’s' : ''} contract. </>
                            : <>By accepting this proposal, you agree to the terms of {studio.name || 'our'}{studio.name ? '’s' : ''} contract. </>}
                        <a href={proposal.contract_url} target="_blank" rel="noopener" className="document__contract-link">
                            <FilePdf aria-hidden="true" /> Read the contract (PDF)
                        </a>
                    </p>
                )}

                <ProposalTeam team={proposal.team} />
                <ProposalAbout about={proposal.about} />
            </div>
        </div>
    );
}
