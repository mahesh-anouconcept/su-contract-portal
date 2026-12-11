# OWASP hardening, part A (Task S2a)

This task fixes the 11 findings of the OWASP audit of 11/12/2026 (ASVS 4.0.3 Level 2, Top 10 2021) that need no new design. S2b (Stripe test and live keys) and S2c (AES-256-GCM and Argon2id) follow in their own pull requests. The plan is `docs/plans/task-s2-security-hardening.md`.

## Rules and screens

| Rule or behaviour | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Security headers | Every response carries `X-Frame-Options: DENY`, an enforced `Content-Security-Policy: frame-ancestors 'none'`, `nosniff`, a Referrer-Policy and a Permissions-Policy. Production adds HSTS for one year. Signed-in pages add `Cache-Control: no-store` | Stops framing, MIME sniffing and caching of private pages | Automatic | Remove `SecurityHeaders` from `bootstrap/app.php` | `SecurityHeadersTest` (one test per header) |
| Content policy, Report-Only | The full policy (`default-src 'self'`, a nonce for scripts, `'unsafe-eval'` for Alpine, Stripe hosts, no objects, own base and form targets) is sent as Report-Only. Browsers post violations to `/csp-report`. **Enforcement date: before 01/01/2027** (see TASKS.md) | Filament, Livewire and Alpine still need a review of their inline code before the policy can block | Automatic | Delete the Report-Only header line | `SecurityHeadersTest` |
| `/csp-report` | Accepts violation reports with no session or CSRF token, limits them to 20 a minute and 8 KB, logs only short strings with query strings removed and answers 204 | Browsers cannot sign reports, so the endpoint must be open and must not be abusable | Anyone (browsers) | Remove the route | `CspReportTest` |
| HTTPS redirect | `public/.htaccess` sends plain HTTP to `https://{server name}`. On cPanel the server name can come from the client's Host header, so this is not a pinned host. The app itself refuses other hosts (`trustHosts` in `bootstrap/app.php`, based on the APP_URL host) | No sign-in over plain HTTP | Automatic | Remove the rules | `SecurityHeadersTest` |
| Host pinning | Outside local and testing, a request whose Host is not the APP_URL host gets 400. Every generated link uses the APP_URL host (`CanonicalUrl`). Proxies are not trusted. There is one canonical host: contract sign-in pages are paths | A forged Host header cannot put a reset or invitation link on another domain | Automatic | Remove `trustHosts` and `CanonicalUrl::apply()` | `HostTest` |
| Session limits | 30 minutes idle (`SESSION_LIFETIME`) and 12 hours in all (`SESSION_ABSOLUTE_LIFETIME`) on both panels, Livewire updates included. Remember-me stays off | A stolen or forgotten session stops working | Automatic | Raise the two settings | `SessionLimitsTest` |
| Cookie defaults | The session is encrypted and Secure by default. The cookie name gets the `__Host-` prefix when the cookie is Secure, has path `/` and no domain | A cookie cannot be set from a sibling host or sent over HTTP | Automatic | Set `SESSION_ENCRYPT`, `SESSION_SECURE_COOKIE` or `SESSION_COOKIE` | `SessionLimitsTest` |
| Security events in the audit log | Failed sign-ins, wrong one-time codes, account lockouts (10 failures in 15 minutes) and logouts (including expired sessions) each write an audit row: event, guard, address, browser and a keyed hash of the email. No plain email, password or code. The rows carry no contract, so only the super admin sees them | You can see attacks and who signed out | Super admin reads them in the activity log | Append-only: not reversible | `SecurityEventsTest` |
| Refused requests are logged | A 403 or failed policy check writes a `Access refused` log line with the route name, never the address | Probing shows up in the log | Automatic | Remove the render callback in `bootstrap/app.php` | `SecurityEventsTest` |
| Alerts to the super admins | `SecurityAlerts::raise()` queues an encrypted email to every active super admin, at most once per key every 15 minutes, with a count of held-back repeats. Used for payment alerts (`MailPaymentAlerts`), account lockouts and a missing Stripe webhook secret. Lines never hold secrets | Staff hear about money and attack problems without reading logs | Super admins | Unbind `MailPaymentAlerts` | `SecurityAlertsTest`, `SecurityEventsTest` |
| Sign-in details changed email | When a person's password, email address or authenticator app changes, they get an email naming what changed (the old address for an email change). Never the new value. Quiet for an invitation setting the first password and for removed people | A person learns at once about a takeover | Automatic | Remove the model listeners in `SecurityListeners` | `HardeningTest` |
| Client panel strict authorization | A client page or resource whose model has no policy is denied | Deny by default (ASVS 4.1.5) | Automatic | Remove `strictAuthorization()` | `HardeningTest` |
| Password length cap | A password over 72 bytes is refused while bcrypt is in use. The 12-character minimum and the breach check stay | Bcrypt ignores bytes past 72 | Automatic | Goes with S2c (Argon2id) | `HardeningTest` |
| Webhook throttle | `POST /stripe/webhook` is limited to 120 a minute | Cheap abuse protection in front of the signature check | Automatic | Remove the middleware | `CspReportTest` |
| npm lockfile and audit | `package-lock.json` is committed. CI runs `npm ci` and `npm audit --audit-level=high` | Front-end packages are checked for known flaws | CI | n/a | `HardeningTest` |
| Backup password health check | In production the health check fails when `BACKUP_ARCHIVE_PASSWORD` is empty | Backups are never left unencrypted | Super admin sees it in the health page and alerts | Set the password | `HardeningTest` |

