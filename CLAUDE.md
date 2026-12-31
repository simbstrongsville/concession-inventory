# CLAUDE.md

Guide for any Claude session working on this repo. User-facing docs are
`readme.txt`; this file is the "why" and the house rules.

## What this is

A WordPress plugin for the school music boosters' concession stand: one list
of food and supplies, an after-game count on a phone, deliveries, Square sales
that lower the expected amounts, a reorder list and a low-stock email. Same
site and owner as `concession-menu-board` and `volunteer-signup`.

What Bob asked for:

- It **stands alone**: its items are not the menu board's items. The only tie
  is that it borrows the menu board's Square token and locations when that
  plugin is active and nothing is set here.
- Bob counts **after each game**, some things by the case and some by each.
- Food is given away without being recorded, so sales are an **estimate** and
  the count is the truth. The gap is the useful number.
- Napkins, trays and so on are in the same list, just not tied to Square.
- Ingredient tracking "might be overkill": keep it optional and simple.
- **Bob, the concessions head and the assistant use it** (0.4.0, Bob's request),
  always with a login. Not volunteers: ask before opening it up further.
- Low stock: a list, and an email that is **off** unless switched on in Settings
  (0.4.2, Bob's request; setting `send_low`). One storage location.

## Working rules (from Bob, the owner)

- Bob is the only developer. **Commit and push straight to `main`. No pull
  requests, no feature branches.** (Confirmed for this repo.)
- **Pushing a version bump to `main` publishes a release** that the site offers
  under Dashboard > Updates. Only bump when you mean to ship.
- When you ship, bump `Version:` and `CINV_VERSION` in
  `concession-inventory.php` and `Stable tag` in `readme.txt`, and add a short
  `== Concession Inventory (x.y.z) ==` section at the end of `readme.txt`.
- Bob talks in plain terms and isn't a PHP developer. Say where to click, and
  show screenshots (phone 390 wide and desktop) for anything visual.
- Nothing is ever written to Square.
- The repo is **public**: no tokens, Square ids, site URLs, names or emails.
- Email only through `wp_mail()` (WP Mail SMTP); no hard-coded From.
- No build step. Plain PHP 7.4+ and vanilla ES5-style JS.

## Layout

```
concession-inventory.php   Header, constants, requires
includes/install.php       Tables, cinv_settings(), cinv_now(), access, upgrade checks
includes/square.php        Read-only client, product list, cinv_sync_sales()
includes/data.php          Items, counts, deliveries, cinv_calc() (the expected amount), history
includes/mail.php          Low-stock email, cinv_fmt()
includes/rest.php          /wp-json/cinv/v1/* (all need cinv_use)
includes/page.php          /concession-inventory/ page (?cinv=1 without pretty links)
includes/admin-items.php   wp-admin Items: add, edit, add from Square, remove, bring back, drag to order
includes/admin-settings.php  wp-admin menu and Settings
includes/updater.php       GitHub release updates (same as the menu board's)
assets/admin-items.*       Drag and drop on the Items screen
assets/app.js, app.css     The whole phone page: Stock, Count, Received, Reorder, History
dev-tests/                 Not in the zip
```

## How the numbers work

- `expected = last count + deliveries since - Square sales since`, worked out
  on every read by `cinv_calc()`. All amounts are in **single units**; cases
  are only for typing and showing (`cinv_fmt()` and `fmt()` in app.js must
  stay the same).
- Never counted: starts from the first delivery; with neither, unknown (null),
  which is never "low".
- Tables (`{prefix}cinv_`): `items`, `links` (item <-> Square variation with
  `per_sale`, many to many), `batches` (one saved count or delivery), `moves`
  (its lines), `sales` (Square lines; returns negative).
- Counts and deliveries are ordered by move id; sales by `closed_at`. All
  times are UTC.
- A saved count stores `expected`, `sold` (NULL = not tied to Square, shown as
  "used" rather than "short") and `received`, so later changes to ties don't
  rewrite history. Two things do recalculate them: late sales, and undoing an
  earlier entry.
- `items.unit` ("Counted by") empty = single pieces. 0.3.1 wrote "each" into
  the empty ones and Bob had it undone in 0.3.2; leave them empty.
  The item form names it live: "uses 0.1 bag per sale" (0.5.1, Bob's OK).
- Items are switched off (`active`), never deleted.

## Square sync

- `cinv_sync_sales()` runs hourly, when the page opens (at most once a minute)
  and right before a count is saved. It looks back 3 days for late offline
  sales; `line_key` (order + line uid) stops doubles.
- Option `cinv_sync`: `at`, `upto`, `sig` (locations), `rebuild`, `error`. If
  the locations change, `sales` is emptied and fetched again from the oldest
  "last count"; saved counts are not recalculated from that partial history.
- After an outage it carries on from `upto`, so nothing is missed. The page
  shows a warning while Square can't be read.

## Access (0.4.0)

- `cinv_use`: the phone page and all of REST. Administrators, and the menu
  board plugin's **Concessions Lead** role, which carries the cap itself.
- `cinv_manage`: Items and Settings in wp-admin (the Square token is there).
  Administrators only; the phone page hides its links to Items for everyone else, and has no
  Settings link for anyone (0.4.1, Bob's request).
- The menu board's ☰ menu: we add "Inventory" through `cmb_nav_links` (priority
  20, so it is last) and show its button left of the title. Without the menu
  board plugin (0.12.0+) the page works the same, just with no menu.

## The page

- Totals come first everywhere (0.1.1 and 0.1.2, Bob's request): in lists the
  total is large with "2 cases + 20" small and grey under it (`amount()`), in
  sentences and the email it is "116 (2 cases + 20)" (`fmt()`, `cinv_fmt()`).
- Bottom menu (0.1.3, Bob's request; the white one was easy to miss): dark green bar
  like an app, an icon over each label, the open page's icon on a green pill,
  the low count as a red badge. Keep it standing out.
- Order (0.3.0, Bob's request; replaces 0.2.0's "Move sections" on the phone):
  drag handles on wp-admin > Inventory > Items, for sections and for items
  inside a section, saved on every drop. One order for every page and the
  email, applied by `cinv_sort()`. Option `cinv_section_order` holds section
  names (new ones last); `items.sort` is the place in a section, 0 = nobody
  has dragged it yet, so A to Z.
- Reorder has "Email this list to me" (0.5.0, Bob's request): `POST /email-list`,
  always to the tapping login's own address, whatever `send_low` says. No link
  to WordPress there (same request).
- The list of Square sales not tied to any item was removed in 0.2.1 at Bob's
  request. Don't bring it back.
- Items are only added, edited and removed in wp-admin > Inventory > Items
  (0.3.0, Bob's request). The phone page has no item editing and there are no
  REST routes for it.
- Under an item's name on Stock, Count and Received: only the case size, "2 per
  case" (0.3.3, Bob's request: "only show the case sizes, not the
  expectations"). No expected amount and no gap while counting; the gap shows
  once the count is saved, and in History. The box next to Cases is labelled with the plural of "Counted by",
  or "Singles" when that is empty.
- Typed numbers live in localStorage until saved. Each save sends a key, so a
  retry on bad wifi can't save twice.

## Releases

Same as the menu board: `release.yml` publishes `v<version>` with
`concession-inventory.zip` when the version on `main` is new, and fails if the
two version numbers differ. The zip name and the folder inside must not
change. Bump `CINV_DB_VERSION` when a table changes. Afterwards check
`gh api repos/simbstrongsville/concession-inventory/releases/latest`.

## Testing before you push

See `dev-tests/README.md`: PHP lint, `bin/build-zip.sh`, `test-flow.php`,
`e2e.test.js`.

## Ideas not built (ask Bob first)

- Shelf order for the count page; how much to order, not just what is low.
- A count link for volunteers.
