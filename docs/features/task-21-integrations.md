# Integration settings (Task 21)

Only a super admin sees this page (Settings, Integrations in the staff panel). Everyone else gets 403. A saved value wins over the server `.env` value. The `.env` values stay as the fallback.

| Button | What it does and why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- |
| Stripe settings | Saves the Stripe mode, publishable key, secret key and webhook signing secret. The super admin sets them here, not in `.env`. A field left empty keeps its stored value. A secret is write-only: the page shows "set, ends …1234" and never sends the stored value to the browser. Keys must match their format and the chosen mode. Live keys are refused unless the site runs in production. It needs a fresh one-time code. | Super admin only | Save the old value again, or use Clear Stripe. Each change is audited without the secret. | `IntegrationSettingsTest`: access, step-up, formats, mode, live refusal, encryption in the database, no secret in HTML, payload or audit. |
| ShipStation settings | Saves the ShipStation API key and secret. They are stored now; the shipping task uses them later. Same rules as Stripe. | Super admin | As above. | `IntegrationSettingsTest`. |
| Test Stripe connection | Asks Stripe for the account balance (read only) with the key in use, and says whether the account is test or live. A failure shows only the status, not the key. | Super admin | Nothing to reverse. | `IntegrationSettingsTest` (fake Stripe). |
| Clear Stripe / Clear ShipStation | Deletes the values saved here. The `.env` values, if any, apply again. It needs a fresh one-time code. | Super admin | Save the values again. | `IntegrationSettingsTest`. |

Safety rules built in:

- The Stripe client reads its key when first needed in a request or job, so a changed key applies at once.
- Outside production the Stripe client refuses any key that is not `sk_test_` or `rk_test_`, whether it comes from the database or from `.env`.
- The webhook ignores (records as `ignored:livemode_mismatch`) any event whose `livemode` differs from the configured mode.
