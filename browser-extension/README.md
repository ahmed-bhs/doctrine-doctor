# Doctrine Doctor browser extension

A toolbar button that turns Doctrine Doctor on or off for the site in the current tab. It sets or removes the
`DOCTRINE_DOCTOR` cookie, then reloads the page. The cookie lasts until the browser closes.

The bundle only reads the cookie when it is configured for it:

```yaml
# config/packages/dev/doctrine_doctor.yaml
doctrine_doctor:
    activation_cookie: DOCTRINE_DOCTOR
```

Without the cookie, Doctrine Doctor records and analyzes nothing for the request: no row counting, no panel, no
toolbar icon. The rest of the Symfony profiler works as usual.

## Install

- **Firefox:** open `about:debugging#/runtime/this-firefox`, click **Load Temporary Add-on**, pick `manifest.json`.
  A temporary add-on is removed when Firefox restarts; for a permanent one, sign it on addons.mozilla.org
  (unlisted is enough).
- **Chrome, Edge:** open `chrome://extensions`, turn on **Developer mode**, click **Load unpacked**, pick this folder.

The pill is in colour when Doctrine Doctor is on for the site, grey when it is off.

## Without the extension: a bookmark

A bookmark does the same and stays, in any browser, without signing anything. Its cookie lasts a year, so Doctrine
Doctor stays on after the browser restarts, until the next click. Create a bookmark with this address,
then click it on a page of your application to turn Doctrine Doctor on, and again to turn it off:

```text
javascript:(()=>{const n='DOCTRINE_DOCTOR',on=document.cookie.split('; ').some(c=>c.startsWith(n+'='));document.cookie=on?n+'=; path=/; max-age=0':n+'=1; path=/; max-age=31536000; SameSite=Lax';location.reload();})()
```

It has no on/off icon: the Doctrine Doctor icon in the Symfony toolbar shows it is on.
