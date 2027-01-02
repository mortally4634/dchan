# dchan

A vichan fork used as a starting point for new imageboards. It is stock vichan plus a
staff-moderation toolkit, anti-abuse defences and a Docker stack. All site-specific
branding is stripped: the placeholders are `example.com`, the `imgboard` name/prefix
(functions, tables, JS, templates) and a `meta` board. Rename them to taste.

## Install

The whole stack runs in containers (nginx, php-fpm, MySQL, Redis, plus optional Cloudflare
Tunnel, Tor and I2P). The only things you install on the host are **Git** and **Docker with
the Compose plugin** - nginx, PHP, MySQL and Redis all live inside the containers, so you do
not install those yourself.

### Install the components (per OS)

**Windows 10 / 11**
- Install [Docker Desktop](https://www.docker.com/products/docker-desktop/) (it bundles Compose). It needs WSL 2: Docker Desktop can turn it on for you, or run `wsl --install` in an elevated PowerShell and reboot.
- Install [Git](https://git-scm.com/download/win), or `winget install Git.Git`.
- Start Docker Desktop (wait until it says "running"), then run the commands below in PowerShell or Git Bash.

**macOS**
- Install [Docker Desktop](https://www.docker.com/products/docker-desktop/) (choose the Apple-silicon or Intel build), or `brew install --cask docker`, then launch it once.
- Git comes with the Xcode command-line tools: `xcode-select --install` (or `brew install git`).

**Linux**
- Docker Engine + the Compose plugin:
  - Debian / Ubuntu: `sudo apt install docker.io docker-compose-plugin`
  - Fedora: `sudo dnf install docker docker-compose-plugin`
  - Arch: `sudo pacman -S docker docker-compose`
  - or the official, newest install: <https://docs.docker.com/engine/install/>
- Start it and allow non-root use: `sudo systemctl enable --now docker`, then `sudo usermod -aG docker $USER` and log out/in.
- Git: `sudo apt install git` / `sudo dnf install git` / `sudo pacman -S git`.

Confirm the host is ready before continuing (all three should print a version):

```bash
docker --version
docker compose version
git --version
```

>OYY DOCTOS "==cp== .env.example" OYYYY
```bash
git clone <your-fork-url> dchan && cd dchan
git submodule update --init --recursive   # js/wPaint, js/twemoji, inc/lib/parsedown
cp .env.example .env                       # then edit: set every password/token
docker compose up -d --build
```

`install.sql` seeds the schema on first boot. No account is seeded. Run this to create
the `admin` owner account, build the static pages and create the two staff-only boards
(`/j/` and `/test/`):

```bash
docker compose exec -T -u www-data -w /var/www php php tools/imgboard-rebuild.php
```

**The first run prints the `admin` password once.** Save it, log in at
`http://127.0.0.1:9080/mod.php`, then change it.

This is idempotent, so re-run it after any code change. It creates `/j/` (staff board,
Staff IDs on) and `/test/` (staff scratch board) if they don't exist, seeds the owner (Admin),
and rebuilds every board and thread. Both boards are gated to logged-in staff at the web
server (`staffcheck.php` + the `j|test` rule in `docker/nginx/vichan.conf`) and hidden from
the public board list and overboard; the staff-board list is `$config['imgboard_staff_boards']`
in `inc/instance-config.php`.

Notes:
- Edit `.env` before the first `up`: fill in `VICHAN_MYSQL_PASSWORD`, the three `MYSQL_*`
  passwords, `VICHAN_CACHE_PASSWORD`, and (if you use the tunnel) `TUNNEL_TOKEN`.
  The MySQL password must match on both the `VICHAN_MYSQL_PASSWORD` and `MYSQL_PASSWORD` lines.
- The site binds to `127.0.0.1:9080` only. It is meant to sit behind Cloudflare (Tunnel or
  proxy), which supplies the real IP and country headers. To reach it directly on a LAN,
  change the `ports` line in `compose.yml`.
- To run without the Cloudflare Tunnel, Tor or I2P, remove or comment out those services in
  `compose.yml`.
- Data lives in `./local-instances/<INSTANCE>/` (bind-mounted www and db). Set `INSTANCE` in
  `.env` to run more than one site from the same checkout.
- Reset the database by stopping the stack and deleting `./local-instances/<INSTANCE>/db`;
  `install.sql` re-seeds on the next boot.

## Upgrading to 2.7.3

Run `docker compose up -d --build` and `docker compose restart web`, then `tools/imgboard-rebuild.php`.
If you use your own nginx config, copy the `gate_thread` location from `docker/nginx/vichan.conf`: without it nobody can
open a Restricted or Desktop only thread.

## Upgrading to 2.6.7

Run `docker compose up -d --build` and `docker compose restart web`, then `tools/imgboard-rebuild.php`.
Without the restart the server log pages stay empty.

## Upgrading to 2.6.6

Run `docker compose up -d --build`, `docker compose up -d --force-recreate anubis` and `docker compose restart web`,
then `tools/imgboard-rebuild.php`. Without the second command the difficulty slider does nothing.

## Upgrading to 2.5.3

Run `docker compose up -d --build`, `docker compose restart web`, then `tools/imgboard-rebuild.php`.

- Staff are logged out once. Passwords are upgraded to Argon2id when each person next logs in.
- Fingerprint tags beside posts look different: they are now the start of a SHA-256 hash.
  Existing links to device pages still work.
- A poster who closely matches a banned device now raises a staff alert (`?/fp-alerts`).
  Their post is not blocked unless you choose Enforce on the Blocks page.
- Everyday options are at `?/settings` (Manager and up). What is saved there wins over
  `inc/instance-config.php` and `inc/secrets.php`.
- The `cache_config` option is gone. With it on, blocks and login limits did not load.
- Optional: add AbuseIPDB, Cloudflare attack mode or the leaked-password check at `?/apis`.

## Upgrading to 1.6.0

Run `docker compose up -d --build` (new nginx, PHP, Redis and library versions, plus the
`anubis` container), `docker compose restart web`, then `tools/imgboard-rebuild.php`.

- The rebuild turns on the catalog, which board pages already linked to, and the sitemap once
  you have replaced `example.com`.
- The pages now send a stricter Content-Security-Policy. If you added an embed, analytics or
  other outside script, add its origin in `docker/nginx/vichan.conf`.
- Web Push is now installed with the image; you only need VAPID keys.
- A non-empty `robots.txt` of yours is left alone.

## Upgrading to 1.4.6 (pass system)

The pass tables create themselves on first use.

## Upgrading from before 1.2.0

Run `docker compose up -d --build` (the new image adds `exiftool`), `docker compose restart web`,
then `tools/imgboard-rebuild.php`. Expect:

- Staff are logged out once. Sessions now last 30 days, and logging out ends them all.
- If `admin` (or `root`, its name before 2.7.7) still used the stock password, the rebuild replaces it and prints the new one.
- Sites that never set their own salts get new ones: poster IDs, secure tripcodes and
  device IDs change, and older posts can no longer be deleted with their password.
- The config editor, themes and raw HTML are now Admin only.

## Upgrading to 1.2.2

1. Check `.env`: the four password lines must be non-empty (the stack now refuses to start
   otherwise). If yours still uses the old example passwords, change them; for an existing
   database change the MySQL user's password inside MySQL as well. New optional lines are
   listed in `.env.example`.
2. `docker compose up -d --build`, then `docker compose restart web` (new nginx rules), then
   `tools/imgboard-rebuild.php` (so browsers fetch the new scripts).
3. Optionally run `tools/fpban-backfill.php` once. Fingerprint bans made by earlier versions
   are no longer read; this rebuilds them for active bans that saved their post.
4. Staff on https are asked to log in once more.

## Upgrading to 1.2.1

Run `docker compose up -d --build`, then `tools/imgboard-rebuild.php`. Posts already published
are not re-checked by the stronger link detection. If you have edited the privacy page, add the
new fingerprint details to it yourself (`?/edit-privacy`).

## New site checklist

1. Replace `example.com` and, if you like, the `imgboard` prefix.
2. Salts need no setup: random ones are generated on first run in `inc/instance-salts.php`
   (in Docker, under `local-instances/<INSTANCE>/www/inc/`). Back that file up with the
   database. To manage salts yourself, set them in `inc/secrets.php` (never commit it).
3. `docker compose up -d --build` (see `compose.yml`, `docker/`), then run
   `tools/imgboard-rebuild.php` as shown above and save the printed `admin` password.
   Put your domain in `$config['domain']` (`inc/instance-config.php`): canonical links, link
   previews, the sitemap and the Atom feed are built from it. Also set
   `VICHAN_ANUBIS_DOMAINS` in `.env`.
4. Add a logo (`$config['logo']`), favicon (`/favicon.ico`) and banners in `static/banners/`
   (the banner endpoint returns 404 until one exists).
5. Create a `meta` board: the Schizo reset (below) keeps it and wipes everything else.
   Use a different URI by editing `inc/mod/pending.php` and `templates/mod/schizo.html`.
6. Edit rules, news, ToS and privacy from the site itself (Manager+). The defaults (rules, ToS, privacy, Report Abuse, footer)
   carry the placeholder contact email `contact@example.com` (with TODO comments marking each spot); put your own contact info in
   every one of them (`inc/mod/pending.php`, `templates/footer.html`, `SECURITY.md`).
   The home page is `templates/imgboard_home.html`.
7. Set the optional keys you want (Turnstile site/secret, `VICHAN_PROXYCHECK_KEY`); features
   with no key simply stay off. The installer (`install.php`) also has an **APIs & integrations**
   section for these, and the Admin can set them any time from **?/apis** on the mod dashboard
   (stored in the DB, takes effect live, overrides the env defaults — no code change). Captcha
   choices there: **Cloudflare Turnstile** (new threads only) or **Google reCAPTCHA / hCaptcha**
   (every post) — pick one and paste its keys.
8. Optional extra components (all off by default):
   - **StopForumSpam** IP checks: set `VICHAN_SFS_CHECK=1` (free, no key) or flip it on at
     **?/apis**. Flags listed IPs on the mod IP / fingerprint pages and docks their trust score.
   - **Blocking listed visitors**: at **?/apis**, addresses on StopForumSpam or AbuseIPDB can be refused on every page
     (403) or get the Screamer on every page, from a score you choose. Off by default. While it is on, every new
     visitor's address is sent to that service. The page has a "Never block" list, and staff are never blocked.
   - **Offline staff push notifications**: in the `php` container run
     `php tools/gen-vapid.php`, put the printed VAPID keys in `inc/secrets.php` (or the `VICHAN_VAPID_*` env vars), and serve
     over HTTPS. Online notifications (the bell on `?/pending`) work without this.

## Where things live

| What | Where |
|---|---|
| Instance settings, permission levels, feature switches | `inc/instance-config.php`, `inc/config.php` |
| Moderation handlers and defaults | `inc/mod/pending.php`, `inc/mod/steg.php` |
| Mod templates | `templates/mod/` |
| Front-end extras | `js/imgboard-*.js`, `js/toast.js` |
| Maintenance and self-checks | `tools/` |
| Containers (nginx, php-fpm, tor, i2pd) | `docker/`, `compose.yml` |

## Features

### Staff ranks
Linear levels: Mediator 5 < Janitor 10 < Mod 20 < Manager 30 < Admin 40.

- **Admin** is the owner; there is one. Theirs alone: the config editor, themes and raw HTML, the keys at `?/apis`, everyone's private
  messages, the bulk visitor data, curating the moderation log, JSID, Schizo, and appointing Managers.
- **Managers** run everything else, including `?/settings`, boards, blocks and the accounts below them.
- Before 2.7.7 the owner was called Root, with Admin (30) and Manager (35) below. The first rebuild converts accounts and posts.

A permission is a minimum level, so lowering one also grants it to every higher rank.
The Admin changes them at `?/roles` ("Roles & permissions" on the dashboard): pick the lowest role that may do each thing.
Only differences from the config files are stored. The config editor, themes, raw HTML, SQL and Schizo are never offered there.
A new permission needs a line in `inc/permissions.php`; a site lists its own with `$config['mod']['more_permissions']`.
New sensitive features should pick an explicit level in `inc/instance-config.php`.

### Approval systems
- **Media Pending Approval**: uploads are replaced by a text placeholder until approved.
- **Link Pending Approval**: a post that links or names another site anywhere visitors can see it
  (comment, subject, name, email, file name, embed), including obfuscated forms such as
  `example(dot)com`, shows `[Link Pending Approval]` until approved (staff always see the real
  text). Links are refused in poll choices. Domain endings come from `inc/tlds.txt` (the IANA
  list); replace that file now and then to pick up new ones.
- Both halves live in one `/pending` queue with CSRF-protected approve actions.
- **Post Pending Approval (PPA)**: optionally hold non-staff posts for review, switchable per board from the Pending page.
  Posts via the Tor and I2P mirrors are held by default.
- **Blocklists**: blocked words and links; Janitors suggest, Mods approve or delete. Matching
  refuses posts generously (words split by spaces or punctuation count); the automatic 24-hour
  ban applies only to a plain match: the word as written or spelled letter by letter, or the
  blocked name as a whole name in a link.
- **Mediator proposals**: Mediators propose a deletion or ban, Janitors+ approve or deny.

### Pass
A poster account, separate from staff accounts. Managers rename it on `?/passes` (default "Pass").
- People apply at `/pass.php?apply` with a username, password, reason and optional email.
  Mod+ approve or reject on `?/passes`, and can revoke a pass (with a reason the holder sees
  when they try to log in, and they are logged out at once), restore it, or delete the record.
- Logged in at `/pass.php`, a holder's files skip Media Pending Approval (links still go
  through LPA), every flood wait is cut to a quarter, and the captcha/Turnstile is skipped.
  Tor/I2P posts are still held and still need the captcha.
- **Pass-only boards**: tick "Pass only" on the new/edit board form (Manager+). Anyone can read
  the board; only pass holders and staff can post on it. Posts there show the poster's pass number
  (`Anonymous#32`).
- The top bar links to `/pass.php`; move or hide the link on `?/topbar`.
- `?/passes` lists addresses blocked by the login and application limits, with a button to lift each.
- The default privacy text covers pass data. If you have edited your privacy page, add it yourself
  (`?/edit-privacy`).
- Settings: `$config['pass']` in `inc/config.php` (multiplier, captcha, PPA, session length,
  application and login limits); permissions `$config['mod']['manage_passes']` (Mod) and `admin_passes` (Manager).

### Surveys and polls
- Managers make them on `?/surveys` (dashboard, Content): up to 15 questions, each answered by picking one
  choice, picking several, or writing. A poll is a survey with one question. Optional last day.
- Every survey has its own link, `/survey.php?s=<code>`, copied from `?/surveys`. The code cannot be guessed and nothing lists the
  surveys for visitors. The page works without JavaScript. One answer per connection and per browser.
- **Answers** on `?/surveys` opens what one person answered at a time, with their address and fingerprint, and the totals below. The dashboard shows how
  many answers you have not read yet. Only Managers and up see results; visitors never do.
- When making a survey you choose whether every question must be answered.
- Permission: `$config['mod']['manage_surveys']` (Manager). If you have edited your privacy page, mention that
  the address is stored with an answer (`?/edit-privacy`).

### Moderation and visibility
- Tiered identifier visibility: Mediators and Janitors see a cloaked IP and a cloaked fingerprint, Mods
  the IP and a cloaked fingerprint, Managers the full fingerprint breakdown. All staff get one
  hash per poster; clicking it lists that fingerprint's posts (plus bans, addresses and reports for Mods).
- DTEG browser fingerprinting (`js/dteg/`: device and headless checks, traces of extensions, input-cadence timing without keystroke content, all passive — no permission-prompting probes) with a trust score, an append-only history of every report and its request headers (also recorded for each post, with or without JavaScript), a per-visitor list and bulk export
  (Admin only), plus VPN/proxy detection (proxycheck.io) beside the IP.
- **Firefox and updates**: Firefox adds a random value to every picture a page reads back, new at each start,
  so its fingerprint (the `stable` hash) changes each time. The value is left out when devices are compared, and what a
  browser update is known to change hardly counts. `?/fp/<hash>` lists fingerprints with the same cookie as
  **Same browser**. Older reports are brought up to date by `tools/imgboard-rebuild.php`, which every deploy runs.
- **Near-match devices** (`?/fp/<hash>`, Manager): the DTEG "precise" identity vector (one sub-hash
  per signal group) is scored against every other recorded device, so staff can near-pinpoint the
  same user across different cookies/IPs — even when a single signal is spoofed — for alt and
  ban-evasion hunting. "Shares ID" marks a match that also shares an IP or cookie (confirmed).
- **Trust score** is a verbose composite — the client's spoof-tell base (weighted per tell, so it
  lands on specific values like 54/100, not just multiples of 20), minus any StopForumSpam penalty,
  plus **staff trust contributions**: Janitors and up can add a signed adjustment with a reason on a
  fingerprint page (dock a known abuser the signals missed, or vouch for a false positive). Staff
  adjustments are summed into the shown score and never rewrite the client-reported value.
- **Fingerprint bans** (`?/fp-bans`, Mod+): a staff ban on a post or a fingerprint page holds every
  identifier on record for that fingerprint (browser cookies, device fingerprints, public
  addresses) anywhere, until the ban ends. A ban typed for one address asks which fingerprints
  seen there to ban; range bans stay address-only. Automatic bans hold only the cookie, and the
  device fingerprint on the same /24 or /64 network. Identical devices share a fingerprint, so a
  staff ban can catch them too. Turn device matching off with `$config['imgboard_fp_ban_device']`.
  The identifiers come from the visitor's browser, so this cannot stop a determined evader.
- **Fingerprint notes**: staff can add notes on a fingerprint's page.
- File-hash bans, steganography check on images, per-board IP post deletion.
- Admin-editable mod log, drag-to-reorder top bar editor, mod-mode overboard (`?/o`).
- "View as <role>" preview with a persistent banner.
- Staff-only boards: `/j/` (staff) and `/test/` (staff scratch) ship by default, hidden from
  the public board list and overboard and gated to logged-in staff at the web server. To add
  another, append it to `$config['imgboard_staff_boards']` in `inc/instance-config.php` **and**
  to both `j|test` regexes in `docker/nginx/vichan.conf` (the static-file gate), then create
  the board in the mod panel.
- Per-board anonymous-name settings and an admin-managed random name list.
- Login throttling per username and per address (IPv6 /64), counted before the password is
  checked; Tor/I2P logins are limited per username. At most 100 mirror posts wait for approval
  at once.
- Every limit counts a **visitor**, not an address (`inc/limits.php`, and `$client_net` in
  `docker/nginx/nginx.conf`): a public IPv6 visitor is their whole /64. That covers posting, polls,
  searches, reports, passes, captcha guesses and page requests, and a ban on one IPv6 address covers
  its /64. Ten wrong captcha answers mean a ten-minute wait; staff can lift it at `?/passes`.
- Creating, changing or deleting a staff account asks for your own password again.

- **Two-step login** (`?/two-step`, every rank): a code from an authenticator app on top of the password, with eight backup
  codes. Each code works once. A Manager can turn it off for someone who lost their phone, on that person's account page.
  `?/settings` can require it for all staff, and Manage users shows who has it.
- **Editing a ban** changes only what is filled in. The ban keeps its appeals, linked devices and saved picture. It can be
  widened to the network around the address, and a **staff note** on a ban is never shown to the public.
- **Log out all other staff** (Manage users, Manager and up) for when a login may have been stolen.
- **Word blocklist**: accents, styled letters and look-alike Cyrillic or Greek letters count as the plain letter.
- **Verdict and timeline** on each device page: a plain-English summary of who this probably is, and
  when each address, browser or setting first turned up. Privacy browsers are labelled, not penalised.
- **Device alerts** (`?/fp-alerts`, Mod+): warns staff about posters who closely match a banned device
  and about raids (many new visitors at once; the limit is set on the page).
- **Same computer, other browser** (`?/fp/<hash>`, Manager): links two browsers on one computer when system, screen,
  processor count, clock and graphics maker agree *and* they share a network. Staff are alerted when a poster looks like
  a banned visitor who switched browsers. It is a hint and never blocks anyone.
- **Exact browser** (`?/fp/<hash>`, Mod and up): names the browser itself, not the name it gives. LibreWolf, Tor Browser,
  Mullvad Browser, Zen, Waterfox, Brave, Vivaldi, Edge, Opera and plain Chromium are told apart, with the version, how sure
  it is and why. It goes by which web features exist (`js/dteg/dteg-engine.js`), so a browser with a false name is marked as
  such. Floorp and other exact copies of Firefox cannot be told from Firefox, and the page says so.
- **Hints and forged reports** (`tools/selfcheck-dteg.php`): the verdict mentions a clock that does not fit the
  country of the connection, a language mismatch, machine-like typing and quick address changes, all without
  touching trust. An exact copy of another visitor's report, a report not sent from a page of the site, and a
  script that only claims to be a browser are spoof tells.
- Stored reports are compressed. After updating from before 2.5.9, run `php tools/compact-fingerprints.php` once in
  the PHP container to shrink the old ones.
- **Silent**: nothing DTEG does may show the visitor a prompt, an icon or a message. In browsers with fingerprint
  resistance (Tor Browser, LibreWolf) it never reads a canvas, because that puts a warning icon in the address bar. LibreWolf
  shows one for WebGL too, so WebGL is skipped there.
- Next to a post, staff see only the address and the FP hash.

### Site settings
`?/settings` (Manager+) covers everyday options: site name, announcement, posting rules, files, flood
limits, threads and protection. Each has a safe range and can be put back to its default. Saving there
and at `?/apis` needs the account's password again. Anything that could run code stays Admin only. The
list of settings is `imgboard_site_settings()` in `inc/settings.php`; add plain values only.

### Emergency controls
- **Attack mode** (`?/attack-mode`, Manager+): turns Cloudflare's attack mode on and off, or on by itself
  during a raid. Needs a zone ID and an API token at `?/apis`.
- **JSID** (permanent, Admin only) and **Maintenance** (temporary, any Manager) killswitch with
  a down-since timer.
- **Schizo**: nuclear reset that deletes every board except `meta`, wipes it down to its
  stickied and locked threads, and fires all mods. Admin only.

### Proof of work
Managers can turn on an [Anubis](https://github.com/TecharoHQ/anubis) proof-of-work check from
the dashboard when scrapers or bots are hammering the site. It is off by default, lets
verified search engines through, never applies to the Tor / I2P mirrors, and lets requests
through if the Anubis container is down. Archival crawlers that don't run JavaScript (the
Internet Archive / Wayback Machine) are let through too, but only from the archive's own
published IP ranges, so a spoofed User-Agent gains nothing; add another archive the same way.
Rules: `docker/anubis/policy.yaml`. How hard the puzzle is can be set at `?/settings` (Manager+), from
1 to 6. The default is 5, and each step is about 16 times more work. It takes effect at once; everyone
passes the check once more after a change. After editing `policy.yaml` itself, run
`docker compose up -d --force-recreate anubis`, because Anubis reads it only when it starts. The switch refuses
until the host you are on is listed in `VICHAN_ANUBIS_DOMAINS`. If the check ever keeps staff
out, `docker compose exec php rm /var/www/anubis-on.flag` turns it off.

### Server red and yellow logs
Managers and up, on the dashboard (`inc/server-log.php`, rules in `docker/nginx/vichan.conf`):
- **Server red logs** (`?/server-red-logs`): requests that look like an attack, with address, fingerprints, browser and what was
  tried. Kept 90 days. Tick lines to banish who sent them: a 403 on every page for the address, the fingerprints seen there and,
  if you want, the whole network. That is not a ban and does not show in the ban list; a normal, Screamer or Blacklist ban can be
  added. Staff, the server's own network and fingerprints that many visitors share are left alone.
- **Server yellow logs** (`?/server-yellow-logs`): PHP and web server errors and refused requests. Kept 14 days.
- Only what reaches this site's web server is covered, not logins to the server itself (SSH).

### Blocked visitors, and the same blocks on two sites
- `?/Blocks` lists blocked addresses, networks and fingerprints (`inc/blocks.php`). nginx refuses them on every page through flag
  files in `ipblock/`, except in the mod panel. /24, /48 and /64 networks work on static pages too; other sizes only in PHP.
- `tools/blocks-sync.php` gives two sites the same blocked addresses, fingerprints, words, links and file hashes. Run `export` on
  both, then `merge` on each with the other's export. An entry removed from one site since the last sync is removed from the other.
  A fingerprint is only the same on both sites if their fingerprint scripts draw the same text; bans are not copied.

### Darknet block
`?/tor-i2p` (Manager+, off by default) refuses visitors from darknets with a 403 on every page except the mod panel (`inc/darknet.php`):
- **Tor** and **Nym**: every published exit address, refreshed by `tools/update-vpn-lists.php` (run it nightly) or with the button on
  the page. Tor is also refused by Cloudflare's country `T1`. **I2P**: its default outproxy and the site's own I2P address.
  **Yggdrasil** and **cjdns**: their address ranges.
- **GNUnet**, **Lokinet**, **Hyphanet** (Freenet) and **ZeroNet** visitors cannot be recognised: there are no exits to the normal web, or
  no public list of them. A private I2P outproxy cannot be recognised either.
- **Refuse links to darknets** in `?/settings` is a separate switch. It refuses posts that link to any of these networks, also through
  websites that open `.onion` or `.i2p` pages. Staff from Janitor up are exempt (`$config['mod']['post_darknet_links']`).

### Flood protection
Works without an outside service (`docker/nginx/guard.sh`, `nginx.conf`, `vichan.conf`):
- The web container counts requests every 5 seconds. More than `VICHAN_FLOOD_RPS` (100 a second) for
  15 seconds is a flood: new visitors get the proof-of-work check, search closes, staff get an alert,
  and everything goes back to normal after ten calm minutes. It needs `VICHAN_ANUBIS_DOMAINS`. Managers
  can switch it off at `?/pow-check`.
- Staff pages have their own PHP workers, so the mod panel stays usable while the site is busy.
- Each visitor has limits on page requests, files, search and requests at the same time. Someone over
  a limit sees `static/busy.html`.
- Request sizes, run times, memory and log files are all capped, so a flood cannot fill the server.

This handles floods of requests. It cannot help when an attack fills the internet connection itself.

### Search engines
Canonical and link-preview tags, `DiscussionForumPosting` data on threads, `sitemap.xml` and
an Atom feed (`feed.xml`) of recent threads. Staff boards are never listed.

### Thread attributes
Each has an icon next to the thread's number and in the catalog (`static/attributes/`).
- Set by staff on the thread: **Sticky**, **Locked**, **Looped** (never deleted for being old), **Cyclical** (the oldest
  replies go when the thread is full) and bumplocked, whose icon only staff see.
- Chosen by whoever starts the thread, on boards where `?/boards` allows it (all off by default): **Poster IDs**,
  **Country flags**, **Restricted** (banned visitors, and those first seen less than 24 hours ago, cannot read it; the time
  is set at `?/settings`), **Images only** (every reply needs an image) and **Desktop only** (no phones or tablets).
- Restricted and Desktop only threads have no public page or JSON: `thread.php` checks each visitor first. Board pages list
  them without replies, and search, feeds and the homepage leave them out. Uploaded files stay reachable for anyone who has
  their address.

### Posting
- Options in the email field, in any order and combination: `sage` (no bump), `supersage` (also moves the thread from page 1 to
  page 2, once per visitor in 150 seconds, set at `?/settings`), `nonoko` (back to the board) and `anonymous` (hides name and poster ID).
- Built-in no-JS captcha on new threads — a bespoke **puzzle** (count the shapes / small sum /
  pick the odd word / type a token backwards; Classic distorted-text style also available), plus
  optional Cloudflare Turnstile / reCAPTCHA / hCaptcha. Country flags from Cloudflare's header.
- Extra upload types: WebM (with audio) and JPEG XL, AVIF, HEIC/HEIF, TIFF, ICO, PSD, MP4, all validated by ffmpeg or ImageMagick and thumbnailed. Ctrl+Enter submits the post form and quick reply.
- Animated thumbnails: animated GIF, WebP and PNG (APNG) uploads get a thumbnail that plays on its own without being clicked (`inc/lib/animated.php`, toggle `imgboard_animated_thumbs`); still images and video are unaffected.
- Managers and up can also attach OpenPGP files (`.asc`, `.gpg`, `.pgp`, `.sig`), offered as downloads.
- URL embeds (YouTube, Vimeo, Dailymotion, Rumble and more), polls, Tegaki and wPaint
  drawing, MathJax, ImgOps link.
- Your own posts are marked "(You)", on the name and on links to them; links to the first post of a thread are marked "(OP)".
- Many optional client scripts: quick reply, inline expanding, hover previews, thread
  watcher, infinite scroll, catalog search, post filtering, favourites and the rest of `js/`.
- Opt-in Soyjak Party Enhancer (Options > General, off by default; not in the staff mod view):
  [Soyjak Party Enhancer](https://greasyfork.org/en/scripts/612049-soyjak-party-enhancer),
  Apache-2.0, vendored unmodified in `js/enhancer/`. A daily GitHub Action in
  `mortally4634/dchan` opens a pull request when a newer release is published.
- **Popular threads** on the homepage: most replies this week, newer threads first. Number set at `?/settings`, 0 hides it.
- Optional, at `?/settings`: old threads stop being bumped, and posters cannot delete a thread that is old or has many replies.

### Hosting
- Docker stack with nginx, php-fpm, MySQL, Redis, plus optional Tor and I2P mirrors.
- Built to sit behind Cloudflare (Tunnel or proxy); real IP and country come from its headers.
- nginx denies PHP execution under `src/` and `thumb/`, so uploads never execute.

## Built-in protection

- nginx limits requests, form posts, searches and open connections per address, and drops stalled ones.
- Staff passwords use Argon2id; sessions and form tokens use HMAC-SHA-256 and end at logout. Logins are
  limited per address and per name.
- Database queries cannot carry a second statement.
- Links in posts open without access to the tab they came from, and other sites cannot change this
  site's tab or title. Characters that hide or reorder text are removed from names, subjects and file names.
- HTML written by staff goes through an allow-list (`inc/sanitize.php`).
- Crash details go to the server log; visitors get a short code to quote.

## Security rules for changes

1. Never commit secrets (`.env`, `inc/secrets.php`, `inc/instance-salts.php`).
2. SQL only through `prepare()` and `bindValue()`; board and table names only from validated sources.
3. Mod actions need both gates: `secure` / `secure_POST` (CSRF token) on the route and a
   `hasPermission()` check in the handler. Hiding a button is not a gate.
4. Log every staff action with `modLog()`.
5. Template autoescaping is **off**: add `|e` to every value a visitor can influence,
   including file contents and URLs. Use `|raw` only deliberately.
6. Every automatic defence (filter, ban, rate limit, hash ban) needs a staff screen and an undo.
7. Bulk-data access (fingerprints, IPs) is Admin only.
8. Run the checks in `tools/selfcheck-*` before a release. `selfcheck-text.php` finds typos.

## Not included

Deploy and backup scripts, secrets, branding images, banners.
Licenses: `LICENSE.md`, `LICENSE.Tinyboard.md`.

## Credits

Built on the work of:

- **Tinyboard** 0.9.6 — Copyright © 2010-2014 Tinyboard Development Group.
  <https://github.com/savetheinternet/Tinyboard>
- **vichan** — Copyright © 2012-2025 vichan-devel. <https://github.com/vichan-devel/vichan>
- **dchan** 2.8.4 — this fork. <https://github.com/mortally4634/dchan>

Data sources:

The optional VPN / proxy / datacenter blocking ("panic mode") on the Blocks page draws its
IP set from:

- **open-source-vpn-ip-lists** by Joe12387 — per-provider VPN exit IPs. Public domain (CC0 1.0).
  <https://github.com/Joe12387/open-source-vpn-ip-lists>
- **lists_vpn** by X4BNet — known VPN networks and datacenter / hosting networks (CIDR). MIT
  License, © 2026 X4B (Mathew Heard); upstream ASN data from IPLocate under CC BY-SA 4.0.
  <https://github.com/X4BNet/lists_vpn>

The darknet block uses the exit lists of the [Tor Project](https://check.torproject.org/torbulkexitlist)
([Onionoo](https://metrics.torproject.org/onionoo.html)) and the node list of the [Nym API](https://nym.com/docs/apis/nym-api).

Licenses: dchan is under the Apache License 2.0 ([LICENSE.md](LICENSE.md)),
`SPDX-License-Identifier: Apache-2.0`. Copyright (C) 2026 mortally4634.
The Tinyboard and vichan code it is built on keeps its own terms
([LICENSE.Tinyboard.md](LICENSE.Tinyboard.md)), and those notices must stay.
Bundled third-party files also keep their own, as named in each file: most scripts in `js/` are MIT, `js/mod/recent-posts.js` is
WTFPL, MathJax is Apache 2.0, Font Awesome is SIL OFL 1.1 and MIT, and `inc/lib/webm` comes from
[containerchan](https://github.com/ccd0/containerchan).
