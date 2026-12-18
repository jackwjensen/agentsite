# Changelog

Notable changes to the framework. Sites built on it pull from here, so
anything that could break an existing site is called out explicitly.

The version in `VERSION` is what a module's `core_min` is checked against.

## Unreleased

**Security**

- PHP **8.3 → 8.5** (`php:8.5-fpm-alpine`; CI and `dev check` on
  `php:8.5-cli-alpine`). 8.5 is supported for years longer than 8.3, whose
  security fixes end on 31 December 2027. The code, every module and the CI
  checks ran unchanged and without a single deprecation notice on 8.5.12.
- Deploys now rebuild with `docker compose build --pull`. A plain `--build`
  reuses the PHP base image cached on the first deploy, so a site never got a
  PHP security release however often it was redeployed — PHP2Shell
  (CVE-2026-109618, CVE-2026-109619, fixed in 8.5.12 / 8.3.36) is the case
  that exposed it. **Existing sites:** run
  `git pull && docker compose build --pull && docker compose up -d` and check
  `docker compose exec web php -v` reports 8.5.12 or later. Change your own
  deploy script the same way if you copied `docs/examples/deploy.yml`.
- **Rate limits could be bypassed with a forged header.** `client_ip()`
  took the leftmost `X-Forwarded-For` entry and believed `CF-Connecting-IP`
  from anyone, both of which a visitor writes themselves. One forged header
  per request was a fresh rate-limit bucket: unlimited admin-login attempts,
  contact-form and newsletter submissions. It now walks the chain from the
  right over the proxies declared in the new `config/trusted-hops.php`, and
  reads `CF-Connecting-IP` only when a Cloudflare address really is in the
  chain. The defaults cover every setup in `docs/DEPLOY.md`. The
  contact-form module also stopped blocklisting `0.0.0.0` ("unknown"),
  which its guard had let through. **Existing sites:** pull, and re-install
  contact-form if you use it. If your reverse proxy has a public address,
  add it to `own_infrastructure` in `config/trusted-hops.php`.
- **contact-form: a lone CR could smuggle SMTP commands.** The mailer turned
  only `\r\n` into line breaks before dot-stuffing, so `\r.\r\n` in a
  visitor's subject or message reached the server intact — and some servers
  read that as the end of the message, after which the rest is spoken as
  SMTP commands on the site's authenticated connection (the "SMTP smuggling"
  family). Every line break is now normalised to CRLF, every header value
  has its control characters removed, and the form rejects a line break in
  the name or subject. The new `scripts/check-security.php` (in CI and
  `dev check`) proves no input can end the DATA block early. **Existing
  sites:** re-install contact-form.
- **PHP printed its errors into the page.** The base image ships without a
  `php.ini`, so PHP's built-in `display_errors = On` applied in production:
  any warning showed visitors the server's file paths, and `?cat[]=1` on the
  archive was enough to trigger one. The Dockerfile now starts from
  `php.ini-production` and states `display_errors = Off` and
  `log_errors = On`; errors go to `docker logs`. Request parameters are read
  through the new `request_string()`, so an array where a string was
  expected reads as absent instead of raising a warning or a `TypeError`.
  **Existing sites:** pull, rebuild (`docker compose build --pull`), and
  re-install admin, contact-form and newsletter if you use them.
- **The Host header decided every absolute URL.** `site_url()` took
  `Host` as sent, so a request with `Host: attacker.test` got canonical
  URLs, the sitemap, feeds and newsletter confirmation links — with a valid
  signed token — on the attacker's domain, and a shared cache could keep the
  poisoned copy. It now uses `site.url` unless the Host is listed in the new
  `SITE_HOSTS` variable (for a staging copy) or is localhost on a direct
  connection (development; through a proxy, `Host: localhost` is ignored).
  `X-Forwarded-Proto` is believed only from a hop declared in
  `config/trusted-hops.php`, like `X-Forwarded-For`, and the admin session
  cookie is `Secure` on every host but localhost, so an undeclared TLS proxy
  can no longer cost it the flag. **Existing sites:**
  make sure `site.url` is your real domain; add `SITE_HOSTS=` to `.env` if a
  staging copy runs on another host.
- **Rate limits could be dodged over IPv6, or by a parallel burst.** Every
  limit counted single addresses, and an ordinary IPv6 subscriber holds a
  whole /64 — a fresh bucket per request for admin logins, newsletter
  signups and the contact form, whose blocklist never caught anyone. Limits
  and the blocklist now count IPv6 per /64 (`request_address_bucket()`,
  `client_bucket()`). `ratelimit_check()` also read, incremented and wrote
  its counter as three steps, so simultaneous requests all read the same
  count; it now holds one lock across all three. When it cannot open its
  state file it reports an error instead of a count: the admin login then
  refuses with a message saying the server cannot record attempts (no
  unlimited guessing), while the contact form and newsletter let the visitor
  through and never count the fault as abuse. The contact-form quarantine
  is capped at 200 records an hour. **Existing sites:** pull, and
  re-install admin, contact-form and newsletter if you use them.
