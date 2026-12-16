// Doctrine Doctor switch: sets or removes the activation cookie for the current site, then reloads the page.
// The bundle reads it when `doctrine_doctor.activation_cookie` is set to the same name.
const COOKIE = 'DOCTRINE_DOCTOR';

function siteOf(tab) {
    try {
        const url = new URL(tab.url);
        return ['http:', 'https:'].includes(url.protocol) ? url.origin + '/' : null;
    } catch {
        return null;
    }
}

async function isOn(site) {
    return null !== (await chrome.cookies.get({ url: site, name: COOKIE }));
}

async function show(tab) {
    const site = siteOf(tab);
    const on = site ? await isOn(site) : false;
    const state = on ? 'on' : 'off';
    await chrome.action.setIcon({
        tabId: tab.id,
        path: { 16: `icons/${state}-16.png`, 32: `icons/${state}-32.png`, 48: `icons/${state}-48.png` },
    });
    await chrome.action.setTitle({
        tabId: tab.id,
        title: site ? `Doctrine Doctor: ${state} for ${new URL(site).host}` : 'Doctrine Doctor: not available on this page',
    });
}

chrome.action.onClicked.addListener(async (tab) => {
    const site = siteOf(tab);
    if (!site) {
        return;
    }
    if (await isOn(site)) {
        await chrome.cookies.remove({ url: site, name: COOKIE });
    } else {
        // A session cookie: it goes away when the browser closes.
        await chrome.cookies.set({ url: site, name: COOKIE, value: '1', path: '/', sameSite: 'lax' });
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
