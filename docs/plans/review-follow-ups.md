# Review follow-ups (Fable final reviews, 10/12/2026)

Each item is a later fix task. It is not a merge condition, unless it is marked "before X".

## #6 (6A Lunar)
- Should-fix:
  - The `Catalogue::products()` name search misses plain `Text` names. Add a test.
  - The reserved-permission guard must use `PermissionRegistrar::getPermissionClass()`.
  - Set `lunar.urls.generator` to null. Otherwise it writes unaudited `lunar_urls` rows.
- Nits:
  - Guard `CatalogueBuilder::touch()`.
  - `Schema::hasColumn` runs on every Contract save.
  - The group name never syncs with the contract name.
  - Document that rollback then re-migrate fails.
  - `validateCatalogueWrite` runs twice.

## #8 (3 sign-in)
- Should-fix:
  - **Before the first StepUp caller:** add a second step-up limiter (10 failures an hour) and use `codeWindow(1)`.
  - Audit sign-in success, failure and lockout, and step-up grant and refusal.
- Nits:
  - Send the reset email outside the timebox.
  - Put an age limit on invitation resend.
  - Alert on lockout.
  - Tests: a sign-in code is refused for step-up; the invitation route throttle.

## #11 (4A roles)
- Should-fix:
  - Equal peers can deactivate each other or strip each other's roles. **Owner rule needed** (Fable to decide).
  - **Before the restore button:** treat a restore-grant holder as higher privilege. Changing such a holder needs a super admin, or deactivation revokes the grant.
  - Email is sent while `SuperAdminFloor` is locked. Set a short mailer timeout, and later send after commit.
- Nits:
  - Add a test that the reserved-name trigger list matches the constant.
  - Add a `Role` guard_name hook.
  - Fix the stale comment in `LunarPanelServiceProvider`.

## #17 (4B client roles)
- Should-fix:
  - A duplicate role name (case-insensitive) gives a 500. Refuse it in `saveRole`.
  - The email check is case-sensitive. Lower-case and trim emails, and add a `lower(email)` unique index.
  - `assignableRoles` compares permissions after the ceiling cut. Compare the stored permissions instead.
  - Performance: `canSee` loads the whole team. Make it an `exists()` query or memoise it.
- Nits:
  - Add tests for saveRole and deleteRole on a cross-contract role.
  - Fix the AcceptInvitationRequest comment.

## #22 (6B cart)
- Should-fix:
  - **Before checkout takes money:** an empty tax breakdown must refuse the line, unless the item is explicitly GST-free.
- Nits:
  - Screens show `line->total`; add a half-cent test.
  - `CartPolicy` requires an OPEN membership.
  - Cap quantity before summing.
  - Add a price ceiling.
  - Fix the double price lookups.
  - Scope `lunar_cart_addresses` before any writer exists.
  - Stock is not reserved.

## #37 (13A)
- Nit: `paymentReceived` never resets if a processing payment fails.
- Retire the `CheckoutSessions` interface (build notes item 6).
- Manual Stripe test-mode browser check. This needs `STRIPE_KEY`.

## #23 (12C delivery and versions)
- Should-fix:
  - An "apply now" version can be skipped if a newer version is published before 12A's job runs. Iterate every un-posted version.
- Nits:
  - `live($at)`: convert to UTC.
  - "Scheduled" badge: show "Replaced" instead.
  - The grants test skips when `DB_APP_ROLE` is unset. Check CI.
  - A "0" value is stored as null in AccountAddresses.
  - Unknown blocks are stored unchecked. The task 8 registry covers this.

## #24 (12A allowances)
- Should-fix:
  - **Before 13A goes live:** reset an overdue period under the lock in reserve, adjust and cover.
  - Ended adjustments with 0 unused stall the batch and loop the job. Use a cursor.
- Nit:
  - Compare end dates as Sydney dates.

