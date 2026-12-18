// Doctrine Doctor switch: sets or removes the activation cookie for the current site, then reloads the page.
// The bundle reads it when `doctrine_doctor.activation_cookie` is set to the same name.
const COOKIE = 'DOCTRINE_DOCTOR';

// A year: Doctrine Doctor stays on for the site after the browser restarts, until the next click.
const ONE_YEAR = 365 * 24 * 60 * 60;

function siteOf(tab) {
    try {
        const url = new URL(tab.url);
        return ['http:', 'https:'].includes(url.protocol) ? url : null;
    } catch {
        return null;
    }
}

// Match patterns take no port: the permission covers every port of the host.
function originsOf(url) {
    return [`${url.protocol}//${url.hostname}/*`];
}

async function isOn(url) {
    return null !== (await chrome.cookies.get({ url: url.origin + '/', name: COOKIE }));
}

async function show(tab) {
    const url = siteOf(tab);
    // No access to the site yet: the extension only reads the cookies of a site after a first click on it.
    const allowed = null !== url && (await chrome.permissions.contains({ origins: originsOf(url) }));
    const on = allowed ? await isOn(url) : false;
    const state = on ? 'on' : 'off';
    await chrome.action.setIcon({
        tabId: tab.id,
        path: { 16: `icons/${state}-16.png`, 32: `icons/${state}-32.png`, 48: `icons/${state}-48.png` },
    });
    await chrome.action.setTitle({
        tabId: tab.id,
        title: allowed ? `Doctrine Doctor: ${state} for ${url.host}` : 'Doctrine Doctor: off, click to turn it on for this site',
    });
}

chrome.action.onClicked.addListener(async (tab) => {
    const url = siteOf(tab);
    if (!url) {
        return;
    }
    // Asked first, while the click is still the user's: Firefox shows the prompt only then, once per site.
    if (!(await chrome.permissions.request({ origins: originsOf(url) }))) {
        return;
    }
    if (await isOn(url)) {
        await chrome.cookies.remove({ url: url.origin + '/', name: COOKIE });
    } else {
        await chrome.cookies.set({
            url: url.origin + '/',
            name: COOKIE,
            value: '1',
            path: '/',
            sameSite: 'lax',
            expirationDate: Math.floor(Date.now() / 1000) + ONE_YEAR,
        });
    }
    await show(tab);
    await chrome.tabs.reload(tab.id);
});

chrome.tabs.onActivated.addListener(async ({ tabId }) => show(await chrome.tabs.get(tabId)));
chrome.tabs.onUpdated.addListener((tabId, change, tab) => {
    if ('complete' === change.status || change.url) {
        show(tab);
    }
});
