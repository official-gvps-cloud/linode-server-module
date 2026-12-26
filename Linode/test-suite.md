# Building and testing the Linode server module

How the Linode (Akamai) server module in `modules/Servers/Linode/` is built,
linted, tested and packaged. It mirrors what has actually been run for every
change to the module, not an aspirational process.

---

## 1. What is in the module

| File | Role |
|---|---|
| `LinodeModule.php` | The PNLCS server module: lifecycle (create, suspend, unsuspend, terminate, renew, password, package), usage provider, staff/customer panels, product card, region/OS curation |
| `LinodeClient.php` | Thin Linode API v4 client (token, 429 returned with `Retry-After` for the queue, small result arrays, no exceptions) |
| `LinodeCatalog.php` | Regions, instance types and deployable images from the API |
| `StorePlans.php` | Cached public plan limits and option labels for store cards |
| `hooks.php` | Admin hostname default, admin edit-form consent checkbox, upgrade consent guards and Linode product checkout enhancements |
| `pnlcs.json` | Module manifest (name, version, requires) |
| `resources/views/*.blade.php` | Admin, client and product panels, checkout OS cards, wizard and the interactive region map (`checkout-region-map*.{blade.php,svg}`) |
| `tests/LinodeModuleTest.php` | The module PHPUnit suite (provisioning, lifecycle, panels, billing, checkout) |
| `tests/LinodeShellTest.php` | The web-console PHPUnit suite (host-key pinning, command parsing, route authorization) |
| `tests/LinodeLossGuardTest.php` | The consent/loss-guard parsing suite (strict acknowledgement values, target IDs, stored flags; includes DB-free cases) |
| `tests/LinodeTransferBillingTest.php` | The database-free transfer-ledger suite (month evidence, floor absorption, rollover, per-rate buckets, legacy migration) |
| `phpunit.xml` | Self-contained test configuration |

The module is a drop-in folder: `modules/Servers/Linode` inside a PNLCS
install. Nothing in PNLCS core is edited.

---

## 2. Toolchain

The module targets **PHP 8.4** and **PNLCS >= 1.36** (Laravel 13).

For the existing **PNLCS 1.38.0** Windows development install, use PHP Studio
8.4 and a disposable MariaDB test database. Follow the local `AGENTS.md` if
available. Skip the disposable install setup below. Core migrations use
`SHOW INDEX`; the default SQLite configuration fails on this release.
`RefreshDatabase` clears tables, so verify the test database and port and
ensure Laravel configuration is uncached before starting PHPUnit.

For a separate disposable build without PHP on `PATH`, an example portable
toolchain layout is:

```
<session>\files\php\            portable PHP 8.4 (from windows.php.net, SHA-256 verified)
<session>\files\php\php.ini     curl, fileinfo, mbstring, openssl, pdo_sqlite, sqlite3, zip, intl, gd
<session>\files\cacert.pem      CA bundle for HTTPS
<session>\files\composer.phar   Composer
<session>\files\pnlcs-main\    a disposable copy of the PNLCS core (public GitHub repo)
```

If a machine already has PHP 8.4 and Composer, use those instead; the commands
below are the same.

---

## 3. One-time setup for running the suite

The suite runs inside a PNLCS install (it resolves PNLCS classes, models and
migrations), so:

```powershell
# a disposable core copy - never a production install
git clone --depth 1 https://github.com/Panelica/pnlcs.git <session>\files\pnlcs-main

# dependencies
& <session>\files\php\php.exe <session>\files\composer.phar install --no-interaction --prefer-dist
```

Then copy the module into it (a fresh copy before every run, so the test
never runs against a stale module):

```powershell
Remove-Item <session>\files\pnlcs-main\modules\Servers\Linode -Recurse -Force
Copy-Item modules\Servers\Linode <session>\files\pnlcs-main\modules\Servers\Linode -Recurse
```

**SQLite compatibility of the core migrations.** The suite uses an in-memory
SQLite database. A few PNLCS core migrations contain MySQL-only SQL, so the
disposable copy is patched (never the repo):

