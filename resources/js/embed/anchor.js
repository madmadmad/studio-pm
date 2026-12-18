import { finder, idName as defaultIdName, className as defaultClassName } from '@medv/finder';

// Where a pin sits, kept two ways so it survives the page changing under it:
//
//  1. The element clicked: a unique CSS selector (finder), and the click as
//     a percentage of that element's box. Reflowing, resizing, a sticky
//     header -- the pin moves with the element, because it's placed from
//     the element's live position every frame.
//  2. A fallback: the click as a percentage of the whole document, for when
//     the selector no longer finds anything (markup changed, element gone).
//
// The viewport width is kept too, to tell later which layout it was left on.

// Classes that come and go with state, or are clearly generated, make
// selectors that break: finder is told to skip them.
const UNSTABLE_CLASS = /^(is-|has-|js-|active$|current|open$|show$|hover|focus|selected|visible|hidden|animate|aos-|swiper-slide-|slick-|flickity-|lazy|loaded|framer-v-)|[0-9a-f]{6,}|__[a-z0-9]{5,}$/i;
const UNSTABLE_ID = /[0-9]{3,}|^(ember|react|radix|headlessui|mui|svelte)|[0-9a-f]{8,}/i;

function round(n) {
    return Math.round(n * 10000) / 10000;
}

function clamp(n) {
    return Math.min(100, Math.max(0, n));
}

// Parts of an SVG icon, or a stray text-level element, are poor anchors:
// the whole icon (or its link) is steadier.
function anchorElement(el) {
    const svg = el.closest?.('svg');
    if (svg && svg !== el) return svg;
    return el;
}

function selectorFor(el) {
    if (!el || el === document.documentElement || el === document.body) return null;
    try {
        return finder(el, {
            root: document.body,
            idName: (name) => defaultIdName(name) && !UNSTABLE_ID.test(name),
            className: (name) => defaultClassName(name) && !UNSTABLE_CLASS.test(name),
            attr: (name, value) => name === 'data-review-anchor' || (name === 'data-testid' && value.length < 60),
            seedMinLength: 2,
            optimizedMinLength: 2,
            timeoutMs: 400,
        });
    } catch {
        return null;
    }
}

function docSize() {
    const doc = document.documentElement;
    return {
        width: Math.max(doc.scrollWidth, document.body?.scrollWidth || 0, 1),
        height: Math.max(doc.scrollHeight, document.body?.scrollHeight || 0, 1),
    };
}

// The anchor for a click at (clientX, clientY) on `target`.
export function captureAnchor(target, clientX, clientY) {
    const el = anchorElement(target);
    const selector = selectorFor(el);
    const rect = el.getBoundingClientRect();
    const { width, height } = docSize();

    const anchor = {
        selector,
        offset_x: null,
        offset_y: null,
        doc_x: round(clamp(((clientX + window.scrollX) / width) * 100)),
        doc_y: round(clamp(((clientY + window.scrollY) / height) * 100)),
        viewport_width: window.innerWidth,
        viewport_height: window.innerHeight,
        element_tag: el.tagName ? el.tagName.toLowerCase().slice(0, 32) : null,
        element_text: (el.innerText || el.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 255) || null,
    };

    if (selector && rect.width > 0 && rect.height > 0) {
        anchor.offset_x = round(clamp(((clientX - rect.left) / rect.width) * 100));
        anchor.offset_y = round(clamp(((clientY - rect.top) / rect.height) * 100));
    }

    return anchor;
}

// Where an anchor is right now, in viewport coordinates, and whether that
// came from its element (exact) or the page fallback (approximate).
// Elements are looked up once and kept, so a frame costs one rect read.
const cache = new Map();

function findElement(selector) {
    if (!selector) return null;
    const cached = cache.get(selector);
    if (cached && cached.isConnected) return cached;
    let el = null;
    try {
        el = document.querySelector(selector);
    } catch {
        el = null;
    }
    if (el) cache.set(selector, el);
    else cache.delete(selector);
    return el;
}

export function forgetElements() {
    cache.clear();
}

export function resolveAnchor(anchor) {
    const el = findElement(anchor.selector);
    if (el && anchor.offset_x !== null && anchor.offset_y !== null) {
        const rect = el.getBoundingClientRect();
        const visible = rect.width > 0 && rect.height > 0 && getComputedStyle(el).visibility !== 'hidden';
        if (visible) {
            return {
                x: rect.left + (rect.width * anchor.offset_x) / 100,
                y: rect.top + (rect.height * anchor.offset_y) / 100,
                exact: true,
            };
        }
    }

    const { width, height } = docSize();
    return {
        x: (width * anchor.doc_x) / 100 - window.scrollX,
        y: (height * anchor.doc_y) / 100 - window.scrollY,
        exact: false,
    };
}

// The page a pin belongs to: this one, without the review token or a hash
// (the server sorts the query and keys it; SiteReview::normalizePage).
export function currentPageUrl() {
    const url = new URL(window.location.href);
    url.searchParams.delete('review');
    url.hash = '';
    return url.toString();
}
