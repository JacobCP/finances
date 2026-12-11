// Plaid Link, opened from Bank feeds (connections/index). Plaid serves Link
// only from its own CDN, so it is the one script that comes from elsewhere:
// it is loaded on the click that needs it, never with a page, so a page
// never depends on a third-party host (SelfHostedAssetsTest) and a network
// that blocks Plaid fails loudly on that button rather than quietly on load.
//
// For banks that sign in on their own site (OAuth), Plaid sends Jacob back
// to this page with ?oauth_state_id=…; `resume` reopens Link with the same
// token to finish, as Plaid requires.
const SCRIPT = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';
const SAVED = 'finances-plaid-link';

function load() {
    if (window.Plaid) return Promise.resolve();
    return new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = SCRIPT;
        script.onload = resolve;
        script.onerror = reject;
        document.head.appendChild(script);
    });
}

function start(wire, token, reconnectId, receivedRedirectUri) {
    const options = {
        token,
        onSuccess(publicToken, metadata) {
            sessionStorage.removeItem(SAVED);
            if (reconnectId) wire.reconnected(reconnectId);
            else wire.linked(publicToken, metadata?.institution?.name ?? '');
        },
        onExit() {
            sessionStorage.removeItem(SAVED);
        },
    };
    if (receivedRedirectUri) options.receivedRedirectUri = receivedRedirectUri;
    window.Plaid.create(options).open();
}

window.plaidLink = {
    async open(wire, reconnectId = null) {
        const token = await wire.linkToken(reconnectId);
        if (!token) return;
        try {
            await load();
        } catch {
            wire.linkFailed();
            return;
        }
        sessionStorage.setItem(SAVED, JSON.stringify({ token, reconnectId }));
        start(wire, token, reconnectId, null);
    },

    async resume(wire) {
        if (!new URLSearchParams(window.location.search).has('oauth_state_id')) return;
        const saved = JSON.parse(sessionStorage.getItem(SAVED) || 'null');
        if (!saved) return;
        try {
            await load();
        } catch {
            wire.linkFailed();
            return;
        }
        start(wire, saved.token, saved.reconnectId, window.location.href);
    },
};