- `2026_04_06_000002_create_dynamic_translations_table.php` - `SHOW INDEX FROM`
  replaced with `Schema::getIndexes()`.
- `2026_07_27_120000_normalize_ticket_status_case.php` - `WHERE BINARY status`
  becomes a plain `WHERE` on SQLite.
- `2026_10_30_000001/000002_add_tax_rule_id_*.php` - multi-table `UPDATE ...
  JOIN` rewritten as a correlated subquery on SQLite.
- `2026_03_31_080001_create_final_whmcs_tables.php` - `SET FOREIGN_KEY_CHECKS`
  only on non-SQLite drivers.

With a MySQL/MariaDB test database instead, these patches are unnecessary and
the suite runs unmodified (`APP_ENV=testing` is required - the suite refuses
to refresh a non-testing database).

---

## 4. Running the suite

```powershell
cd modules/Servers/Linode
../../../vendor/bin/phpunit -c phpunit.xml
```

From outside the module (what the automation uses):

```powershell
$env:APP_KEY = 'base64:' + <a random 32-byte key>
cd <session>\files\pnlcs-main
& <session>\files\php\php.exe vendor\bin\phpunit -c modules\Servers\Linode\phpunit.xml
```

`phpunit.xml` sets `APP_ENV=testing`, `DB_CONNECTION=sqlite`,
`DB_DATABASE=:memory:`, array cache/session, sync queue, the array mailer and
`BCRYPT_ROUNDS=4`, so no real service is touched. A full run takes about
20-90 seconds.

**Every HTTP call is faked** with `Http::fake()` - no Linode token is needed
and no request leaves the machine. The shell tests also substitute the SSH
transport, so no socket is opened. `Http::preventStrayRequests()` in `setUp()`
makes an unexpected request fail loudly instead of going out.

---

## 5. What the suite covers

`tests/LinodeModuleTest.php`, `tests/LinodeShellTest.php`, `tests/LinodeLossGuardTest.php` and `tests/LinodeTransferBillingTest.php` — **271 test methods** (the exact assertion total is updated from the next full run on PNLCS 1.40.0), grouped by area:

- **Platform contracts**: module loads, manifest (port 443, token credential,
  usage provider), metrics declaration, `pnlcs.json` shape.
- **Provisioning**: create sends the right payload and records the instance;
  server defaults; label cleaning; idempotency; an ambiguous create is
  reconciled by tag instead of buying a second server; retryable vs.
  non-retryable failures.
- **Lifecycle**: suspend/unsuspend/terminate (404 = gone), password, resize.
- **Usage**: pagination, specs and transfer, snapshot in bytes, CPU and
  network in/out from stats, legacy billing columns.
- **Transfer overage**: exact-rate charges, the $5 threshold, pending/rate
  buckets, mixed-rate descriptions, fractional byte repeats, and failure keeps
  the state retryable. Ledger transitions are covered database-free in
  `tests/LinodeTransferBillingTest.php`: gradual same-month recovery and floor
  absorption, stale unchanged data at a UTC month boundary, pre-boundary drops
  kept conservative, a genuine month rollover after two fresh low samples
  (including usage below the old floor and a confirming reading already over
  quota), consecutive months below the old peak, old-counter return under the
  same-month floor, legacy GB migration (pending reconstructed from seen minus
  billed minus quota, stale due cents ignored, missing legacy rate attribution,
  missing observation month anchored conservatively) and rate buckets carried
  across a period transition. `tests/LinodeModuleTest.php` exercises the hourly
  poll, threshold and confirmed-reset settlement, rate changes, failure
  retryability and the simulated UTC month-crossover path.
- **Data-loss consent**: `packageChangeProblems()` blocks losing Backups or
  the Private IPv4 until acknowledged, and the acknowledgement is kept for
  the post-payment apply; a direct `changePackage()` without it sends no
  cancel/release call. The admin service edit-form hook (`AdminAreaFooterOutput`
  on `GET admin/services/*`) adds the same acknowledgement checkbox only for
  active or suspended Linode services with an active server and product, and
  leaves other services untouched. The `Upgrade::creating` guard refuses an
  unacknowledged same-product option loss before the upgrade row or invoice is
  created, while `Upgrade::created` binds consent to the accepted upgrade
  (product or configoptions) as a per-upgrade bound entry without overwriting
  pending consent.