## ASVS map

| ASVS | Requirement | File | Test |
| --- | --- | --- | --- |
| 14.4.x, 14.5 | Security headers, nosniff, referrer, no framing | `app/Http/Middleware/SecurityHeaders.php` | `SecurityHeadersTest` |
| 9.1.1 | HSTS and HTTPS | `SecurityHeaders.php`, `public/.htaccess` | `SecurityHeadersTest` |
| 14.4.7 | Framing refused | `SecurityHeaders.php` | `SecurityHeadersTest` |
| 5.1.5 | No poisoned Host in links | `bootstrap/app.php`, `app/Support/CanonicalUrl.php` | `HostTest` |
| 7.1, 7.2.1, 7.2.2 | Log and audit security events | `app/Security/SecurityEvents.php`, `app/Filament/Auth/Login.php`, `app/Security/SecurityListeners.php`, `bootstrap/app.php` | `SecurityEventsTest` |
| 7.1 | Alerting | `app/Security/SecurityAlerts.php`, `app/Payments/MailPaymentAlerts.php` | `SecurityAlertsTest` |
| 3.3.1, 3.3.2 | Idle and absolute session limits | `app/Auth/SessionLimits.php`, `StaffPanelAccess`, `ClientPanelAccess`, `config/session.php` | `SessionLimitsTest` |
| 3.4.1, 3.4.4 | Secure and prefixed cookies | `config/session.php` | `SessionLimitsTest` |
| 2.2.3, 2.5 | Notify on credential changes | `app/Security/SecurityListeners.php`, `app/Notifications/AccountChanged.php` | `HardeningTest` |
| 2.1.1, 2.1.7 | 12-character minimum, breach check | `AppServiceProvider` (`Password::defaults`) | `HardeningTest` |
| 2.1.2, 2.4.1 | 72-byte bcrypt limit | `app/Rules/WithinBcryptLimit.php` | `HardeningTest` |
| 4.1.5 | Deny by default (client panel) | `ClientPanelProvider` | `HardeningTest` |
| 11.1.4 | Anti-automation | `routes/web.php` | `CspReportTest` |
| 12.1, 12.2 | Upload validation | `app/Branding/ContractBranding.php` | `HardeningTest` (still holds) |
| 14.2.1 | Known-vulnerable components | `.github/workflows/checks.yml`, `package-lock.json` | `HardeningTest` |
| 6.1.1 | Backups encrypted | `app/Health/BackupPasswordCheck.php` | `HardeningTest` |
