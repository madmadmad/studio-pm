import { render } from 'preact';
import App from './App';
import { createApi } from './api';
import { loadToken, saveToken } from './storage';
import styles from './styles.css?inline';

// The site review embed, served from studio-pm at /embed/review.js and
// added to a client's dev site with one script tag. It does nothing at all
// -- no requests, nothing on the page -- unless the page was opened with a
// review link (?review=TOKEN). Then the token is kept for the site (so
// review mode stays on from page to page), taken off the address, and the
// review toolbar appears. "Close review" forgets it.
(function start() {
    if (window.__studioReview) return;
    window.__studioReview = true;

    const script = document.currentScript;
    const base = script?.src ? new URL(script.src).origin : null;
    if (!base) return;

    const url = new URL(window.location.href);
    const linked = url.searchParams.get('review');
    if (linked) {
        saveToken(linked);
        url.searchParams.delete('review');
        history.replaceState(history.state, '', url.toString());
    }

    const token = loadToken();
    if (!token) return;

    function mount() {
        const host = document.createElement('div');
        host.id = 'studio-review';
        host.setAttribute('data-studio-review', '');
        document.documentElement.appendChild(host);

        const shadow = host.attachShadow({ mode: 'open' });
        const style = document.createElement('style');
        style.textContent = styles;
        shadow.appendChild(style);
        const root = document.createElement('div');
        root.className = 'sr-root';
        shadow.appendChild(root);

        function close() {
            saveToken(null);
            render(null, root);
            host.remove();
            window.__studioReview = false;
        }

        render(<App api={createApi(base, token)} host={host} onClose={close} />, root);
    }

    if (document.body) mount();
    else document.addEventListener('DOMContentLoaded', mount, { once: true });
})();
