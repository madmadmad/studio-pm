// What review mode keeps in this browser, per site: the review token (so
// it stays on from page to page until "Close review") and who's commenting
// (asked once). Storage can be unavailable (private windows, blocked
// storage); review mode then lasts only as long as the page.
const TOKEN_KEY = 'studioReview:token';
const IDENTITY_KEY = 'studioReview:identity';

let memoryToken = null;

export function loadToken() {
    try {
        return window.localStorage.getItem(TOKEN_KEY) || memoryToken;
    } catch {
        return memoryToken;
    }
}

export function saveToken(token) {
    memoryToken = token;
    try {
        if (token) window.localStorage.setItem(TOKEN_KEY, token);
        else window.localStorage.removeItem(TOKEN_KEY);
    } catch {
        // Kept in memory for this page only.
    }
}

export function loadIdentity() {
    try {
        const value = JSON.parse(window.localStorage.getItem(IDENTITY_KEY) || 'null');
        return value && value.name && value.email ? value : null;
    } catch {
        return null;
    }
}

export function saveIdentity(identity) {
    try {
        if (identity) window.localStorage.setItem(IDENTITY_KEY, JSON.stringify(identity));
        else window.localStorage.removeItem(IDENTITY_KEY);
    } catch {
        // Asked again next time.
    }
}
