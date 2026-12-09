# Task 3: Sign-in, MFA, step-up codes, invitations

Builds on task 6A: the Lunar staff panel is registered and locked. Uses Filament 4's built-in sign-in and MFA, no Fortify. Nobody can self-register.

## Two panels, two guards
| Panel | Who | Guard / table | MFA |
| --- | --- | --- | --- |
| Lunar panel `/lunar` | Southern Uniforms staff | `staff` / `lunar_staff` | App code (TOTP) and recovery codes, **required** |
| Client panel `/portal` (new, empty for now) | Client admins and client users | `web` / `users` | App code **required** for now; task 4 can relax it for plain ordering users by role |

- **Registration** is off in both panels (no route, a 404 test).
- **Password reset:**
  - Staff get a `staff` password broker (Lunar has none) and their own reset-token table.
  - Users use Laravel's default broker.
  - Reset links expire in 60 minutes and are throttled.
- **Sign-in throttling:** Filament's built-in limit (5 attempts per minute per email and IP), proven by a test.
- **Passwords:**
  - `Password::min(12)->uncompromised()`. The breach check sends only 5 characters of the password's hash, never the password.
  - No composition rules, following NIST 800-63B.
- **Panel access stays deny by default until task 4 roles exist:**
  - Staff: only `lunar_staff.admin = true`.
  - Client panel: nobody yet.
  - Tests prove both.
- **Sessions:**
  - Production `.env.example` sets `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `same_site=lax` and HTTP-only cookies.
  - The session ID is regenerated at sign-in (Laravel default, tested).

## Invitations (both guards)
- **Table `invitations`:**
  - `invitable` (morph to `User` or `Staff`), `token_hash` (sha256, unique)
  - `expires_at` (72 hours), `used_at`, `revoked_at`, `created_by`
  - Audited (`AuditedWrites` and OwenIt), `$fillable` explicit
- **The link** is a signed route carrying a random 40-byte token. Only its hash is stored.
- **Accepting:**
  - Requires a valid signature, a known hash, not used, not revoked and not expired.
  - The person sets a password (Form Request), the invitation is marked used and they are signed in.
  - The panel then forces MFA setup before anything else (Filament's required-MFA flow).
- **Expired link:**
  - The page offers "Send me a new link".
  - The new link goes only to the email on file for that invitation. It is limited to 3 per invitee per hour, and every earlier link is revoked.
  - The response is the same whatever happens, so the page reveals nothing about whether the email exists.
- **Resend by an admin** goes through the `InvitePerson` action: revoke the old link, send a new one, audit both. The task 4 screens call it; there is no UI in task 3.
- **Used, revoked, tampered or unknown links** all get the same "this link is not valid" page.

## Step-up one-time code (serious actions)
- **`StepUp` service:**
  - `confirm($person, $code, $action)` checks the code with Filament's `AppAuthentication::verifyCode(..., shouldPreventCodeReuse: true)`, so the same code never works twice.
  - On success it stores `step_up.{action}` in the session for 5 minutes.
  - `consume($action)` returns true once and clears the entry: one code, one action.
- **Recovery codes are refused for step-up.** A serious action needs the live authenticator app.
- **Wiring:** the serious actions (restore, contract deletion, archive restore, granting restore) arrive in later tasks. Each calls `StepUp::consume()` in its own action. Task 3 delivers and tests the service.

## Audit
- `User` uses `Auditable` and `AuditedWrites`.
- These are excluded from audits: `password`, `remember_token`, `app_authentication_secret`, `app_authentication_recovery_codes`.
- Staff changes are audited through our actions (invite, accept, MFA set up or reset). Lunar's `Staff` model is not overridden.

## Tests first
- Guests are redirected to sign-in on both panels. Signed-in users without access get a 403.
- Staff without MFA are forced to set it up. With MFA they get in. A client user cannot open `/lunar`, and staff cannot open `/portal` (separate guards).
- The registration route returns 404, and the throttle locks after 5 failed attempts.
- Invitations:
  - A valid acceptance sets the password, marks the link used and forces MFA.
  - A second use, an expired link, a bad signature and an unknown token are all refused with the same page.
  - A resend revokes the old links. The 4th resend in an hour is refused.
  - The response is identical whether or not the email exists.
- Step-up:
  - A correct code works once and only for its action.
  - A reused code, a wrong code and a recovery code are all refused.
  - Confirmation expires after 5 minutes (time travel), and a different action is refused.
- Audit: user changes are recorded, and secrets never appear in an audit row.

## Paths
- `app/Filament/Client`, `app/Providers/Filament/*` (lead)
- `app/Auth`, `app/Http/Controllers/Invitation*`, `app/Http/Requests/Auth`, `app/Models/Invitation.php`, `app/Models/User.php`
- `config/auth.php` (lead), `database/migrations`, `routes/web.php` (lead)
- `resources/views/invitations`, `tests/Feature/Auth`, `.env.example`

## Not in this task
Roles and permissions (task 4), the client panel's pages, and the serious actions themselves.
