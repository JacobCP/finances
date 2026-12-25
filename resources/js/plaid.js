// Plaid Link, opened from Bank feeds (connections/index). Plaid serves Link
// only from its own CDN, so it is the one script that comes from elsewhere:
// it is loaded on the click that needs it, never with a page, so a page
// never depends on a third-party host (SelfHostedAssetsTest) and a network
// that blocks Plaid fails loudly on that button rather than quietly on load.
//
// For banks that sign in on their own site (OAuth), Plaid sends Jacob back
// to this page with ?oauth_state_id=…; `resume` reopens Link with the same
// token to finish, as Plaid requires.
//
// What goes wrong before Link is up is said on the page from here
// (`plaid-trouble`, shown by connections/index), not through the server:
// when a filter or a dropped connection stops the request, the server is the
// one thing that can't be asked, and Livewire never settles the call.
const SCRIPT = 'https://cdn.plaid.com/link/v2/stable/link-initialize.js';
const SAVED = 'finances-plaid-link';
const PATIENCE = 30000;

const NO_ANSWER = 'The app did not answer, so no bank was connected. Check your internet connection, and any content filter or ad blocker, then try again.';
const NO_LINK = "Plaid's window did not load. Allow plaid.com in any content filter or ad blocker, then try again.";
const NOT_SAVED = 'The bank signed you in, but the app did not confirm it. Reload this page before you connect again: the bank may already be listed, and each new sign-in can use up one of your Plaid logins.';

function tell(message) {
    window.dispatchEvent(new CustomEvent('plaid-trouble', { detail: message }));
}

/** Call a method on the page's component; throws when no answer comes back. */
function ask(wire, method, ...params) {
    return new Promise((resolve, reject) => {
        let timer;
        const stop = window.Livewire.hook('request', ({ payload, fail }) => {
            if (payload.includes(`"method":"${method}"`)) fail(() => settle(reject));
        });
        const settle = (finish, value) => {
            clearTimeout(timer);
            stop();
            finish(value);
        };
        timer = setTimeout(() => settle(reject), PATIENCE);
        wire.$call(method, ...params).then((value) => settle(resolve, value), () => settle(reject));
    });
}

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
        async onSuccess(publicToken, metadata) {
            sessionStorage.removeItem(SAVED);
            try {
                if (reconnectId) await ask(wire, 'reconnected', reconnectId);
                else await ask(wire, 'linked', publicToken, metadata?.institution?.name ?? '');
            } catch {
                tell(NOT_SAVED);
            }
        },
        onExit() {
            sessionStorage.removeItem(SAVED);
        },
    };
    if (receivedRedirectUri) options.receivedRedirectUri = receivedRedirectUri;
    window.Plaid.create(options).open();
}

window.plaidLink = {
    // `investments` asks an existing bank to share investment transactions too.
    async open(wire, reconnectId = null, investments = false) {
        tell('');
        let token;
        try {
            token = await ask(wire, 'linkToken', reconnectId, investments);
        } catch {
            tell(NO_ANSWER);
            return;
        }
        if (!token) return;
        try {
            await load();
        } catch {
            tell(NO_LINK);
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
            tell(NO_LINK);
            return;
        }
        start(wire, saved.token, saved.reconnectId, window.location.href);
    },
};