## #25 (12D addresses)
- Should-fix:
  - **Before checkout shows choices:** mask the wearer's address when `maySee` is false.
  - Do not send address reminders on branch-only contracts.
  - **Before the production G-NAF import:** confirm the G-NAF licence and add attribution. The OWNER must confirm which product was downloaded.
  - The PO Box and new-estate suburb check refuses valid addresses.
- Nits:
  - Catch a timeout in the suggestions box.
  - Document the Neon storage peak.
  - Fix the N+1 query on the staff addresses page.
  - Decide how long audit rows keep deleted addresses.

## #27 (12B payer and approvals)
- Blocker: fixed (Pint, commit eeb7ce7).
- Should-fix:
  - An invited (not yet activated) approver is counted. Fixed in 13B (#38).
  - **Before 14:** expirePayment from another state should return false, not throw.
- Nits:
  - Re-check the own-order rule after the lock.
  - ExpireOrders: report each failing order and continue.

## 13B owner question
- Does Southern Uniforms invoice employers at approval or at dispatch? (Approval is assumed.)

## #33 (7 branding): nits
- The global Livewire upload rule, at 1 MB for images, will refuse later uploads.
- The ClientTheme comment is wrong (colours are registered only once).
- `save()` stores the logo before the permission check.
- The accent colour has no contrast check.
- Encode the help email in the `mailto:` link (rawurlencode).
- Test titles: add a staff-guard case and a WebP case.

## #36 (7B): nits after the fix
- Offer a "Use the standard sign-in" link that forgets the remembered contract.

## #29 (17 emails)
- Nit: the failure audit says who (being fixed now).

## #37 (13A) final review: being fixed on the branch
- Fixes in progress: the overdue allowance reset, the address mask and the zero-tax refusal. The version is read once.
- Later:
  - Card total database tie: add `payer = 'employee'` to the refund cap trigger.
  - A deferred check on the sum.

## #32 (19 restore) final review: being fixed on the branch
- Fixes in progress:
  - Step-up brute force: window of 1, escalating lock, audit.
  - Restore-grant gap.
  - Pint.
  - Closed contracts.
  - Before values in restore audits.
- Later:
  - The code is spent before the write.
  - Per-contract staff limits (11A).

## #28 (20 ops) final review: being fixed on the branch
- Packages approved by Fable: spatie/laravel-backup 10.3.3 and spatie/laravel-health 1.42.0.
- The owner must choose a free dead-man's-switch service for `SCHEDULE_HEARTBEAT_URL`.

## #34 (refund merge)
- Before merge: record the stripe/stripe-php entry. Fable approved it on 10/12/2026.
- Later:
  - Live-key guard and livemode check (being built in task 21).
  - Poll refunds stuck in `sent`.
  - Staff exit for an amount mismatch (11A).
  - Intent check for a foreign refund.
  - Stale docs.

## #35 (8 builder): Fable APPROVE, follow-ups
- Should-fix:
  - **Before 13A uses blocks:** publish must re-run each block's `check()`, so it cannot freeze money for a product that was removed.
  - **Before a contract-end job:** a tab save writes `ends_on` and `client_name` at once. Move this to publish, or read the snapshot.
  - **13A:** freight weight bands have no open top band. Define the rule.
- Nits:
  - Key the `ContractProductOptions` memo by contract.
  - `ContractSettings` has no caller.
- Operations: the drop migration does not backfill. Contracts without an `access_ceiling` block deny everyone until they are republished.

## #38 (13B)
- Fable decisions are implemented (f4d2864, 977 tests). The Opus interim review is running.

## Merge-chain lessons
- **Shared registration lists:** split them per feature (permissions, MFA routes, staff pages, shield exclusions), so parallel tasks stop conflicting.
- **#35 merge:** `Update:Contract` is now listed under both the Contracts and the Allowances areas. Check that the role screen shows it only once.
- **#40:** there is no production alert yet for a Stripe livemode mismatch.
- **#38:**
  - Export files are never removed. Clean them up before launch, because they contain names.
  - No Stripe timeout is set.
