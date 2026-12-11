import "./plaid.js";

// Keys (.specs/design.md, Components): `/` focuses the command bar from
// anywhere, and a single letter runs the command whose hint carries it
// (data-shortcut="r"). A key always means the same command everywhere, so the
// hint is the only place a key is bound: no hint, no key.
//
// Never while typing, never with a modifier, never on a held key and never
// inside an open menu or dialog, so the browser's own keys, text fields and
// whatever has focus are left alone.
function typing(target) {
    if (!(target instanceof HTMLElement)) return false;
    if (target.isContentEditable) return true;
    return ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName);
}

document.addEventListener('keydown', (event) => {
    if (event.defaultPrevented || event.repeat || event.metaKey || event.ctrlKey || event.altKey) return;
    if (typing(event.target)) return;
    if (event.target instanceof Element && event.target.closest('[role="menu"], dialog, [data-flux-modal]')) return;

    if (event.key === '/') {
        const bar = document.querySelector('[data-command-bar]');
        if (bar) {
            event.preventDefault();
            bar.focus();
        }
        return;
    }

    if (event.shiftKey || event.key.length !== 1) return;
    // A row's own key (the Overview's Needs you) runs that row's command,
    // filled in for it, ahead of the hint with the same key.
    const key = CSS.escape(event.key.toLowerCase());
    const target = document.querySelector(`[data-row-shortcut="${key}"]`) ?? document.querySelector(`[data-shortcut="${key}"]`);
    if (target) {
        event.preventDefault();
        target.click();
    }
});