- **`APP_DEBUG=false` meant on.** Modules tested `getenv('APP_DEBUG')` for
  truthiness, so any non-empty value — `false` and `off` included — showed
  visitors the newsletter's signed confirmation link (subscribing anyone
  without their consent) and the SMTP server's replies. It is now parsed as
  a boolean by `app_debug()`.
- newsletter: **unsubscribe links no longer expire** (they did after seven
  days, so the link in last month's mailing failed), and the subscriber CSV
  export prefixes cells starting with `= + - @` so a spreadsheet cannot run
  them as formulas. **Existing sites:** re-install newsletter.
- admin: **logout is a CSRF-protected POST.** It was a GET link, so any page
  the owner visited could log them out. A GET to the logout URL is now a
  404. **Existing sites:** re-install admin.
- **A post answered to the tail of its slug.** Posts were found with
  `*-<slug>.md`, so `/posts/roast-collection/` served
  `winter-roast-collection` — duplicate URLs for every post. The whole slug
  must now match (`post_file()`); the publish gate was never affected.
- contact-form + admin: the retention sweep records when it last ran, and
  the admin dashboard warns when that is over two days ago. Retention only
  happens if the owner schedules the cron line, and nothing showed when it
  was missing. **Existing sites:** re-install both.
- CI pins `actions/checkout` to a commit SHA, and `docs/examples/deploy.yml`
  pins `appleboy/ssh-action` — the action that receives your SSH key — the
  same way. A tag can be moved to other code; a commit cannot.

**Changed**

- admin module **v2** and newsletter module **v2**, carrying the security
  fixes above. Both, and contact-form v2, use core functions added in this
  release (`request_string()`, `request_address_bucket()`,
  `client_bucket()`, `app_debug()`), so pull the framework before
  re-installing. **Existing sites:** follow "Upgrading from v1" in
  [modules/admin/MODULE.md](modules/admin/MODULE.md).
- New CI gate `scripts/check-security.php` (also in `dev check`): one
  objective check per hole fixed above.
- **CI's module round-trip never checked cleanliness.** The CI container had
  no git when `actions/checkout` ran, so it fetched a tarball with no
  `.git`; every `git status` then failed, its empty output read as "clean",
  and the step passed while installing newsletter (which pulls in admin)
  left admin behind. git is now installed before checkout, the step fails if
  the checkout is not a repository, and modules pulled in as dependencies
  are uninstalled too, so the tree really does come back byte-identical.
- contact-form module **v2**: the development mail catcher is now Mailpit
  (`axllent/mailpit:v1.31.5`, pinned) instead of MailHog (`:latest`, no
  release since 2020). The inbox stays at <http://127.0.0.1:1080> and SMTP
  at `1025`, both now bound to `127.0.0.1` only. Development-only; production
  mail is unaffected. **Existing sites:** follow "Upgrading from v1" in
  [modules/contact-form/MODULE.md](modules/contact-form/MODULE.md).

## 1.0.0

First release.

**Core**

- Markdown pages and posts, any number of languages, one file per language
  with the same filename — translation pairing is a filesystem fact rather
  than a map to maintain.
- Config-driven routing: URLs, navigation, categories and identity all live
  in `config/site.php`, and nothing brand-shaped lives in code.
- Scheduled publishing: a future `date:` hides a post from every surface at
  once — archive, homepage, sitemap, feeds, its own URL — with no draft flag
  to forget.
- Agent surfaces built in: `Accept: text/markdown` negotiation, `.md` URLs,
  `/llms.txt`, RFC 8288 `Link:` headers, Content Signals in `robots.txt`.
- SEO: canonical URLs, hreflang from real files, Open Graph with image
  dimensions, JSON-LD with one identity node that every article references,
  and a sitemap whose `changefreq` is derived from actual dates.
- Images through one helper: WebP variants when they exist on disk, explicit
  width and height, lazy loading, and cache-busting by file time.
- CSS split per template and loaded by filename discovery; the palette is one
  token file.

**Tooling**

- `scripts/validate-content.php` — config, frontmatter, slugs, categories,
  translation completeness, i18n parity, image references.
- `scripts/check-image-budget.php` — byte ceiling and WebP requirement.
- `scripts/module.php` — install, uninstall, dependency resolution.
- CI checks that the site works, never how the code is written, and
  round-trips every module to prove installs are reversible.

**Modules**

- `contact-form` — four-layer spam defence, SMTP, retention sweep, dev mail
  catcher.
- `rss` — RSS 2.0 and Atom per language, with autodiscovery.
- `admin` — optional password-protected area; page discovery for other
  modules.
- `newsletter` — double opt-in list, CSV export, admin page.
