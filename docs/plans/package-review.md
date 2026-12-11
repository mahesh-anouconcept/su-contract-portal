# Package review record

Each entry records a package approval. A Fable review gives the approval for the owner (see rule 7 in `AGENTS.md`).

Each entry lists:

- the package name
- the version constraint
- the Packagist and GitHub URLs checked
- the date (DD/MM/YYYY)
- the verdict

## Entries

### stripe/stripe-php

| Field | Value |
| --- | --- |
| Package | `stripe/stripe-php` |
| Version constraint | `^23.1` |
| Locked version | v23.1.0 (`6694b4d8826927896c9a1e57a26a8dbffb69f732`) |
| Packagist URL | https://packagist.org/packages/stripe/stripe-php |
| GitHub URL | https://github.com/stripe/stripe-php |
| Licence | MIT |
| Date | 10/12/2026 |
| Verdict | approved by Fable for the owner |

### spatie/laravel-backup

| Field | Value |
| --- | --- |
| Package | `spatie/laravel-backup` |
| Version constraint | `^10.3` |
| Locked version | v10.3.3 (`1ab5c2211481d5f962d118d0d35c40b9abf5b3f0`) |
| Packagist URL | https://packagist.org/packages/spatie/laravel-backup |
| GitHub URL | https://github.com/spatie/laravel-backup |
| Licence | MIT |
| Date | 10/12/2026 |
| Verdict | approved by Fable for the owner (task 20) |

### spatie/laravel-health

| Field | Value |
| --- | --- |
| Package | `spatie/laravel-health` |
| Version constraint | `^1.42` |
| Locked version | 1.42.0 (`f1165bd245de6f7f141a8eab388b6224bf2a6604`) |
| Packagist URL | https://packagist.org/packages/spatie/laravel-health |
| GitHub URL | https://github.com/spatie/laravel-health |
| Licence | MIT |
| Date | 10/12/2026 |
| Verdict | approved by Fable for the owner (task 20) |

### Audit ignores (11/12/2026)

`composer audit` flagged advisories against versions that already contain the fix. The Packagist advisory feed had dropped the upper bound from each affected range, so every version matched. The lead checked each one against GitHub's own advisory data, and they are ignored by ID in `composer.json` (`config.audit.ignore`), each with its reason:

| Packagist ID | GitHub advisory | Fixed in | We run |
| --- | --- | --- | --- |
| PKSA-88pq-9bwm-q4nh | GHSA-m25c-38v7-94p8 | laravel/mcp 1.1.0 | 1.3.0 (dev only) |

The two laravel/framework entries (PKSA-4hy6-m98j-dz9f and PKSA-8qx3-n5y5-vvnd) were removed the same day, because Packagist corrected their ranges. Remove each remaining entry once the feed is corrected. Never ignore an advisory that affects an installed version.

### barryvdh/laravel-dompdf

| Field | Value |
| --- | --- |
| Package | `barryvdh/laravel-dompdf` |
| Version constraint | `^3.1.2` |
| Locked version | see `composer.lock` |
| Packagist URL | https://packagist.org/packages/barryvdh/laravel-dompdf |
| GitHub URL | https://github.com/barryvdh/laravel-dompdf |
| Licence | MIT |
| Date | 11/12/2026 |
| Verdict | approved by Fable for the owner (task 15, invoice PDFs) |
| Conditions | Remote loading off. PHP in templates off. Chroot set. No user-supplied HTML, SVG or images. Owner confirms cPanel has `ext-dom` and `mbstring` before go-live. |

### dompdf/dompdf

| Field | Value |
| --- | --- |
| Package | `dompdf/dompdf` |
| Version constraint | `^3.1.6` (explicit, so the six advisories that affect versions below 3.1.6 stay out) |
| Locked version | see `composer.lock` |
| Packagist URL | https://packagist.org/packages/dompdf/dompdf |
| GitHub URL | https://github.com/dompdf/dompdf |
| Licence | LGPL-2.1, used unmodified |
| Date | 11/12/2026 |
| Verdict | approved by Fable for the owner (task 15, invoice PDFs) |
| Conditions | The same as `barryvdh/laravel-dompdf`. |

### stechstudio/filament-impersonate (not adopted)

| Field | Value |
| --- | --- |
| Package | `stechstudio/filament-impersonate` |
| Version reviewed | v5.7.1 (MIT, requires Filament ^4\|^5) |
| Packagist URL | https://packagist.org/packages/stechstudio/filament-impersonate |
| GitHub URL | https://github.com/stechstudio/filament-impersonate |
| Date | 12/12/2026 |
| Verdict | **NOT adopted.** Reviewed by Fable for the owner (Task R, stage R7). |
| Reason | It supplies none of the required controls (fresh TOTP code, reason, 30-minute limit, audit attribution in the hash chain, forbidden-action list). It assumes one guard, and our case crosses the staff guard and the client guard. We build our own and install no package. |
