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

## Revision 1 (Codex plan review: CHANGES, 8 points, all accepted)
1. **Panel access.** Lunar's `Staff::canAccessPanel()` returns true, so we don't rely on it. A `StaffPanelAccess` middleware on every Lunar panel request, Livewire updates included, requires the `staff` guard and `admin = true`. Task 6A's resource lock stays until task 4.
2. **No auto sign-in after accepting.**
   - Acceptance only works for a **pending** account (`activated_at` null). It sets the password and activation, then redirects to the normal sign-in on that guard.
   - Sign-in then runs Filament's MFA challenge, or forced setup.
   - The client panel stays closed to everyone until task 4, so its MFA setup is tested then. The staff flow is fully tested now.
3. **Invitation lifecycle.**
   - Invitations are issued only through `InvitePerson`, which checks that the caller may invite on that guard and contract. Until task 4, only code and tests can call it, plus `php artisan staff:invite-first-admin` for the very first staff admin (console only, refuses if any staff exist).
   - Issue, resend, accept and revoke run in a transaction that locks the invitee row first, so concurrent requests are processed one after another.
   - A **partial unique index** allows only one active invitation per invitee (`used_at` and `revoked_at` null).
   - Password reset is refused for pending accounts, with the same generic response.
4. **Self-service resend is kept, because the owner asked for it, but narrowed.**
   - It only works from the invitee's **current** link, the one active row, after that link has expired. An old or revoked link gets the generic "not valid" page and can never revoke a newer one.
   - The tokens are 40 random bytes and cannot be guessed. Telling the holder of a real link that it expired reveals nothing they don't already have.
   - Limited to 3 per invitee per hour. The new link goes only to the email on file.
5. **Step-up is bound and atomic.**
   - The grant key is session ID + guard + principal ID + action + target ID, stored in the cache.
   - `consume()` takes it under a cache lock and deletes it, so it works exactly once, even with concurrent requests.
   - The action re-checks its own policy after consuming.
   - Attempts are throttled to 5 per minute per principal.
6. **TOTP verification.**
   - `verifyCode()` is given the authenticated principal's enrolled secret explicitly, never Filament's "current user".
   - Replay protection needs a shared cache that supports locks: `CACHE_STORE=database`, which provides the `cache_locks` table on cPanel. A test asserts the store supports locks.
7. **Account throttling.** A custom sign-in page adds a limit per guard and email address (normalised to lower case): 10 failures per 15 minutes, on top of Filament's per-IP limit. A test proves the lock holds across different IP addresses.
8. **No user enumeration on password reset.** Custom request pages for both brokers return the same message for known, unknown, pending and ineligible accounts. Tested for both guards.

## Revision 2 (Codex plan review round 2: 8 of 8 addressed, 3 new points, all accepted)
1. **Invitations are split by owner, so client invitations are contract-scoped.**
   - `staff_invitations` covers Southern Uniforms staff only. It is global and audited with a null `contract_id`.
   - `user_invitations` has `contract_id` NOT NULL with a foreign key and uses `BelongsToContract`. A composite foreign key `(contract_id, user_id)` links it to the user's membership in that contract. Memberships arrive in task 4; until then the user link is the only one.
   - **Guest acceptance and resend:**
     - The signed URL carries `contract` and `token` as route parameters, and the signature covers both.
     - Middleware checks the signature first, then loads the contract (refusing if it is missing or Archived) and sets `ContractContext`.
     - Only then does it look up the invitation by token hash, inside the scope. A token from another contract behaves as unknown.
     - The context is cleared at the end of the request.
   - Two-contract tests: contract A's link can't be used with contract B in the URL (the signature fails), and a forged URL is refused.
2. **Staff credential writes are audited.**
   - We register our own subclasses of Filament's `ResetPassword` page and of the app-authentication recovery-code flow on the staff panel. Each wraps the vendor write in `DB::transaction` and writes an audit row through OwenIt's `Audit` model, with event `password_reset` or `recovery_code_used` and **no secret values**, in the same transaction.
   - Users get the same treatment, through `User`'s auditing with secrets excluded.
   - Tests: each path writes exactly one secret-free audit row, and a forced audit failure rolls back the credential change.
3. **First-admin recovery.** `php artisan staff:invite-first-admin` has two modes:
   - With no staff at all, it creates the pending first admin and its invitation.
   - With exactly one pending, never-activated admin and no active staff, `--reissue` revokes that admin's invitation and issues a new one.
   - In every other state it refuses. It runs in the console only, every run is audited (with the actor recorded as `console`), and it prints the link only to the terminal.

## Revision 3 (Codex round 3)
- **Client invitations move to task 4,** together with the contract membership that proves an invitee belongs to the contract. Task 3 builds only `staff_invitations` and the staff accept, resend and first-admin flows. Revision 2 point 1 becomes the design that task 4 implements.
- Task 3 still delivers the client panel shell, which stays closed to everyone. It also delivers the `web` password broker with its no-enumeration request page and the `User` auditing.

