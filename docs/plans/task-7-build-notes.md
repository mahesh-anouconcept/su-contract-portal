# Task 7 build notes

Built against `docs/plans/task-7-contract-branding.md` (on `claude/contract-branding`), narrowed to the panel theme and the staff screen.

## Built

- Migration: `contracts` gets `brand_name`, `brand_primary`, `brand_accent`, `brand_logo_path`, `help_name`, `help_email`, `help_phone`. Database checks refuse a colour that is not `#RRGGBB` and a logo path that is not `brand/<40 hex>.png`.
- `App\Branding\ContractBrand`: the read side. Re-checks every value on read and falls back to the Southern Uniforms brand.
- `App\Branding\ContractBranding`: the write side. Checks the permission, colours (strict `#RRGGBB`, white-text contrast of at least 4.5:1) and the logo (real content type, 1 MB, 2000 by 2000 pixels, SVG refused, decoded and re-encoded as a PNG under a random name on the private `local` disk). The old logo file is kept.
- `App\Branding\ClientTheme`: registers the brand colours for the request. `ClientPanelAccess` calls it after the contract context is set (the panel boots before the session starts, so colours cannot come from a panel closure).
- Client panel: brand name and logo closures, a footer with the help contact and "Supplied by Southern Uniforms", and `GET /brand/logo`.
- Staff page `ContractBrandPage` (Contracts group) with permissions `ViewAny:ContractBranding` and `Update:ContractBranding`.

## Shared files touched (lead to confirm)

- `routes/web.php`: the `/brand/logo` route.
- `app/Lunar/Http/StaffPanelAccess.php`: the new page's route name is reachable with MFA.
- `app/Lunar/LunarPanelServiceProvider.php`: page registered.
- `app/Providers/Filament/ClientPanelProvider.php`, `app/Http/Middleware/ClientPanelAccess.php`, `app/Auth/StaffPermissions.php`.

## Deviations from the plan (left for follow-up)

- **Branded sign-in page** (`/c/{entry_key}/login`, signed links, rotatable entry key, signed logo endpoint) is not built. Sign-in and invitation pages use the Southern Uniforms brand. It needs a guest brand lookup kept apart from the contract context; it is the biggest remaining piece of the plan.
- **Emails and order PDFs** do not carry the logo yet.
- **Required in Task 17 (emails):** `config/emails.php` has a placeholder brand. Task 17 must read the contract's brand through `ContractBrand::for($contract)` (name, `primary`, and `logoContents()` for `$message->embed()`), not from static config. Colours from `ContractBrand` are already validated, so they are safe in email styles.
- The 4-million-pixel cap equals the 2000 by 2000 side limit, so one check covers both.
- The primary colour's contrast is checked on the exact colour; Filament derives its other shades from it.
- Accent colour is registered as Filament's `info` colour (highlights only).
- Custom domains and per-client fonts stay out (as in the plan).
