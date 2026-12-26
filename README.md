# Linode (Akamai) server module for PNLCS

Sell and provision Linode compute instances from PNLCS: create, suspend, unsuspend, terminate, resize, reset the root password, power control and backup snapshots from the service pages, plus usage metrics and a client-area instance card. The module is built on the PNLCS module platform: the server form, credentials, product card, panels and usage tiles are declared by the module itself, so nothing in the PNLCS core is edited.

Version 1.0.3 · Author GVPS · Requires PNLCS 1.36-1.x (1.40.0 supported) · PHP 8.4

## Contents

- [Requirements](#requirements)
- [Install](#install)
- [Linode API token](#linode-api-token)
- [Product settings](#product-settings)
- [What the module does](#what-the-module-does)
- [Whitelabel](#whitelabel)
- [Retries and errors](#retries-and-errors)
- [Usage tiles](#usage-tiles)
- [Transfer overage and usage](#transfer-overage-and-usage)
- [Billing caveat](#billing-caveat)
- [Service pages](#service-pages)
- [Tests](#tests)
- [Version and changelog](#version-and-changelog)

## Requirements

- PNLCS 1.36 or later, below 2.0.
- PHP 8.4.
- A Linode account and a Linode Personal Access Token.
- No `composer install`: the module uses Laravel's HTTP client and the classes PNLCS already ships.

### PNLCS 1.40.0 compatibility

- A product priced by its options (`priced_by_options`) keeps the core store card's **from** price instead of having it rewritten to `$0.00`; its option pickers still update the configure link.
- The product card warnings use PNLCS's `alert alert-warning` classes, so the admin dark theme remaps text and background together.
- The core `client.services.usage` route is given `throttle:30,1`. `snapshot()` also wraps its three provider reads in a non-blocking cache lock: concurrent requests get the last snapshot, and when all three reads fail a 15-second negative result is cached so repeated parallel page views do not exhaust the shared provider limit.
- The checkout root-password field is removed from repopulated old input before the core custom-fields partial reads it: the module registers a view creator on the partial, whose `old()` call runs while the configure page's content section is captured — before the layout's head hook could clean the session. A standalone script masks the field independently of the checkout wizard.
- The reinstall form says a blank password is generated and saved on the service (reset from the service page), matching the reinstall email, which never contains the password.
- Retrying an interrupted plan change uses only the stored marker consent (`backups_intent`, `private_ip_intent`), never the live service options.

## Install

### ZIP

1. Take the latest `linode-server-module-*.zip` release archive from the repository.
2. Extract it into `modules/Servers/`. The entries are prefixed `Linode/`, so the files land in `modules/Servers/Linode`.
3. Open **Setup → Modules**: *Linode (Akamai)* appears under Servers, marked **Third-party**. Switch it on.
4. If you upgraded from an older Linode module, run `php artisan migrate --force` once. It applies the module migration that widens `upgrades.original_value` and `new_value` to TEXT so multi-option upgrades are not truncated. The migration is idempotent; check `php artisan migrate:status` if unsure.

### Manual

Copy this folder to `modules/Servers/Linode` in your PNLCS install, then enable it under **Setup → Modules** as above.

### Server setup

Open **Setup → Servers → New server**:

- **Type**: Linode. The hostname fills itself with `api.linode.com` (the `AdminAreaFooterOutput` hook in `hooks.php`, only while the field is empty), and the port with `443` from the manifest. PNLCS's generic default is `8443`; this module overrides it because the Linode API is HTTPS on 443.
- **Linode API Token**: the only credential. PNLCS stores it encrypted in `access_hash` and refuses to save an active Linode server without one. The password field is not used by this API.
- **Linode** block on the same form: the defaults used when a product or order does not choose: default region, default instance type, default image (`linode/ubuntu24.04`; image ids use a dot in the version), resize migration style, and the optional **Expected SSH host-key fingerprints** (space-separated `SHA256:...` values; when set, the web console refuses any key whose fingerprint is not listed and pins a matching one automatically — leave empty to keep the first-use confirmation flow described under Service pages).
- Save, then run the connection test to confirm the token works.

### Product setup

Create a product under **Products → New product**:

- **Server type**: Linode (choose the server or server group).
- **Package**: pick the Linode plan (instance type). The drop-down lists your Linode account's plans live, with specs and price. This is PNLCS's own Package field, so upgrades, downgrades and account import work.
- In the **Linode** card pick the region and image. The drop-downs come live from your Linode account once a server is saved.
- Set pricing and save.

## Linode API token

Create it in [Linode Cloud Manager](https://cloud.linode.com) → *Profile* → *API Tokens* → *Create a Personal Access Token*.

| Scope | Access | Why |
|---|---|---|
| Linodes | Read/Write | Create, boot, shut down, delete, resize, reset password, rebuild, snapshots |
| Account | Read only | Connection test |
| Events | Read only | The recent-activity panel on the customer's page (optional: without it the panel is empty) |
| Images | Read only | Image list in the product form |

The token is stored in the server record's `access_hash` column, which PNLCS encrypts at rest. It is never written to logs or invoices. Logged request payloads drop `root_pass`, `authorized_keys` and `authorized_users`, and redact `metadata.user_data`.

## Product settings

The plan is PNLCS's Package field (`package_name`). It is not stored in the Linode card's `config_options`. The card stores the rest in the product's `config_options`:

| Key | Meaning |
|---|---|
| `linode_region` | Region id, e.g. `us-east` |
| `linode_type` | Instance type id, e.g. `g6-standard-2` (used when the Package field is empty) |
| `linode_image` | Image id, e.g. `linode/ubuntu24.04` |
| `linode_firewall_id` | Linode Cloud Firewall id |
| `linode_swap_size` | Swap size in MB |
| `linode_backups` | `1` to enable Linode backups |
| `linode_private_ip` | `1` to assign a private IPv4 |
| `linode_ssh_keys` | SSH public keys, one per line |
| `linode_user_data` | Cloud-init user data |
| `linode_images` | Operating systems allowed at checkout and reinstall (empty = all deployable) |
| `linode_overage_enabled` | `1` to charge transfer overage |
| `linode_egress_cost_gb` | Linode egress cost per GB |
| `linode_egress_markup_gb` | Your markup per GB |

Defaults for region, type and image can also be set per server; a product value wins over a server default.

### Letting the customer choose

Create ordinary configurable options on the product with these option keys (the part before `|` in the option name):

- `linode_region` (choices like `us-east|Newark, NJ`)
- `linode_type` (choices like `g6-standard-2|Linode 4 GB`)
- `linode_image` (choices like `linode/ubuntu24.04|Ubuntu 24.04`)
- `linode_backups` (`0|No backups`, `1|Enable backups` - price it)
- `linode_private_ip` (`0|No private IP`, `1|Private IPv4`)

The customer's choice wins over the product setting and the Package field.

### The customer order form

The Linode card on the product page has a **Customer order form** section. Ticking a box creates the PNLCS field for you (unticking removes it and its answers):

- Configurable options: **region** and **operating system**, each as a checkbox list of what the admin allows.
- Product questions: **hostname**, **root password**, **SSH keys** and **cloud-init user data**.

Backups and private IPv4 have one control each above that section - **Off**, **On by default**, or **Customer chooses at checkout** (with the backups price). "Chooses" creates the checkout option; the other two hide it and the product default decides. There is no second checkbox for the same feature.

The region list is the restriction: the checklist on the product page sets exactly which regions the customer may choose from (none selected = every region Linode says can run the product's plan). **Select all available** ticks every plan-available region without picking ones Linode marks as unavailable. Each product sells one plan, so this is the per-plan region restriction. Regions that cannot host the plan are marked and disabled in the list using Linode's own availability data, and a removed region is hidden from the order form while services that already bought it keep their record.

On the configure page the Region dropdown is replaced by an interactive world map (Natural Earth coastlines, inlined with no external requests), placed first in the configure step. Click a marker to select the region; grouped metros open a short list to disambiguate, and the search box, keyboard arrows and zoom controls are secondary aids. The map drives the native PNLCS select, so the order summary, validation, billing-cycle prices and cart submission are unchanged. Backups and Private IPv4 sit side by side as option tiles below the map. Store links like `?vps_region=<sub-option id>` still preselect the region, and without JavaScript the native dropdown remains.

The operating-system list works the same way: the multi-select sets which images the customer may order or reinstall (none selected = every deployable image). Deprecated images, Linode's public Kubernetes/LKE images and the account's own private images are never offered - a private image can hold another customer's or the operator's data - and a deprecated image saved earlier is dropped the next time the product is saved.

Turn off **Show domain options** on VPS products so the native form also works without JavaScript. Enable the **Hostname** order question for server naming. Details uses the product's configured questions and the original PNLCS inputs.

The OS cards keep the original **Operating system** select for pricing and submission. Link only one OS option group per product. Check **Setup → Configurable Options** for duplicates. **+ Sub** sets per-cycle prices for new choices. Module-generated OS choices start at zero.

The **Store URL** field on the Linode card edits the product's slug - the segment after `/client/store/configure/`. PNLCS derives it from the product name and has no admin field for it, so a renamed product can keep an old URL. The value is sanitized and made unique (`-2`, `-3`, ...) when another product already uses it, and old links stop working when it changes.

The order answers are read when the instance is built: a supplied root password (at least 10 characters with letters and numbers) is used instead of a generated one, SSH keys are installed with the product's, backups and private IPv4 follow the customer's choice, and the hostname wins over the service domain. The plain-text password answer is deleted once the password is stored encrypted on the service. On the configure page a view creator strips the root-password question from old input before the core partial's `old()` call, so a validation redirect never renders the password in clear text; a standalone mask script works independently of the checkout wizard.

## What the module does

| PNLCS action | Linode API |
|---|---|
| Create | `POST /v4/linode/instances` (the customer's checkout choices are applied; the root password is stored encrypted on the service) |
| Suspend | `POST /v4/linode/instances/{id}/shutdown` |
| Unsuspend | `POST /v4/linode/instances/{id}/boot` |
| Terminate | `DELETE /v4/linode/instances/{id}` |
| Change password | `POST /v4/linode/instances/{id}/password` |
| Change package | `POST /v4/linode/instances/{id}/resize` |
| Usage update | `GET /v4/linode/instances` + `GET /v4/linode/instances/{id}/transfer` |
| Connection test | `GET /v4/account` |
| Staff/customer buttons | `POST .../{id}/boot`, `/shutdown`, `/reboot`, `POST .../{id}/backups`, `POST .../{id}/backups/{backup_id}/restore`, `POST .../{id}/rebuild`, `PUT /v4/linode/instances/{id}` (rename), `POST .../{id}/password`, `GET /v4/linode/instances/{id}` (status refresh) |
| Reverse DNS | `PUT /v4/networking/ips/{address}` |
| Recent activity | `GET /v4/account/events` |

Create is idempotent: a service that already has a Linode id is never provisioned twice, and a create request with an ambiguous outcome is reconciled by its tag before another `POST` is sent, so PNLCS's retry queue is safe.

### Hostname

A service with a hostname names its instance with it (cleaned up to the provider's label rules: it starts with a letter, ends with a letter or digit, and never has two of `-`, `_` or `.` in a row). Without one the module names the instance `{brand-slug}-{service id}` (for example `gvps-42`) - never the provider's own `linode<id>` name, because the customer sees this name. The service takes the instance's name, so the service lists and the client's service page have one to show.

## Whitelabel

The customer card and the module's emails use the **Customer-facing brand** from the server settings (Setup → Servers). Left empty, it uses the shop's company name, so customers see your brand rather than the upstream provider.

What is kept out of the customer area: the provider's name in the card and mail copy, its Cloud Manager link, its image and plan ids (shown as catalog labels, and the reinstall form posts opaque tokens), its `linode<id>` instance names, and the provider name in its own API error text. The staff and admin screens still say Linode on purpose - that is the operator's information.

What cannot be whitelabelled: the IP addresses are the provider's, so whois and reverse DNS still point at the upstream network.

Each instance is tagged with the server's **Instance tag prefix** and the service id. An empty prefix uses the brand slug (`gvps-42`). Snapshots are labelled with the brand slug too, and a provider-default reverse DNS is shown to the customer as "default" rather than printed.

## Retries and errors

A refusal from Linode is classified for the retry queue:

| Outcome | Queue behaviour |
|---|---|
| Linode unreachable, 5xx, rate limit (429) | queued for automatic retry (`RATE_LIMIT` honours `Retry-After`) |
| Bad image / region / type / label / password (`INVALID_IMAGE`, …) | **fails once** with a staff alert — retrying cannot fix a wrong id |

Every API action is written to **Setup → Logs → Module** (request payloads have the generated password and SSH keys removed).

## Usage tiles

The service page shows live tiles fed by PNLCS's usage endpoint (`livePayload` → `snapshot()`):

- **CPU**: percent, the latest reading of the `/stats` `cpu` series, with a limit of 100.
- **Network in / out**: kbit/s, the latest `netv4` and `netv6` readings summed and divided by 1000 (Linode reports bits/s; the platform stores whole numbers).
- **Disk I/O (blocks/min)** and **Swap I/O (blocks/min)**: the latest readings of the `/stats` `io.io` and `io.swap` series. Linode reports these as a block rate per second; PNLCS stores usage as whole numbers, so the rate is converted to blocks per minute before rounding - a sub-1 block/s average (the docs example is 0.19) would otherwise truncate to 0 and the tile would show nothing. Linode reports disk activity as a rate, never filesystem space in use, so there is deliberately no "disk used" number; the plan's disk allocation is listed as the allowance in the usage card. The unit sits in the tile label because the strip renders these metrics as bare counters.
- **Monthly transfer**: from `/transfer` (used bytes, quota in GB; the plan's included transfer is the quota when the account pools it). The hourly poll keeps the prorated allowance in the services table.

Every declared metric is returned even when Linode has no reading. A newly created instance has no readings for about 15 minutes, and the tiles show "—" until then. Swap I/O at `0` is a real reading (swap not in use), not a missing one.

The hourly poll (`pnlcs:usage-polling`) feeds the transfer and billing columns and the staff strip; the live endpoint feeds the tiles each time the page opens. Because the module declares a usage provider, PNLCS calls `snapshot()` per active service instead of `usageUpdate()` — so the record sync (status, addresses, specs, disk limit), the activity/snapshot/catalog cache warm and the transfer-overage billing ride along in `snapshot()`, guarded to once an hour per service. A response without an `io` series leaves a warning in the log (`Linode stats response has no io series`) rather than two permanently blank tiles. The live route is throttled, an in-flight lock coalesces concurrent snapshot reads (losing requests return the last snapshot), and an all-failed read is negatively cached for 15 seconds.

## Transfer overage and usage

Each Linode plan includes a monthly transfer allowance. The module reports the instance's transfer usage and allowance on every hourly poll (the `bw_usage`/`bw_limit` columns, in MB) and can charge the customer for what goes over it:

- The Linode card on the product page has a **Transfer overage** control: enable it, enter Linode's egress cost per GB for the region(s) you sell (see Linode's pricing page - the API does not expose the regional rates) and your own markup. The customer is charged the sum per GB.
- PNLCS's own overage column holds a per-MB rate in `decimal(10,4)`, so it cannot express rates like $0.005/GB (the minimum is $0.1024/GB). The module therefore raises ordinary PNLCS billable charges (`BillableItem`) from the poll: once the unbilled overage reaches $5 (`OVERAGE_BILL_THRESHOLD`), and the remainder when a reset is confirmed. PNLCS invoices them like any one-off charge.
- Linode's `GET /v4/linode/instances/{id}/transfer` returns used bytes, quota and billable GB for the current monthly counter, but no period id or timestamp. `/transfer/{year}/{month}` is a rolling 30-day view of the current month and is not used. Because the exact reset time is unknown, the module uses a heuristic ledger: a monotonic byte high-water mark per service, plus the UTC month in which that high-water was observed (`linode_transfer_high_water_month`) as evidence only. An unchanged or stale reading does not advance the stored observation month, so it cannot erase the calendar evidence needed for a later reset. A drop is considered a reset only after a second lower reading, and is treated as a genuine new monthly period only when the observation month is older than the current UTC month and both low samples were seen in the current month (`linode_transfer_reset_candidate_month`). Same-month drops keep the old high-water as a floor, so gradual or abrupt recovery toward it is absorbed instead of priced again. On a confirmed monthly transition, old pending is settled with its per-rate buckets, the new period is billed from zero including usage below the old floor (even when the confirming reading is already over quota), and new pending/rate buckets are carried forward.
- This is a conservative heuristic, not a guarantee against duplicate charges. Ambiguous resets - a drop begun before the month boundary, legacy state without an observation month, or a same-month glitch - stay under the old floor and can **underbill** the next period until a later month supplies two fresh low samples or usage exceeds the floor. Conversely, stale or recovering provider data reported across a month transition, or two low samples that are still an old counter, can be mistaken for a new period and **overbill** usage below the old high-water; the API data cannot distinguish those cases. Reconcile with Linode's own billable GB in Cloud Manager and audit `BillableItem` rows when investigating. `/transfer` is per instance while Linode may pool transfer at the account level or omit a per-instance quota; the module falls back to the plan's included transfer when quota is missing, so pooled/account billing and per-service ledger totals can differ. The ledger keys are `linode_transfer_seen_bytes`, `linode_transfer_pending_cents`, `linode_transfer_billed_cents`, `linode_transfer_pending_rates`, `linode_transfer_reset_floor_bytes`, `linode_transfer_high_water_month`, `linode_transfer_reset_candidate_bytes` and `linode_transfer_reset_candidate_month`; clearing them re-baselines the next poll from the provider's current reading.
- Migration from the older four-decimal GB ledger (`linode_transfer_seen_gb`, `linode_transfer_billed_gb`, `linode_transfer_rate`, `linode_transfer_due_cents`) reconstructs pending cents from `(seen_gb - quota - billed_gb)` at the stored legacy rate (or the current rate when no legacy rate exists) rather than trusting a stale due-cents total. Because those legacy rows did not record an observation month, the first poll anchors the month to the current UTC month; a new-period reset then needs a later month change plus two fresh low samples. If a legacy state lacked a rate or combined several rates, the original per-rate split is not recoverable and the reconstructed pending is attributed to the known/current rate; the old keys are removed when the new state is written.
- Rate changes apply only to newly consumed overage: cents already computed stay in per-rate buckets at the rate they were computed with and are not re-rated at the new price. When a charge spans rates, its description lists each rate's GB amount rather than implying one rate.
- If you also enable PNLCS's built-in overage, the customer is billed twice - the product card warns when it is on and has a **Turn off PNLCS's built-in overage** checkbox, the only place to switch it off (PNLCS has no screen for it).
- Disk overage does not apply: Linode reports the disk allocation, not the disk actually in use.

Ledger regression coverage lives in `tests/LinodeTransferBillingTest.php` (database-free: gradual same-month recovery, stale month-boundary readings, consecutive months below the old peak, pre-boundary drops, first confirmed reading over quota, legacy migration, rate buckets across transitions and mixed-rate descriptions) plus the transfer overage cases in `tests/LinodeModuleTest.php`.

The customer's card shows transfer used against the allowance, the GB over it, a usage bar and the plan's allowances (vCPU, RAM, disk, transfer); CPU is live in the resource strip. Linode's API does not report memory or disk in use, so those are shown as the plan's allowance.

## Billing caveat

Linode bills an instance while it exists, even when it is powered off. **Suspend** stops the server but does not stop Linode's charge; **terminate** is what frees the resources. If you suspend for non-payment, terminate after your retention period.

PNLCS records an upgrade as completed and moves the billing even when the server-side change cannot run afterwards (for example the instance is unreachable when the paid upgrade is applied). The module cannot roll that back from the package side: it persists each provider change it did make in `module_data` and returns the error in the module log, so staff can reconcile the rest from the service page. Validate the target plan before payment; the preflight refuses a region change and blocks a backup/private-IP loss that was not acknowledged.

## Service pages

### Staff page

A Linode instance card (status, region, plan, image, public and private IPs, created, Cloud Manager link) plus boot/shutdown/reboot/snapshot and status-refresh buttons in Module Actions.

### Client page

PNLCS's own panel design (`sv-*` classes, like the Panelica hosting page):

- **Overview**: the **Server** card (hostname, instance id, username, region, image, specs, transfer allowance, created date, and power/refresh actions plus a direct **Reset root password** shortcut) sits beside **Usage & billing** (transfer used/left, allowance bar with an 80/90/100% warning, the plan's allowances), followed by **Plan & add-ons** and the 24-hour **Resource activity** graphs. PNLCS's own Monthly transfer metric and stat tiles are folded into a summary row below and rewritten from the same live byte reading; transfer is formatted once across KB, MB, GB and TB.
- **Sub-pages**: each section is its own page via `?vps_section=...` on the same service page, with a back link: **Overview**, **Web console** (root SSH through phpseclib3, commands run one at a time with working-directory persistence, no interactive full-screen programs; the server's SSH host key is checked before the root credential is sent — when a saved pin exists it must match, when an expected fingerprint is configured the key must match one of them, and on first use with neither the console shows the server's SHA-256 fingerprint and a single confirm button, pinning the key only after the customer confirms the same key again; a reinstall or restore clears the pin so the flow runs again), **Access & DNS** (one address table with a copy button, prefix/mask and gateway per address, and grouped per-IP reverse DNS), **Snapshots & Backups** (every backup on file - automatic and manual - with a picker to restore any available one; a snapshot in progress freezes the card's actions), **Recent activity** (with an empty state; refreshed hourly by the poll and right after a power, snapshot, restore or resize action) and **Settings** (hostname, root password, rescue mode, **Reset saved SSH host key** (typed hostname confirmation; the next console connection asks for confirmation again) and reinstall with one card per OS family, its real distro logo and an inline version dropdown, newest version first; only the chosen card's select is enabled, and without JavaScript the installed image's family stays selectable).
- A root password reset on a running server shuts it down, waits a bounded few seconds until the provider reports it offline, changes the password, then restarts it unless the customer unticked the restart box. If the shutdown is slower, the request says so and retrying finishes the job: the reboot intent is kept on the service, so a retry that finds the instance already offline still starts it. A server that was already off stays off.
- The Upgrade / Downgrade page keeps **Backups** and **Private IPv4** but hides **Region** and **Operating system** in both the current-plan and destination-plan forms; the hidden fields still submit their existing values so the platform does not treat them as removed. OS changes stay under Reinstall. A region that no longer matches the instance is refused rather than silently applied, and a drifted OS selection is corrected to what the instance actually runs.
- A plan or option change that would cancel Backups or release the Private IPv4 is blocked until the customer ticks the data-loss acknowledgement on the same form: Linode permanently deletes every backup when backups are cancelled. The acknowledgement is kept on the service so the change that is applied after payment still has it. The admin service edit form gets the same acknowledgement checkbox (`AdminAreaFooterOutput` on `GET admin/services/*`, only for active or suspended Linode services with an active server and product), so a lossy admin plan change can be acknowledged instead of being blocked; a direct admin or API change without the acknowledgement is still refused before any provider call.
- The cards use themed icon chips, with 22px spacing between stacked cards.
- The server record's hostname and address are hidden via `servicePageHides()` - they are the Linode API endpoint, `api.linode.com`, not the customer's machine. The instance's own details are shown instead.
- There is no "Open in Linode" link for customers: Cloud Manager belongs to the operator's Linode account, not theirs.
- A stale recorded status (for example "provisioning" long after the instance is up) hides status-dependent buttons; **Refresh status** re-reads the instance and stores what Linode reports.
- On activation the customer receives a **`Your {brand} server is ready!`** email with the IP addresses, plan, region, image and a link to the service page - PNLCS's own welcome mail cannot carry these (it prints the API host as the panel URL). Neither the ready nor the reinstall email (`Your {brand} server was reinstalled`) contains the root password: it is stored encrypted on the service and can be replaced from the service page's **Reset root password** form, so a retained or forwarded mailbox never holds it.

## Tests

From inside a PNLCS install:

```bash
cd modules/Servers/Linode
../../../vendor/bin/phpunit -c phpunit.xml
```

The suite covers `LinodeModuleTest`, `LinodeShellTest`, `LinodeLossGuardTest` and `LinodeTransferBillingTest` (271 test methods, including the host-key confirmation and expected-fingerprint flow, the package-change marker and retry, transfer corroboration/re-baseline/legacy-rate recovery, and the store-specs warm); PNLCS 1.40.0 is supported alongside 1.36-1.39, including products priced by their options, the admin dark theme and the unthrottled core usage route the module now throttles. `phpunit.xml` bootstraps the PNLCS install's `vendor/autoload.php`, sets `APP_ENV=testing`, and every HTTP and SSH call is faked, so no API token is needed. The default configuration uses in-memory SQLite; on PNLCS 1.38, whose core migrations contain MySQL-only SQL, point `DB_CONNECTION=mysql` at a disposable test database instead (see `test-suite.md`).

## Version and changelog

**1.0.3** (2026-12-26)

- PNLCS 1.40.0 compatibility: a product priced by its options keeps the core store card's **from** price instead of having it rewritten to `$0.00` (the store card's base stays null, guarded with `method_exists` so PNLCS 1.36-1.39 keep working), and the product card warnings (catalog error and "PNLCS's built-in overage is also enabled") use the core `alert alert-warning` classes so the admin dark theme remaps their text and background together.
- Security: a staff **Retry pending plan change** runs only the stored marker consent (`backups_intent` / `private_ip_intent`) — the live service options are no longer passed to the apply steps, so a retry cannot enable or disable Backups or the Private IPv4 address against what the customer acknowledged. Every customer- and staff-facing action — suspend, unsuspend, terminate, password reset, plan change, refresh, rename, password, rdns, rescue, snapshot, restore, rebuild, power, re-baseline, retry — and the live usage snapshot check `instanceId()` before `getServer()`, and an unprovisioned service lists no customer actions and is never bound to a server (only `create()`, the provisioning path itself, picks a server), so no request can bind a Linode server outside provisioning's placement and capacity checks.
- Security: the live usage path wraps its three provider reads in a non-blocking cache lock (concurrent requests get the last snapshot), negatively caches an all-failed read for 15 seconds, and the core `client.services.usage` route — unthrottled in PNLCS — is given `throttle:30,1` by the module.
- Security: on the configure page the root-password question is removed from repopulated old input by a view creator registered on the core custom-fields partial — its `old()` call runs while the page's content section is captured, before the layout's head hook could clean the session — so a validation redirect never renders the password in clear text; the head hook cleans the session as a second layer and a standalone script masks the field independently of the checkout wizard. The field keeps core's text type because PNLCS has no password custom-field type. The reinstall form says a blank password is generated and saved on the service (reset from the service page), matching the reinstall email, which never contains it.
- Docs and tests: the suite is documented at 271 test methods, with PNLCS 1.40.0 supported alongside 1.36-1.39.

**1.0.2**

- Data-loss preflight: a plan or option change that would cancel Backups (Linode then deletes every backup and snapshot) or release the Private IPv4 address now goes through PNLCS's `packageChangeProblems()` seam. It is blocked until the customer ticks the acknowledgement the module adds to the upgrade page, and the admin service edit form gets the same checkbox (`AdminAreaFooterOutput` on `GET admin/services/*`, only active or suspended Linode services); the acknowledgement is kept on the service so the apply request after payment still honours it. `changePackage()` and direct API changes without the acknowledgement still fail closed. The `Upgrade::creating` guard refuses a same-product option loss before the upgrade row or invoice is inserted, and `Upgrade::created` binds the acknowledgement to the accepted upgrade (product or configoptions) as a per-upgrade bound entry on the service; bound entries never overwrite pending consent. Per-option acknowledgements accept only `1`/true; `false`, `no` and nested arrays are rejected, and stored consents require matching target IDs and strict boolean flags.
- Plan changes fail fast when the live instance read fails, refuse a region that drifted from the instance, correct a drifted recorded image, and persist each provider change as it happens so a later refusal cannot lose it.
- Root password reset keeps the reboot intent across a timed-out shutdown: a retry that finds the instance offline still starts it, and the recorded status is reconciled instead of staying `shutting_down`. The wait stays bounded (seconds, not minutes).
- Transfer overage tracks integer bytes and per-rate pending buckets, settles the old remainder on a confirmed drop, and uses UTC observation-month evidence plus two lower readings (not the calendar alone) to distinguish a genuine monthly reset from same-month recovery. A confirmed rollover bills the new period from zero including usage below the old high-water; same-month and ambiguous pre-boundary/legacy drops keep the old floor. This is a heuristic: ambiguous cases can underbill and stale or recovering provider readings across a boundary can overbill, so reconcile against Linode's billable GB.
- Web console: the SSH host key is pinned on first use and checked before login. RSA `ssh-rsa`/`rsa-sha2-256`/`rsa-sha2-512` variants of one key compare equal, and a reinstall or restore clears the pin for the new host key.
- Ready and reinstall emails no longer contain the root password (the ready email also no longer reads the removed `root_credential`); they point at the service page's password reset.
- The hourly usage work runs under a cache lock and is only marked complete after it succeeds; a short live-snapshot cache coalesces page-view bursts. A `Retry-After` is returned instead of retried inside the request (no sleep holds a PHP worker), unexpected client exceptions are logged by class and replaced with a stable message, and the public store catalogue takes a non-blocking lock with last-good specs instead of a stampede.
- Docs and tests: install now documents `php artisan migrate --force`, the test count and commands are current, and the suite covers fractional transfer repeats, a month boundary, confirmed resets, rate changes, consent, SSH pin canonicalization and shutdown retries.
- Web console: first use is no longer silently trusted. A connection that has no saved pin and no configured expected fingerprint pauses for explicit confirmation: the console shows the server's SSH host-key fingerprint (SHA-256) and a single confirm button, and the observed key is pinned only after the customer confirms and the re-observed key still matches the cached one (10-minute, service-scoped); a key that changed in between is refused and the cache cleared. A new per-server **Expected SSH host-key fingerprints** setting accepts space-separated `SHA256:...` values: a key whose fingerprint matches is pinned automatically and any other key is refused before login. A new **Reset saved SSH host key** action (customer Settings and staff page, typed hostname confirmation) clears the pin; the next connection re-runs the confirmation flow. Provisioning-time or out-of-band trust is still required for full closure: a pin is only as good as the first connection it was confirmed against, and an attacker positioned before the first connection can still present the key being confirmed.
- Plan changes now leave a pending marker (`linode_package_change_pending`) with the target type, backups/private-IP intent, image target and the steps completed so far; it is written before the first provider mutation, updated after each successful step, cleared on success, and kept with a critical log and a module-log entry when a step fails. When an `Upgrade` for the service transitions to completed while the marker still exists, a staff-visible module-log alert and a warning are written (never a provider change). A staff **Retry pending plan change** action (typed hostname confirmation) re-runs the remaining steps from the marker; the per-step logic already no-ops when the provider state matches, so it is idempotent, and it refuses when no marker exists.
- Transfer overage: when the ledger infers a confirmed monthly reset, the provider's billable GB reading is cross-checked — a billable drop supports the reset, a disagreement logs a warning and a module-log flag without changing what is billed. A new staff **Re-baseline transfer** action (typed hostname confirmation) takes a fresh provider read and reanchors the ledger to it. When a legacy GB ledger has no stored rate, the rate is recovered from past transfer-overage charge descriptions (`@ $<number>/GB`) when every matching row agrees; mixed or disagreeing descriptions keep the current-rate fallback with a warning.
- The hourly bookkeeping now also warms the storefront plan catalogue (`StorePlans::warm()`): it skips while the store specs cache is fresh, reuses the same bounded fetch and non-blocking lock as the storefront, and never fails the hourly run; after a warm, a storefront catalogue page performs no HTTP request.

**1.0.1**

- Rescue mode: a banner across every customer tab with **Reboot to normal system**, an explanation in place of the web console, and rescue emails that point customers to connect from their own computer with an SSH client such as Termius (https://termius.com/, recommended) or PuTTY as root with their root password. Legacy rescue boots are recognised from the module log and the flag is saved on first read; a normal reboot, shutdown, rebuild, restore, suspend or unsuspend clears it.
- Customer service page: tabbed sections (Overview, Web console, Access & DNS, Snapshots & Backups, Recent activity, Settings) with a cloud-console overview dashboard, instance facts grid and quick actions, compact underline tabs and buttons, a live Monthly transfer strip, and Next Due Date / Renew now and Auto Renew in the service hero; duplicate core resource counter tiles are hidden.
- Settings and upgrades: root-password reset on a running server shuts down, waits until offline, resets and restarts unless the customer opts out; Upgrade / Downgrade keeps Backups and Private IPv4 while hiding Region and Operating system; Backups/Private IPv4 changes apply when a package or option changes; a module migration widens `upgrades.original_value` and `new_value` to TEXT so multi-option upgrades do not hit a truncation error.
- Checkout: three-step VPS order flow (Configure, Details, Review) that preserves choices and falls back to the standard form without JavaScript. The configure page replaces the Region dropdown with an interactive world map picker (clickable markers, clustered metros, accent-insensitive search, keyboard navigation, zoom/pan) driving the native select, with Backups and Private IPv4 as option tiles below it; OS cards carry per-family logos and version dropdowns; the store displays configured package specs; VPS products skip domain purchasing and mask root password input.
- Product and order form: per-plan region restrictions (with **Select all available** and unavailable regions disabled), OS allowlists, Hosting/whitelabel toggles, inbound speed in Gbps, Store URL editing, and customer-facing region/OS/backups/private IPv4 controls plus hostname, root password, SSH keys and cloud-init questions applied at build time.
- Hardening and polish: hide Linode region codes from customer UI, show cluster marker counts as location counts, keep the visually hidden `.linode-os-original` select clipped with `!important` dimensions so theme styles cannot cause horizontal overflow, and reflow product settings on narrow screens.

**1.0.0**

- Initial 1.0.0 release: Linode (Akamai) server module on the PNLCS module platform — create, suspend, unsuspend, terminate, resize, password reset, power control, snapshots/restore/reinstall, reverse DNS and recent activity.
- Live catalog drop-downs, whitelabel customer card and emails, idempotent provisioning with retry classification, and encrypted API token storage.
- Usage tiles for CPU, network in/out, Disk I/O and Swap I/O (blocks/min) and monthly transfer, with transfer-overage billing.
- Checkout order form integration: region and OS configurable options as OS cards, hostname/root password/SSH keys/cloud-init questions, backups and private IPv4 controls, and Store URL editing.
