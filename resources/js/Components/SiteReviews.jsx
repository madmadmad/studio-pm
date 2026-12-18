import { useCallback, useEffect, useState } from 'react';
import { ArrowSquareOut, Check, DotsThree, Trash } from '@phosphor-icons/react';
import ActionMenu from './ActionMenu';
import AutoResizeTextarea from './AutoResizeTextarea';
import Badge from './Badge';
import Button from './Button';
import Drawer, { DrawerByline, DrawerDate } from './Drawer';
import EmptyState from './EmptyState';
import RowActions from './RowActions';
import TabToolbar from './TabToolbar';
import { api } from '../lib/api';
import { copyToClipboard } from '../lib/clipboard';
import { echo } from '../lib/echo';
import { formatShortDate } from '../lib/format';

// A project's Site Reviews tab: the dev sites opened for client comments
// (each with its review link and the script tag to add to the site), and
// the pins left on them, grouped by page, each checked off here when it's
// done (which resolves it on the site too). Pins and their threads come
// from the embed (resources/js/embed); a new pin, a reply or a pin checked
// off anywhere refreshes this over Reverb.
export default function SiteReviewsTab({ project }) {
    const [reviews, setReviews] = useState(null);
    const [canDelete, setCanDelete] = useState(false);
    const [error, setError] = useState('');
    const [editing, setEditing] = useState(null); // 'new' or a review
    const [openComment, setOpenComment] = useState(null); // { reviewId, commentId }

    const load = useCallback(() => {
        api.get(`/api/projects/${project.id}/site-reviews`)
            .then((data) => {
                setReviews(data.reviews);
                setCanDelete(Boolean(data.can_delete_comments));
            })
            .catch((err) => setError(err.message || 'Could not load site reviews.'));
    }, [project.id]);

    useEffect(() => {
        load();
        const onVisible = () => document.visibilityState === 'visible' && load();
        document.addEventListener('visibilitychange', onVisible);

        const client = echo();
        const name = `site-reviews.${project.id}`;
        client?.private(name).listen('.site-reviews.activity', load);

        return () => {
            document.removeEventListener('visibilitychange', onVisible);
            client?.leave(name);
        };
    }, [project.id, load]);

    const comment = openComment && reviews
        ?.find((r) => r.id === openComment.reviewId)?.pages.flatMap((p) => p.comments).find((c) => c.id === openComment.commentId);
    const commentReview = openComment && reviews?.find((r) => r.id === openComment.reviewId);

    const openCount = reviews?.reduce((sum, r) => sum + r.open_count, 0) ?? 0;

    return (
        <div>
            <TabToolbar
                summary={openCount > 0 ? <div className="toolbar__summary"><span className="count">{openCount}</span> open {openCount === 1 ? 'comment' : 'comments'}</div> : null}
                addLabel="New site review"
                onAdd={() => setEditing('new')}
            />

            {error && <div className="form-message form-message--error page-section--tight">{error}</div>}

            {reviews && reviews.length === 0 && (
                <EmptyState text="No site reviews yet. Add one to let the client pin comments on the dev site." />
            )}

            {reviews?.map((review) => (
                <ReviewCard
                    key={review.id}
                    project={project}
                    review={review}
                    onChange={setReviews}
                    onEdit={() => setEditing(review)}
                    onOpenComment={(c) => setOpenComment({ reviewId: review.id, commentId: c.id })}
                />
            ))}

            {editing && (
                <ReviewDrawer
                    project={project}
                    review={editing === 'new' ? null : editing}
                    onSaved={setReviews}
                    onClose={() => setEditing(null)}
                />
            )}

            {comment && (
                <CommentDrawer
                    review={commentReview}
                    comment={comment}
                    canDelete={canDelete}
                    onChange={setReviews}
                    onClose={() => setOpenComment(null)}
                />
            )}
        </div>
    );
}

