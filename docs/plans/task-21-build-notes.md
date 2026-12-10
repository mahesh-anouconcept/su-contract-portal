# Task 21 build notes: Integration settings

## What is built

- **Table `integration_settings`** (global, audited): `key`, `value` (plain options and the public Stripe key), `secret` (encrypted by the model cast), `secret_set`, `secret_version`. Audit rows leave `secret` out and carry `secret_set` and `secret_version`.
- **`App\Settings\Integrations`** (reader, scoped per request or job): saved value first, else `config('services.…')`. Config is never memoised. A secret that cannot be decrypted counts as not set (logged).
- **`App\Settings\ManageIntegrations`** (the only writer): re-reads the signed-in super admin, checks the super admin role, validates, then needs a fresh one-time code (StepUp action `save-integrations:<group>` or `clear-integrations:<group>`). One transaction.
- **`IntegrationsPage`** (staff panel, `/admin/integrations`). Only an active super admin with MFA (`PanelAccess::isActiveSuperAdmin`). There is no permission to grant, so no other role can ever hold it.
- **Readers switched:** `PaymentsServiceProvider` (scoped, lazy client), `StripeWebhookController`, `OrderConfirmationPage`.
- **Lead's additions:** the client refuses a non-test key outside production (from the database or `.env`); `StripeEventProcessor` ignores events whose `livemode` differs from the configured mode.

## Shared files touched

`config/services.php` (adds `shipstation`), `config/filament-shield.php` (page excluded), `app/Lunar/LunarPanelServiceProvider.php` (page registered), `app/Lunar/Http/StaffPanelAccess.php` (route allowed), `app/Payments/PaymentsServiceProvider.php`, `.env.example` (comments), `tests/Pest.php` and `tests/Support/FakeStripe.php` (balance route, `livemode` parameter).

## Open items

- ShipStation fields are stored only. Task 16 wires them. `SHIPSTATION_WEBHOOK_TOKEN` stays in `.env`.
- If `APP_KEY` changes, saved secrets cannot be read. Save them again.
- `stripe.mode` falls back to the mode of the key in use when nothing is saved.
- A wrong code costs the super admin a 30-second wait, because a code works once.
- Set `STRIPE_*` values in `.env` only as a fallback. Production should save them here.
