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