function ReviewCard({ project, review, onChange, onEdit, onOpenComment }) {
    const [copied, setCopied] = useState(null);

    async function copy(what, text) {
        await copyToClipboard(text);
        setCopied(what);
        setTimeout(() => setCopied((c) => (c === what ? null : c)), 2000);
    }

    async function run(request) {
        try {
            const data = await request();
            if (data?.reviews) onChange(data.reviews);
        } catch (err) {
            alert(err.message || 'Could not save that.');
        }
    }

    function toggleActive() {
        run(() => api.patch(`/api/site-reviews/${review.id}`, { is_active: !review.is_active }));
    }

    function newLink() {
        if (!confirm('Make a new review link? The current link stops working for everyone who has it.')) return;
        run(() => api.post(`/api/site-reviews/${review.id}/token`));
    }

    function remove() {
        if (!confirm(`Delete “${review.name}” and all its comments?`)) return;
        run(async () => {
            await api.delete(`/api/site-reviews/${review.id}`);
            const data = await api.get(`/api/projects/${project.id}/site-reviews`);
            return data;
        });
    }

    const total = review.pages.reduce((sum, p) => sum + p.comments.length, 0);

    return (
        <section className="card card--flush site-review page-section">
            <div className="site-review__head">
                <div className="site-review__title">
                    <h3 className="site-review__name">{review.name}</h3>
                    <Badge tone={review.is_active ? 'success' : 'neutral'} label={review.is_active ? 'Active' : 'Off'} />
                </div>
                <a className="site-review__url link" href={review.dev_url} target="_blank" rel="noreferrer">
                    {review.dev_url.replace(/^https?:\/\//, '')}
                    <ArrowSquareOut aria-hidden="true" />
                </a>
                <div className="site-review__actions">
                    <Button variant="secondary" onClick={() => copy('link', review.review_link)} disabled={!review.is_active}>
                        {copied === 'link' ? 'Copied' : 'Copy review link'}
                    </Button>
                    <Button variant="secondary" onClick={() => copy('script', review.script_tag)}>
                        {copied === 'script' ? 'Copied' : 'Copy script tag'}
                    </Button>
                    <ActionMenu
                        label="Review options"
                        icon={<DotsThree size={16} weight="bold" />}
                        items={[
                            { label: 'Edit', onSelect: onEdit },
                            { label: review.is_active ? 'Turn off' : 'Turn on', onSelect: toggleActive },
                            { label: 'New review link', onSelect: newLink },
                            { label: 'Delete', onSelect: remove, danger: true },
                        ]}
                    />
                </div>
            </div>

            {total === 0 ? (
                <p className="site-review__empty">No comments yet. Add the script tag to the site, then open the review link.</p>
            ) : (
                review.pages.map((page) => (
                    <div key={page.key} className="site-review__page">
                        <div className="section-label section-label--tight site-review__page-label">
                            {page.title ? <span>{page.title}</span> : null}
                            <span className="site-review__path">{page.path}</span>
                        </div>
                        {page.comments.map((c) => (
                            <CommentRow key={c.id} comment={c} onOpen={() => onOpenComment(c)} onToggle={() => run(() => toggleStatus(c))} />
                        ))}
                    </div>
                ))
            )}
        </section>
    );
}

function CommentRow({ comment, onOpen, onToggle }) {
    const resolved = comment.status === 'resolved';

    return (
        <div onClick={onOpen} className={`grid-row grid-row--action grid-row--link site-review__row${resolved ? ' site-review__row--resolved' : ''}`}>
            <div className="site-review__lead">
                <button
                    type="button"
                    onClick={(e) => {
                        e.stopPropagation();
                        onToggle();
                    }}
                    aria-label={resolved ? 'Reopen this comment' : 'Mark this comment resolved'}
                    title={resolved ? `Resolved${comment.resolved_by ? ` by ${comment.resolved_by}` : ''} · click to reopen` : 'Mark resolved'}
                    className={`subtask-list__check${resolved ? ' subtask-list__check--done' : ''}`}
                >
                    {resolved && <Check size={12} weight="bold" />}
                </button>
                <span className="site-review__body">{comment.body}</span>
            </div>
            <div className="site-review__meta">
                {comment.author_name}
                {comment.replies.length > 0 && <span className="site-review__replies"> · {comment.replies.length} {comment.replies.length === 1 ? 'reply' : 'replies'}</span>}
            </div>
            <div className="site-review__date">{formatShortDate(comment.created_at)}</div>
            <RowActions openLabel="Open comment" />
        </div>
    );
}

// Checked off or reopened, from a row's checkbox or the drawer.
function toggleStatus(comment) {
    return api.patch(`/api/review-comments/${comment.id}`, { status: comment.status === 'resolved' ? 'open' : 'resolved' });
}

function CommentDrawer({ review, comment, canDelete, onChange, onClose }) {
    const [reply, setReply] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const resolved = comment.status === 'resolved';

    async function send(e) {
        e.preventDefault();
        if (!reply.trim()) return;
        setBusy(true);
        setError('');
        try {
            const data = await api.post(`/api/review-comments/${comment.id}/replies`, { body: reply.trim() });
            onChange(data.reviews);
            setReply('');
        } catch (err) {
            setError(err.message || 'Could not send that reply.');
        } finally {
            setBusy(false);
        }
    }

    async function toggle() {
        setBusy(true);
        try {
            const data = await toggleStatus(comment);
            onChange(data.reviews);
        } catch (err) {
            setError(err.message || 'Could not change that.');
        } finally {
            setBusy(false);
        }
    }

    // Super admins only: the comment and its replies, from here and the site.
    async function remove() {
        if (!confirm('Delete this comment and its replies? It disappears from the site too.')) return;
        setBusy(true);
        try {
            const data = await api.delete(`/api/review-comments/${comment.id}`);
            onClose();
            onChange(data.reviews);
        } catch (err) {
            setError(err.message || 'Could not delete this comment.');
            setBusy(false);
        }
    }

    return (
        <Drawer
            onClose={onClose}
            actions={
                <>
                    <button type="button" className="text-action" onClick={toggle} disabled={busy}>
                        {resolved ? 'Reopen' : 'Mark resolved'}
                    </button>
                    {canDelete && (
                        <button type="button" onClick={remove} disabled={busy} title="Delete comment" aria-label="Delete comment" className="icon-btn icon-btn--danger drawer__action">
                            <Trash />
                        </button>
                    )}
                </>
            }
        >
            <DrawerByline>
                <DrawerDate label="Left" date={comment.created_at} />
            </DrawerByline>
            <h2 className="drawer__title">{review.name}</h2>

            <div className="drawer__section drawer__section--divided">
                <div className="site-review__links">
                    <Badge tone={resolved ? 'neutral' : 'primary'} label={resolved ? 'Resolved' : 'Open'} />
                    {resolved && comment.resolved_by && <span className="site-review__resolved-by">by {comment.resolved_by}</span>}
                    <a className="btn btn--secondary site-review__see" href={comment.pin_link} target="_blank" rel="noreferrer">
                        See it on the site
                        <ArrowSquareOut aria-hidden="true" />
                    </a>
                </div>
            </div>

            <div className="drawer__section">
                <div className="site-review__thread">
                    <ThreadMessage name={comment.author_name} email={comment.author_email} at={comment.created_at} body={comment.body} />
                    {comment.replies.map((r) => (
                        <ThreadMessage key={r.id} name={r.author_name} at={r.created_at} body={r.body} team={r.is_team} />
                    ))}
                </div>
            </div>

            <form onSubmit={send} className="drawer__section">
                <div className="section-label section-label--tight">Reply</div>
                <AutoResizeTextarea
                    value={reply}
                    onChange={(e) => setReply(e.target.value)}
                    placeholder="Shows on the pin, on the site…"
                    className="input"
                />
                {error && <div className="form-message form-message--error">{error}</div>}
                <div className="form-actions">
                    <Button type="submit" variant="confirm" disabled={busy || !reply.trim()}>Reply</Button>
                </div>
            </form>
        </Drawer>
    );
}

function ThreadMessage({ name, email, at, body, team }) {
    return (
        <div className="site-review__message">
            <div className="site-review__message-meta">
                <strong>{name}</strong>
                {team && <Badge tone="info" label="Team" />}
                {email && <span>{email}</span>}
                <span>{formatShortDate(at)}</span>
            </div>
            <div className="site-review__message-body">{body}</div>
        </div>
    );
}

// A new review, or changing one: its name, the dev site, and any more
// addresses the site is opened at (www and not, a second dev host).
function ReviewDrawer({ project, review, onSaved, onClose }) {
    const [form, setForm] = useState({
        name: review?.name ?? '',
        dev_url: review?.dev_url ?? '',
        extra: (review?.allowed_origins ?? []).filter((o) => review && o !== originOf(review.dev_url)).join('\n'),
    });
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState('');

    async function save(e) {
        e.preventDefault();
        setSaving(true);
        setError('');
        const payload = {
            name: form.name,
            dev_url: form.dev_url.trim(),
            allowed_origins: form.extra.split(/[\s,]+/).map((s) => s.trim()).filter(Boolean),
        };
        try {
            const data = review
                ? await api.patch(`/api/site-reviews/${review.id}`, payload)
                : await api.post(`/api/projects/${project.id}/site-reviews`, payload);
            onSaved(data.reviews);
            onClose();
        } catch (err) {
            setError(err.message || 'Could not save this review.');
        } finally {
            setSaving(false);
        }
    }

    return (
        <Drawer onClose={onClose}>
            <h2 className="drawer__title">{review ? 'Edit site review' : 'New site review'}</h2>
            <form onSubmit={save}>
                <div className="drawer__section drawer__section--divided">
                    <div className="section-label section-label--tight">Name</div>
                    <input required autoFocus value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })} placeholder="Homepage redesign review" className="input input--xs" />
                </div>
                <div className="drawer__section">
                    <div className="section-label section-label--tight">Dev site</div>
                    <input required type="url" value={form.dev_url} onChange={(e) => setForm({ ...form, dev_url: e.target.value })} placeholder="https://dev.example.com" className="input input--xs" />
                    <p className="form-hint">The review link opens this page. Comments are allowed from this site.</p>
                </div>
                <div className="drawer__section">
                    <div className="section-label section-label--tight">Other addresses</div>
                    <AutoResizeTextarea
                        value={form.extra}
                        onChange={(e) => setForm({ ...form, extra: e.target.value })}
                        placeholder="https://www.dev.example.com"
                        className="input"
                    />
                    <p className="form-hint">Optional. One per line, if the site is also opened at another address (with and without www, a second dev host).</p>
                </div>

                {error && <div className="form-message form-message--error drawer__section">{error}</div>}

                <div className="form-actions">
                    <Button type="submit" variant="confirm" disabled={saving}>{review ? 'Save' : 'Create review'}</Button>
                </div>
            </form>
        </Drawer>
    );
}

function originOf(url) {
    try {
        return new URL(url).origin;
    } catch {
        return null;
    }
}