## Build notes
Where the build differs from, or adds to, the plan above:
1. **Staff panel lock.** `DenyLunarPanelAccess` is replaced by `StaffPanelAccess` (persistent, so Livewire updates are covered). It admits only activated staff admins on the `staff` guard. Before MFA is enrolled, only the MFA setup page and sign-out are reachable. With MFA, only the dashboard and the panel's own auth routes are reachable, and the dashboard is emptied through a Lunar extension (`LockedDashboard`), because its widgets read every order. Every resource stays at 403 until task 4. `RESERVED_ABILITIES` is unchanged.
2. **Entry-point guard.** A small `UsePanelGuard` middleware selects the panel's guard at the start of each panel request. So the audit actor is the panel's person (`EntryPointUserResolver`), and Laravel's `AuthenticateSession` ends staff sessions after a staff password change (it previously checked only the `web` guard). `bootstrap/app.php` sends signed-out users back to that panel's sign-in.
3. **No "remember me"** on either sign-in page: a long-lived cookie would skip both the password and the code. Not in the plan; added as a secure default.
4. **Step-up signature** is `confirm($guard, $action, $target, $code)` and `consume($guard, $action, $target)`. The principal is always the person signed in on that guard, so a caller cannot pass someone else.
5. **The invitation service** is `App\Auth\StaffInvitations` (staff only, per Revision 3); task 4 adds the client side. Links are signed without an expiry in the signature, and expiry is checked in the database, so an expired current link can still offer "Send me a new link". A resend request from a link that has not expired gets the "not valid" page. Every bad link returns 404 with the same page.
6. **Refused first-admin runs write no audit row.** Nothing changes, and an audit row needs a record to attach to. Every run that changes something is audited with `url = console` and no user.
7. **Client user credential changes** are audited through `User`'s own OwenIt row, marking each changed credential as `[changed]`, rather than a separate `password_reset` event. Staff use explicit `StaffAudit` rows (`password_reset`, `recovery_code_used`, `app_authentication_enabled` or `_disabled`, `recovery_codes_replaced`, `staff_activated`, `created`).
8. **Lunar's own activity log** recorded every changed `Staff` attribute, including the password hash and the decrypted MFA secret. Credentials are now excluded (`Staff::addActivitylogExcept`), with a test.
9. **Account throttle test across addresses.** Livewire's test requests always come from 127.0.0.1. The test therefore clears Filament's per-address counter before each attempt, which is what a fresh address would see, and proves the account lock still holds.

### Interim review fixes (round 1)
10. **Global search is off** on the staff panel. It searched every resource that a stored permission allowed, from the allowed dashboard, past the route lock. The allowed pages now render only flash notifications, the sidebar (menu labels), the user menu and the page itself; a test checks the rendered components. Database notifications are off.
11. **Invitation pages use the staff guard** (`panel:lunar` and `UsePanelGuard` on their routes), so these guest flows record no audit actor even when a client is signed in on the browser. `staff_activated` rows name the same actor (normally nobody).
12. **`auth.timebox_duration` is 1 second**, so a failed sign-in or a reset request takes the same time whether or not the account exists, is eligible, or receives an email. The suite is slower as a result (about 70 s).
13. **No unaudited credential writes at sign-in or sign-out.** Accepting an invitation and resetting a password leave `remember_token` null (remember-me is off), so `SessionGuard::logout` has nothing to rotate. `hashing.rehash_on_login` is off (new `config/hashing.php`), because a rehash would write the staff password outside the audited writes. To raise the work factor later, ask people to reset their passwords.
14. **The client panel's auth middleware is marked persistent.** Filament already registers its `Authenticate` as Livewire-persistent for every panel, so this changes nothing at runtime; it makes the intent explicit.
15. **Invitation and resend emails are sent inside the transaction**, with `notifyNow`. If the mail fails, the revocation and the new link roll back, and the old link still works.
16. **Reset links are sent with `notifyNow`.** Filament's reset notification is queued by default, which would put the token in the `jobs` table.
17. **Invitation pages are styled** with the staff panel's compiled Filament CSS, colours, font and logo, and Filament's sign-in card markup, without Livewire. So every bad link still gets byte-identical HTML.
18. **Brand:** both panels are "Southern Uniforms", with the logo (3rem high), the favicon and primary `#242256`.
19. **Readable URLs** (owner decision): the staff panel is at `/admin` (panel id and route names stay `lunar`). The client portal is at the site root (`/login`, `/password-reset/request`), replacing the welcome page. Invitations are at `/admin/invitation/{token}`. No route URL contains "lunar"; only the static stylesheet that Lunar publishes keeps its vendor folder name (`/css/lunarphp/...`).
20. **`phpunit.xml` sets `memory_limit` to 512M.** The suite already peaked at 127M of PHP's default 128M before this round.
