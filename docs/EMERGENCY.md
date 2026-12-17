# Emergency pass (Notfallpass)

A page for paramedics, readable without a login, reached by a QR code or a link. It shows only what the owner switched on.
It is not a medical device and its content is not checked by anyone.

## What the owner can store

All fields are optional and each has its own "show on the page" switch.
First name or nickname, birth year (the page shows the age), blood group, allergies (max 20), conditions (max 20), implants and devices,
organ donor, medications (opt-in live view of the active medications of the Medications tab, plus free lines), up to 3 emergency contacts,
family doctor, page language (auto from Accept-Language: en, de, it, or forced), a note (max 300 characters).
Plain text only: tags, control characters, bidi and zero-width characters are removed, lengths are limited, phones are normalised to a `tel:` safe form.

## Public page

`GET /apps/healthcheck/e/{token}`

* Token: 32 random letters and digits, shown once at creation. Only `sha256('hc-emergency|' . token)` is stored.
* Unknown, malformed, revoked, expired and deleted-user tokens return the same 404 document (same body, same headers, same work done).
* Rate limit 60 requests per 10 minutes per client (`AnonRateLimit`) and brute-force throttling on every miss (`BruteForceProtection`, action `hc_emergency`).
* Headers: `X-Robots-Tag: noindex, nofollow` (Nextcloud's own `.htaccess` forces this value on every response, so `noarchive` is only in the page's meta tag), `Cache-Control: no-store`, `Referrer-Policy: no-referrer`, a strict CSP (`default-src 'none'`, inline style only), `nosniff`.
* One self-contained HTML document: no script, no font, no image, no external request. Big type, red and white, `tel:` buttons, last-updated date.
* No user id, e-mail, display name or account name appears in the page.
* A HEAD request is not counted as an opening.

## Lifecycle

Create link (expiry: never, 1 year, custom date up to 5 years), create a new link (the old one dies immediately), revoke, delete the pass.
Deleting the Nextcloud user removes the pass and its log (`UserDeletedListener`).

## Access log

Every successful open stores the time and a coarse device class (phone, tablet, desktop, bot, unknown). No IP, no user agent string. The last 50 are kept.
The owner sees "opened N times, last on ...". A Nextcloud notification ("Your emergency pass was opened") is on by default, can be switched off, and is sent at most once per hour.

## In the app

Today tab card and "More" card, route `#emergency`. Wallet card with a 3D flip (front: name, age, blood group, allergies; back: QR code), pulsing heart line,
live phone preview, completeness ring with hints, privacy statement, delete.
Take it with you: print sheet (85.6 x 54 mm, front and back, cut marks, 2 copies per A4), lock screen image (PNG 1170 x 2532, only the ticked fields, default blood group and allergies, with a warning that a lock screen is visible to everyone), copy link.

The server cannot show the link again (only the hash is stored). The app can remember the link in this browser (opt-in, `localStorage`); QR, print and PNG work on a device that holds the link. On another device, create a new link.

The doctor share links of the Share feature are separate and untouched. The Emergency pass is not controlled by the admin "allow sharing" switch.

## API (private, login and CSRF token required)

| Method | Path | |
|---|---|---|
| GET | `/api/emergency` | state, view, completeness, log |
| PUT | `/api/emergency` | save fields (`uid`/`user` in the body are ignored) |
| PUT | `/api/emergency/settings` | `{notify: bool}` |
| POST | `/api/emergency/token` | `{expiry: never|1y|custom, until?}` returns the URL once |
| DELETE | `/api/emergency/token` | revoke |
| DELETE | `/api/emergency` | delete everything |

Tables: `hc_emerg` (one row per user, data as ASCII-escaped JSON, token hash, counters) and `hc_emerg_log` (user, time, device class). Migration `Version0012Date20261217000000`.

## Demo and tests

`php bin/demo-emergency.php [--page]` writes `tests/frontend/emergency-demo.json` (synthetic person) and optionally `docs/EMERGENCY-demo-page.html`.
`php tests/run.php` (domain tests in `tests/Domain/EmergencyTest.php`), `node tests/frontend/emergency.test.js`. Both run in the `bin/pack.sh` gate.
