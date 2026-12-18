import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'preact/hooks';
import { computePosition, flip, offset, shift } from '@floating-ui/dom';
import { captureAnchor, currentPageUrl, forgetElements, resolveAnchor } from './anchor';
import { loadIdentity, saveIdentity } from './storage';

const POLL_MS = 15000;

// Review mode on a client's dev site: the toolbar, the page's pins, and the
// popovers for a new comment and for a pin's thread. Everything here lives
// in a shadow root (review.jsx), so the site's CSS and ours never meet.
export default function App({ api, host, onClose }) {
    const [review, setReview] = useState(null);
    const [fatal, setFatal] = useState(null);
    const [comments, setComments] = useState([]);
    const [pageUrl, setPageUrl] = useState(currentPageUrl);
    const [placing, setPlacing] = useState(false);
    const [draft, setDraft] = useState(null);
    const [openId, setOpenId] = useState(null);
    const [showResolved, setShowResolved] = useState(false);
    const [identity, setIdentity] = useState(loadIdentity);
    const [highlight, setHighlight] = useState(null);

    const pinRefs = useRef(new Map());
    const draftPinRef = useRef(null);
    const popoverRef = useRef(null);
    const deepLinkRef = useRef(readDeepLink());

    // A closed review or a link not valid here ends review mode; anything
    // else (a blip on the server, the network) is tried again shortly.
    const fail = useCallback((error, retry) => {
        if (error.closed) setFatal('This review has been closed.');
        else if (error.status === 401 || error instanceof TypeError) setFatal('This review link isn’t valid on this site.');
        else if (retry) setTimeout(retry, 3000);
    }, []);

    // The review itself, once.
    useEffect(() => {
        const get = () => api.review().then(setReview).catch((e) => fail(e, get));
        get();
    }, [api, fail]);

    // This page's pins: on arriving, on moving to another page (sites that
    // change pages without reloading too), and every so often while the
    // tab is in view, so others' comments and the team's resolving show up.
    const load = useCallback(function get() {
        return api.comments(pageUrl).then((data) => setComments(data.comments)).catch((e) => fail(e, get));
    }, [api, pageUrl, fail]);

    useEffect(() => {
        forgetElements();
        setComments([]);
        setOpenId((id) => (deepLinkRef.current ? id : null));
        load();
    }, [load]);

    useEffect(() => {
        const poll = setInterval(() => {
            if (document.visibilityState === 'visible') load();
        }, POLL_MS);
        const watchUrl = setInterval(() => {
            const next = currentPageUrl();
            setPageUrl((current) => (current === next ? current : next));
        }, 1000);
        const onVisible = () => document.visibilityState === 'visible' && load();
        document.addEventListener('visibilitychange', onVisible);
        return () => {
            clearInterval(poll);
            clearInterval(watchUrl);
            document.removeEventListener('visibilitychange', onVisible);
        };
    }, [load]);

    // A link from studio-pm straight to a pin (#review-pin-12): open its
    // thread and bring it into view, once its pins are here.
    useEffect(() => {
        const id = deepLinkRef.current;
        if (!id) return;
        const comment = comments.find((c) => c.id === id);
        if (!comment) return;
        deepLinkRef.current = null;
        if (comment.status === 'resolved') setShowResolved(true);
        setOpenId(id);
        const { y } = resolveAnchor(comment.anchor);
        window.scrollBy({ top: y - window.innerHeight / 2, behavior: 'smooth' });
        history.replaceState(history.state, '', window.location.href.replace(/#review-pin-\d+$/, ''));
    }, [comments]);

    const visible = useMemo(
        () => comments.map((c, i) => ({ ...c, number: i + 1 })).filter((c) => showResolved || c.status !== 'resolved' || c.id === openId),
        [comments, showResolved, openId],
    );
    const resolvedCount = comments.filter((c) => c.status === 'resolved').length;
    const openComment = comments.find((c) => c.id === openId) || null;

    // Every pin is placed from its anchor's live position -- on scroll (the
    // page or anything in it), resize, the page changing size or shape, and
    // a slow tick for carousels and animations that move things quietly.
    const layout = useCallback(() => {
        for (const comment of visible) {
            const el = pinRefs.current.get(comment.id);
            if (!el) continue;
            place(el, resolveAnchor(comment.anchor));
        }
        if (draft && draftPinRef.current) place(draftPinRef.current, resolveAnchor(draft.anchor));

        const reference = draft ? draftPinRef.current : openId ? pinRefs.current.get(openId) : null;
        const floating = popoverRef.current;
        if (reference && floating) {
            computePosition(reference, floating, {
                strategy: 'fixed',
                placement: 'right-start',
                middleware: [offset(12), flip({ fallbackPlacements: ['left-start', 'bottom', 'top'] }), shift({ padding: 12 })],
            }).then(({ x, y }) => {
                floating.style.transform = `translate(${Math.round(x)}px, ${Math.round(y)}px)`;
                floating.style.visibility = 'visible';
            });
        }
    }, [visible, draft, openId]);

    useLayoutEffect(() => {
        layout();
    });

    useEffect(() => {
        let frame = null;
        const schedule = () => {
            if (frame) return;
            frame = requestAnimationFrame(() => {
                frame = null;
                layout();
            });
        };
        window.addEventListener('scroll', schedule, { capture: true, passive: true });
        window.addEventListener('resize', schedule);
        const resizeObserver = new ResizeObserver(schedule);
        resizeObserver.observe(document.documentElement);
        if (document.body) resizeObserver.observe(document.body);
        const mutationObserver = new MutationObserver((records) => {
            if (records.some((r) => !host.contains(r.target))) {
                forgetElements();
                schedule();
            }
        });
        mutationObserver.observe(document.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'style'] });
        const tick = setInterval(schedule, 500);
        return () => {
            window.removeEventListener('scroll', schedule, { capture: true });
            window.removeEventListener('resize', schedule);
            resizeObserver.disconnect();
            mutationObserver.disconnect();
            clearInterval(tick);
            if (frame) cancelAnimationFrame(frame);
        };
    }, [layout, host]);

    // Keys: C to comment, Escape to back out of whatever's open.
    useEffect(() => {
        function onKey(event) {
            const typing = isTyping(event);
            if (event.key === 'Escape') {
                if (draft) setDraft(null);
                else if (placing) setPlacing(false);
                else if (openId) setOpenId(null);
                return;
            }
            if (!typing && !event.metaKey && !event.ctrlKey && !event.altKey && (event.key === 'c' || event.key === 'C')) {
                event.preventDefault();
                setOpenId(null);
                setDraft(null);
                setPlacing((p) => !p);
            }
        }
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [draft, placing, openId]);

    // Placing a pin: the overlay takes the pointer (so nothing on the site
    // is clicked), and the element under it is found beneath the overlay.
    function elementAt(x, y) {
        return document.elementsFromPoint(x, y).find((el) => el !== host && !host.contains(el) && el !== document.documentElement) || document.body;
    }

    function onOverlayMove(event) {
        const el = elementAt(event.clientX, event.clientY);
        const rect = el.getBoundingClientRect();
        setHighlight({ left: rect.left, top: rect.top, width: rect.width, height: rect.height });
    }

    function onOverlayClick(event) {
        event.preventDefault();
        const el = elementAt(event.clientX, event.clientY);
        setDraft({ anchor: captureAnchor(el, event.clientX, event.clientY) });
        setPlacing(false);
        setHighlight(null);
    }

    async function postComment({ body, name, email }) {
        const who = identity || { name, email };
        const { comment } = await api.createComment({
            ...draft.anchor,
            page_url: currentPageUrl(),
            page_title: document.title.slice(0, 255) || null,
            body,
            author_name: who.name,
            author_email: who.email,
        });
        if (!identity) {
            saveIdentity(who);
            setIdentity(who);
        }
        setComments((list) => [...list, comment]);
        setDraft(null);
        setOpenId(comment.id);
    }

    async function postReply(comment, { body, name, email }) {
        const who = identity || { name, email };
        const { comment: updated } = await api.reply(comment.id, { body, author_name: who.name, author_email: who.email });
        if (!identity) {
            saveIdentity(who);
            setIdentity(who);
        }
        replace(updated);
    }

    async function toggleResolved(comment) {
        const { comment: updated } = await api.setStatus(comment.id, comment.status === 'resolved' ? 'open' : 'resolved', identity?.name);
        replace(updated);
        if (updated.status === 'resolved' && !showResolved) setOpenId(null);
    }

    function replace(updated) {
        setComments((list) => list.map((c) => (c.id === updated.id ? updated : c)));
    }

    function forgetMe() {
        saveIdentity(null);
        setIdentity(null);
    }

    if (fatal) {
        return (
            <div class="sr-toolbar" role="region" aria-label="Site review">
                <Logomark />
                <span class="sr-toolbar__title">{fatal}</span>
                <button type="button" class="sr-btn sr-btn--ghost" onClick={onClose}>Close</button>
            </div>
        );
    }

    return (
        <>
            {placing && (
                <div class="sr-overlay" onMouseMove={onOverlayMove} onMouseLeave={() => setHighlight(null)} onClick={onOverlayClick}>
                    {highlight && <div class="sr-highlight" style={{ left: `${highlight.left}px`, top: `${highlight.top}px`, width: `${highlight.width}px`, height: `${highlight.height}px` }} />}
                </div>
            )}

            <div class="sr-pins">
                {visible.map((comment) => (
                    <button
                        key={comment.id}
                        type="button"
                        ref={(el) => (el ? pinRefs.current.set(comment.id, el) : pinRefs.current.delete(comment.id))}
                        class={`sr-pin${comment.status === 'resolved' ? ' sr-pin--resolved' : ''}${comment.id === openId ? ' sr-pin--active' : ''}`}
                        aria-label={`Comment ${comment.number} by ${comment.author_name}`}
                        onClick={() => {
                            setDraft(null);
                            setPlacing(false);
                            setOpenId((id) => (id === comment.id ? null : comment.id));
                        }}
                    >
                        {comment.status === 'resolved' ? '✓' : comment.number}
                    </button>
                ))}
                {draft && <span ref={draftPinRef} class="sr-pin sr-pin--draft" aria-hidden="true">+</span>}
            </div>

            {draft && (
                <div class="sr-popover" ref={popoverRef} role="dialog" aria-label="New comment">
                    <Composer
                        identity={identity}
                        placeholder="What should change here?"
                        submitLabel="Comment"
                        autoFocus
                        onSubmit={postComment}
                        onCancel={() => setDraft(null)}
                        onForget={forgetMe}
                    />
                </div>
            )}

            {!draft && openComment && (
                <div class="sr-popover" ref={popoverRef} role="dialog" aria-label="Comment thread">
                    <Thread
                        comment={openComment}
                        number={comments.indexOf(openComment) + 1}
                        exact={resolveAnchor(openComment.anchor).exact}
                        identity={identity}
                        onReply={(values) => postReply(openComment, values)}
                        onToggleResolved={() => toggleResolved(openComment)}
                        onClose={() => setOpenId(null)}
                        onForget={forgetMe}
                    />
                </div>
            )}

            <div class="sr-toolbar" role="region" aria-label="Site review">
                <Logomark />
                <span class="sr-toolbar__title" title={review ? `${review.project} · ${review.name}` : ''}>
                    {review ? review.name : 'Review'}
                </span>
                <button
                    type="button"
                    class={`sr-btn${placing ? ' sr-btn--on' : ''}`}
                    aria-pressed={placing}
                    title="Comment (C)"
                    onClick={() => {
                        setDraft(null);
                        setOpenId(null);
                        setPlacing((p) => !p);
                    }}
                >
                    {placing ? 'Click to place…' : 'Comment'}
                </button>
                {resolvedCount > 0 && (
                    <label class="sr-toggle">
                        <input type="checkbox" checked={showResolved} onChange={(e) => setShowResolved(e.currentTarget.checked)} />
                        Resolved ({resolvedCount})
                    </label>
                )}
                <button type="button" class="sr-btn sr-btn--ghost" title="Leave review mode" onClick={onClose}>Close review</button>
            </div>
        </>
    );
}

// The studio's mark (the lockup's, as in public/icons/app-icon.svg), white.
function Logomark() {
    return (
        <svg class="sr-mark" viewBox="3 -0.1 97 81" role="img" aria-label="Madhouse Studio">
            <path
                fill="currentColor"
                d="M3.23.81C3.23.23,3.69-.12,4.25.04l46.12,8.79c.56.16,1.49.16,2.04,0L98.54.04c.56-.16,1.02.19,1.02.77v78.83c0,.59-.48,1.06-1.06,1.06h-30.97c-.59,0-1.06-.47-1.06-1.06v-3.78c0-.58-.52-1.06-1.11-1.06h-27.88c-.58,0-1.13.42-1.13,1v3.85c0,.59-.49,1.06-1.070,1.06H4.29c-.58,0-1.06-.47-1.06-1.06V.81h0Z"
            />
        </svg>
    );
}

function Thread({ comment, number, exact, identity, onReply, onToggleResolved, onClose, onForget }) {
    const [busy, setBusy] = useState(false);
    const resolved = comment.status === 'resolved';

    async function toggle() {
        setBusy(true);
        try {
            await onToggleResolved();
        } finally {
            setBusy(false);
        }
    }

    return (
        <div class="sr-thread">
            <div class="sr-thread__head">
                <span class={`sr-badge${resolved ? ' sr-badge--resolved' : ''}`}>{resolved ? 'Resolved' : `#${number}`}</span>
                <button type="button" class="sr-btn sr-btn--small" disabled={busy} onClick={toggle}>{resolved ? 'Reopen' : 'Resolve'}</button>
                <button type="button" class="sr-icon-btn" aria-label="Close" onClick={onClose}>×</button>
            </div>
            {!exact && <p class="sr-note">The page has changed since this was left, so this pin’s spot is approximate.</p>}
            <div class="sr-thread__messages">
                <Message name={comment.author_name} at={comment.created_at} body={comment.body} />
                {comment.replies.map((reply) => (
                    <Message key={reply.id} name={reply.author_name} at={reply.created_at} body={reply.body} team={reply.is_team} />
                ))}
            </div>
            <Composer identity={identity} placeholder="Reply…" submitLabel="Reply" onSubmit={onReply} onForget={onForget} />
        </div>
    );
}

function Message({ name, at, body, team }) {
    return (
        <div class="sr-message">
            <div class="sr-message__meta">
                <strong>{name}</strong>
                {team && <span class="sr-team">Madhouse</span>}
                {at && <time dateTime={at}>{formatDate(at)}</time>}
            </div>
            <div class="sr-message__body">{body}</div>
        </div>
    );
}

// A comment or reply. The first time, it asks who's writing (kept in this
// browser after that).
function Composer({ identity, placeholder, submitLabel, autoFocus, onSubmit, onCancel, onForget }) {
    const [body, setBody] = useState('');
    const [name, setName] = useState('');
    const [email, setEmail] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState(null);
    const textRef = useRef(null);

    useEffect(() => {
        if (autoFocus) textRef.current?.focus({ preventScroll: true });
    }, [autoFocus]);

    async function submit(event) {
        event?.preventDefault();
        if (!body.trim() || busy) return;
        if (!identity && (!name.trim() || !email.trim())) {
            setError('Add your name and email so the team knows who this is from.');
            return;
        }
        setBusy(true);
        setError(null);
        try {
            await onSubmit({ body: body.trim(), name: name.trim(), email: email.trim() });
            setBody('');
        } catch (e) {
            setError(e.message);
        } finally {
            setBusy(false);
        }
    }

    return (
        <form class="sr-composer" onSubmit={submit}>
            <textarea
                ref={textRef}
                class="sr-input sr-input--area"
                rows={3}
                placeholder={placeholder}
                value={body}
                onInput={(e) => setBody(e.currentTarget.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) submit(e);
                }}
            />
            {identity ? (
                <p class="sr-as">
                    As {identity.name} ·{' '}
                    <button type="button" class="sr-link" onClick={onForget}>Not you?</button>
                </p>
            ) : (
                <div class="sr-identity">
                    <input class="sr-input" type="text" placeholder="Your name" autoComplete="name" value={name} onInput={(e) => setName(e.currentTarget.value)} />
                    <input class="sr-input" type="email" placeholder="Your email" autoComplete="email" value={email} onInput={(e) => setEmail(e.currentTarget.value)} />
                </div>
            )}
            {error && <p class="sr-error">{error}</p>}
            <div class="sr-composer__actions">
                {onCancel && <button type="button" class="sr-btn sr-btn--ghost sr-btn--small" onClick={onCancel}>Cancel</button>}
                <button type="submit" class="sr-btn sr-btn--primary sr-btn--small" disabled={busy || !body.trim()}>{busy ? 'Sending…' : submitLabel}</button>
            </div>
        </form>
    );
}

function place(el, { x, y, exact }) {
    const offscreen = y < -24 || y > window.innerHeight + 24 || x < -24 || x > window.innerWidth + 24;
    el.style.transform = `translate(${Math.round(x)}px, ${Math.round(y)}px)`;
    el.style.visibility = offscreen ? 'hidden' : 'visible';
    el.classList.toggle('sr-pin--approx', !exact);
}

function isTyping(event) {
    const el = event.composedPath?.()[0] || event.target;
    return el instanceof HTMLElement && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
}

function readDeepLink() {
    const match = window.location.hash.match(/^#review-pin-(\d+)$/);
    return match ? Number(match[1]) : null;
}

function formatDate(iso) {
    try {
        return new Date(iso).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    } catch {
        return '';
    }
}
