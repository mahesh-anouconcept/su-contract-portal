# Package review: ready-made modules for the remaining work (10 December 2026)

The owner asked: are there good, reliable modules that fit, so we don't build what already exists? **Nothing here is installed.** Each package needs the owner's approval first (AGENTS.md rule 7).

**How this was checked:** the facts come straight from Packagist (downloads, latest release, licence, abandoned flag, supported Laravel and Filament versions). Names that don't exist come back as "not found", so no package name is guessed.

**What "reliable" means here:**
- free (MIT);
- widely used: hundreds of thousands or millions of downloads a month;
- released in the last few months;
- supports our versions: Laravel 13, Filament 4 and Lunar 1.5.

## Recommended: reliable and a good fit

| Area (task) | Package | Downloads a month | Latest release | Licence | Fit |
| --- | --- | --- | --- | --- | --- |
| Card payments (14) | `lunarphp/stripe` 1.5.0 | 13,600 | Aug 2026 (matches our Lunar 1.5) | MIT | Lunar's own Stripe add-on: payment intents and refunds wired into Lunar orders. Small but official, from the same team as Lunar. We keep our webhook idempotency and refund-request rules on top. |
| Stripe API underneath (14) | `stripe/stripe-php` | 11.7 million | Dec 2026 | MIT | Stripe's official library. It comes with the add-on above. |
| Order states (12B) | `spatie/laravel-model-states` | 800,000 | Nov 2026 | MIT | The package the approved design names: allowed transitions, one class per state. It's reliable, so it beats our own transition table. |
| Invoice and receipt PDFs (15) | `barryvdh/laravel-dompdf` | 10.3 million | Feb 2026 | MIT | Pure PHP, so it works on cPanel. (`spatie/laravel-pdf` is also good, but it needs a headless Chrome, which cPanel usually can't run.) |
| Backups (20) | `spatie/laravel-backup` | 2.4 million | Dec 2026 | MIT | Database and file backups, run from cron, with alert emails. |
| Health checks and alerts (20) | `spatie/laravel-health` | 1.5 million | Nov 2026 | MIT | "Did cron run", queue backlog, disk space; emails the super admin. |
| Exports to Excel or CSV (11B) | `pxlrbt/filament-excel` (uses `maatwebsite/excel`, 8.6 million a month) | 364,000 | Nov 2026 | MIT | Export buttons on Filament tables. Filament 4 also has built-in CSV export, which we try first. |
| Read-only impersonation (11A) | `stechstudio/filament-impersonate` | 612,000 | Nov 2026 | MIT | In the approved design. Filament 4 and 5. The design limits it to read-only use. |
| Activity log viewer (11B) | `tapp/filament-auditing` | 99,000 | Aug 2026 | MIT | Shows our existing owen-it audit rows in Filament. Smaller, but it only displays data we already write. |
| Xero export (15) | `calcinai/xero-php` | 230,000 | Jan 2026 | MIT | The widely used Xero API library. |

## Not recommended: build a small piece ourselves on reliable foundations

| Area | What exists | Why not | What we use instead |
| --- | --- | --- | --- |
| Approval chains (12B) | `ringlesoft/laravel-process-approval` (1,500 a month); `eightynine/filament-approvals` (Filament 3 only, last release Oct 2025) | Too little use. One doesn't support Filament 4. Neither handles our "client admin first, then Southern Uniforms" chain with refunds and releases on rejection. | A small approvals table and service (12B plan) on Laravel and the order-state package above. |
| ShipStation (16) | `campo/laravel-shipstation` (13,600 a month, last release Nov 2025, single maintainer) | Modest use and slowing releases. ShipStation's API is a plain REST API. | Laravel's own HTTP client, plus verified ShipStation webhooks. |
| Australia Post (16) | Only tiny or abandoned packages (`fontis/auspost-api-php` is abandoned) | Not reliable | Tracking comes back through ShipStation, which connects eParcel (approved design). No separate Australia Post package is needed. |
| Allowance ledger (12A) | No reliable package does item allowances with reserve and release | This is our contract engine | Our own add-only ledger (12A plan) |

## Already in use (all reliable)

| Package | Downloads a month |
| --- | --- |
| Lunar 1.5 | 51,000 (core). We stay on 1.5 stable; 2.0 is still beta and needs Filament 5 |
| Filament 4 | 7.2 million |
| `spatie/laravel-permission` | 11.1 million |
| Filament Shield | 800,000 |
| `owen-it/laravel-auditing` | 2.6 million |
| `spatie/laravel-medialibrary` (via Lunar) | 4 million |

## Decisions for the owner

**Owner approved on 10 December 2026** ("ok" to the recommendation): points 1 and 2 below. Each package is installed only in the task that uses it, after re-checking its Packagist page at install time.

1. **Approve these 8 packages,** each installed only in the task that uses it: `lunarphp/stripe`, `spatie/laravel-model-states`, `barryvdh/laravel-dompdf`, `spatie/laravel-backup`, `spatie/laravel-health`, `stechstudio/filament-impersonate`, `tapp/filament-auditing`, `calcinai/xero-php`. Plus `pxlrbt/filament-excel`, only if Filament's built-in export isn't enough.
2. **Agree to build only the pieces no reliable package covers:**
   - approvals;
   - the ShipStation link, using Laravel's HTTP client;
   - the allowance ledger.


## Change on 10 December 2026 (after the task 14 plan review)

**Owner approved the swap on 10 December.** `lunarphp/stripe` is **replaced by `stripe/stripe-php`** (Stripe's official library, 11.7 million downloads a month, MIT).

Checking the add-on's source showed two problems:
- its intents and its card form always charge the whole cart, which can't handle orders split between the allowance and the card;
- its webhook drops the refund events we need.

We use Stripe's library directly, with a small card form of our own.

## Changes after the back-office plan review (10 December 2026)

- **`calcinai/xero-php`: not installed.** The owner parked Xero for version 2.
- **`stechstudio/filament-impersonate`: not installed.** Switching a session can't be made safely read-only, so it is replaced by a staff Preview panel (11A revision 1).

## league/flysystem-aws-s3-v3 (approved by the owner, 10 December 2026)

- **What it does:** lets Laravel's `s3` disk copy backups to Cloudflare R2 (task 20).
- **Checked on Packagist:**
  - MIT licence
  - maintained by The PHP League
  - 355M downloads
  - latest version 3.35.3, released 2026-08-08
  - brings in `aws/aws-sdk-php`