- **Loss-guard parsing**: per-option acknowledgements accept only `1`/true;
  `false`, `no` and nested arrays are rejected; stored consents require matching
  target IDs and strict boolean flags. Focused run: 15 tests / 99 assertions;
  the 10 new tests include 4 DB-free tests with 49 assertions.
- **Web console**: SSH host-key pinning before login, RSA algorithm
  canonicalization, refusal of malformed or changed keys, public-IPv4-only
  hosts, and the route's ownership/product/server guards.
- **Customer/staff actions**: the button list per status, boot/power,
  snapshots, restore, reinstall (opaque image tokens, allow-list), rename and
  domain sync, rDNS set/reset/ownership.
- **Checkout options**: the product page creates and removes custom fields
  and configurable options, region and OS restrictions persist. The client
  hook renders the wizard only for Linode products. In the browser, check
  Configure → Details → Review, Back, required fields, OS pricing and the
  final cart line. Stop before placing any order.
- **Panels**: rendered as HTML (never escaped), brand and no provider text,
  specs only, the `sv-*` layout, section sub-pages, no HTTP while rendering.
- **Whitelabel and cleanup**: image filtering, tag prefix, overage toggles.

---

## 6. Lint

```powershell
& <session>\files\php\php.exe -l modules\Servers\Linode\LinodeModule.php
& <session>\files\php\php.exe -l modules\Servers\Linode\LinodeClient.php
& <session>\files\php\php.exe -l modules\Servers\Linode\LinodeCatalog.php
& <session>\files\php\php.exe -l modules\Servers\Linode\hooks.php
& <session>\files\php\php.exe -l modules\Servers\Linode\tests\LinodeModuleTest.php
```

`php -l` does not parse Blade; a broken Blade directive shows up as a test
failure (`ViewException: syntax error`), which is how an inline `@if` glued to
a word was caught.

---

## 7. Packaging

The dist zip is named after the module version in `pnlcs.json`
(`linode-server-module-v<version>.zip`), so every build stays identifiable and
a previous release is never overwritten. Read the version first, then build:

```powershell
$version = (Get-Content modules\Servers\Linode\pnlcs.json | ConvertFrom-Json).version
Add-Type -AssemblyName System.IO.Compression.FileSystem
$src = 'modules\Servers\Linode'
$zipPath = "dist\linode-server-module-v$version.zip"
if (Test-Path $zipPath) { throw "Refusing to overwrite $zipPath" }
$zip = [System.IO.Compression.ZipFile]::Open($zipPath, 'Create')
Get-ChildItem $src -Recurse -File | Where-Object { $_.FullName -notmatch '\\\.mimosa\\' } | ForEach-Object {
    $rel = $_.FullName.Substring((Resolve-Path $src).Path.Length + 1).Replace('\', '/')
    $entry = $zip.CreateEntry("Linode/$rel")
    $o = $entry.Open(); $i = [System.IO.File]::OpenRead($_.FullName); $i.CopyTo($o); $i.Dispose(); $o.Dispose()
}
$zip.Dispose()
```

Rules: entries are `Linode/<path>` with **forward slashes** (so they extract
on Linux), and the `.mimosa` hook state is never shipped. Check the manifest
parses too:

```powershell
& <session>\files\php\php.exe -r "json_decode(file_get_contents('modules/Servers/Linode/pnlcs.json')); echo json_last_error() === JSON_ERROR_NONE ? 'OK' : 'INVALID';"
```

Every change to the module ends with: lint, full suite, version bump in
`pnlcs.json`, and a new `dist/linode-server-module-v<version>.zip` (a fresh
file per version - never edit or overwrite an existing dist zip).

---

## 8. Definition of done for a change

1. `php -l` clean on every changed PHP file.
2. Full suite green (new behaviour covered by a test that fails without it).
3. README updated when behaviour or setup changes.
4. `pnlcs.json` version bumped and valid JSON.
5. `dist/linode-server-module-v<version>.zip` built from the current module folder.
