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
- ~~Does Southern Uniforms invoice employers at approval or at dispatch?~~ **Answered by the owner, 11/12/2026: neither, per order. Each contract has a billing cycle of 14 or 30 days, counted from each order's delivery (see the clarification below).** The super admin sees every order in every status, including in transit.
  - **Clarified by the owner, 11/12/2026:** the cycle is counted from each order's **delivery** date. An order is billed 14 or 30 days after it is delivered. Employee-paid (card) lines are **excluded** from the employer's invoice. A staff-side list of them is a nice-to-have; nothing is sent to employees for them.
  - Task 8 (builder): add a per-contract billing-cycle setting (14 or 30 days). It is audited and versioned with the contract.
  - Task 15 (invoices): a scheduled invoice for each contract. Each employer-paid order is billed 14 or 30 days after its delivery date. There is no invoice at approval, and employee-paid lines are excluded.
  - Task 11A (orders desk): every status filter, including the shipping statuses from Task 16.

## #33 (7 branding): nits
- The global Livewire upload rule, at 1 MB for images, will refuse later uploads.
- The ClientTheme comment is wrong (colours are registered only once).
- `save()` stores the logo before the permission check.
- The accent colour has no contrast check.
- Encode the help email in the `mailto:` link (rawurlencode).
- Test titles: add a staff-guard case and a WebP case.

## #36 (7B): nits after the fix
- Offer a "Use the standard sign-in" link that forgets the remembered contract.

## #29 (17 emails): merged 10/12/2026
- Nit: check that the failure audit says who.
- **Email triggers are not wired yet.** Nothing sends OrderConfirmation, ApprovalRequest, ApprovalResult, CardReceipt, Refund, InvoiceSent, OrderShipped or SystemAlert. Wire each one in its task: 12B (approvals), 13A (order confirmation), 14 (receipt, refund), 16 (invoice, shipped), 20 (system alert).
- 12D's own AddDeliveryAddress email bypasses Task 17's AddressReminder, so it has no contract switch, brand or audit. Route it through Task 17.
- Fixed before merge: the staff emails page was missing from the after-MFA allow-list, so every staff member got 403. It now has an HTTP test in both directions.

## #37 (13A): merged
- Fixed before merge: the overdue allowance reset, the address mask and the zero-tax refusal. The version is read once.
- `pages.people-addresses` and `PeopleAddresses` appear twice in the shared lists after the merge. Remove the duplicates. Check the help-footer comment and the "Need help?" label.
- Later:
  - Card total database tie: add `payer = 'employee'` to the refund cap trigger.
  - A deferred check on the sum.

## #32 (19 restore): merged 10/12/2026
- Fixed before merge, after the #31 catalogue merge: re-adding a removed contract product or variant hit the unique key on the soft-deleted row and gave a 500 error. It now restores the row, with an audit entry.
- **Recycle bin gap:** PersonAddress, AllowanceGroup, AllowanceRule and AllowanceGroupProduct are hard-deleted (audited). Add soft deletes, restore and tests. RecycleBinRulesTest marks this as a FOLLOW-UP.
- No test covers the `ContractMismatch` branch in `sellVariant()`. The composite foreign key makes it unreachable.
- Fixed before merge:
  - Step-up brute force: window of 1, escalating lock, audit.
  - Restore-grant gap.
  - Pint.
  - Closed contracts.
  - Before values in restore audits.
- Later:
  - The code is spent before the write.
  - Per-contract staff limits (11A).

## #28 (20 ops): merged 11/12/2026
- Fixed before merge: contract logos (`storage/app/private/brand`) are now backed up, and the nightly backup runs in the background.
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
- Fable decisions are implemented. Merged (PR #38) 10/12/2026.

## Merge-chain lessons
- **Shared registration lists:** split them per feature (permissions, MFA routes, staff pages, shield exclusions), so parallel tasks stop conflicting.
- **#35 merge:** `Update:Contract` is now listed under both the Contracts and the Allowances areas. Check that the role screen shows it only once.
- **#40:** there is no production alert yet for a Stripe livemode mismatch.
- **#38:**
  - Export files are never removed. Clean them up before launch, because they contain names.
  - No Stripe timeout is set.

## Merge chain, last PRs (11/12/2026)
- #31 (18 catalogue): the arch rule that bans bulk writes covers only the ContractCatalogue page. Extend it to every staff page.
- #36 (7B) and #35 (8): two migrations share the timestamp `2026_12_10_170000` (entry_key and the client_ceiling drop). They are merged, so do not rename them. They do not depend on each other. Give future migrations unique timestamps.
- One full local run had a single failing test that did not repeat in three later runs. The output did not name the test. Watch CI for a flaky test.

## F1 (PR #42) follow-ups (11/12/2026)
- **Before real customer data:** soft-deleted home addresses (`person_addresses`) are kept with no purge. Add a retention rule.
- `OrderApprovals::start` runs the approver query twice (lines 71 and 241). This is a minor efficiency issue.
- Fable decided, for the owner: only staff can restore a person's address. A client admin restoring an address a person deleted on purpose would be a privacy problem.

## Task 15 (invoices) review follow-ups (11/12/2026)
- Block archiving a contract while it has unpaid invoices or open drafts (Task 15 review).
- The adjustment-note email is not built yet. Notes show on the client Invoices page only.
- Decoration lines are billed in full once the order is delivered, even for cancelled units. Order lines have no link from a decoration line to the product line it decorates (decoration lines carry no `product_id`, and none are written yet), so billing them by shipped minus returned needs a link added when the decoration lines are written (task 8's blocks). Do this with the Task 16A cancellation rule.
- A return credited after an invoice is fully paid leaves a negative balance (an overpayment). There is no refund or credit-balance flow yet.

## 11C (PR #47) follow-ups (11/12/2026)
- Done (`LeaversShipStationTest`): the leaver against ShipStation push race. Both lock the order row first.

## 16B-1 returns (PR #48) follow-ups (11/12/2026)
- **Deadlock (lock order).** `Allowances::cover`, `adjust`, the allowance resets and `OrderExits::cancelRest` all lock allowance accounts before the audit head. `ReturnCompletion`, `leave` and Leavers take the audit head first. When two of them clash on the same account, Postgres aborts one. The rollback is clean and no money is lost. Fix: settle on one rule for when the audit head is taken, and align every caller.
- **Stranded cover (main, money).** `cancelRest` on a card line that was covered before it shipped never releases the unshipped covers. One allowance unit stays charged, though it is not billed.
- **Double subtraction.** In `Allowances::coverable`, a cover made after a return subtracts the returned covered units twice.
- **Return emails to a leaver.** They still go to a buyer who has left. Decide whether to stop them. Keep the refunded email, because it is a money record.
- **`return_days = 0`.** A client faulty request is refused after the delivery day and becomes staff only. This is documented and matches Fable decision 2.
- Fixed in this PR: a client cannot request a return when the order's buyer or wearer is a leaver or deactivated. Only staff can (plan item 8).

## 16A ShipStation (PR #45) follow-ups (11/12/2026)
1. **`ShipmentSync`:** on a capped first run, `$since` uses `$started`, so pages that resume later can skip shipments. This only happens above 5,000 shipments in 8 days.
2. **Client screens:** they still show the raw employer amount after cancel-the-rest. Affected: MyOrders, TeamOrders, TeamOrderExporter, OrderScreens and OrderSummary.
3. **Task 15 billing:** bill net of cancelled units. Done in PR #44 (`InvoiceCancelledUnitsTest`).
4. **Decoration lines:** give them a real parent line id when Task 8 writes them, then drop the matching heuristic in `OrderExits`.
5. **`DeliveredSweep`:** orders with no `ship_date` are never delivered or billed, and no alert is raised.
6. **`ShipStationOrders`:** failed orders at the head of the list can starve later orders (`limit * 3`).
7. **`DispatchPage`:** staff cannot mark voided or skipped shipments as resolved.
8. **`PollShipStation`:** the cache lock can outlive a run that was killed, for up to 240 seconds.
9. **Webhook token:** it sits in the URL path, so it appears in access logs. Rotate it with "New webhook address" if the logs are exposed.

## 11B reports (PR #46) follow-ups (11/12/2026)
1. **`ActivityLog` masking:**
   - The id pattern has no `\b`, so it hides ordinary values: `store_pickup` shows as `sto[hidden]`.
   - The prefixes `in_`, `sub_` and `req_` are not covered.
   - A bare `stripe` key is not hidden.
   - The comment about the `charge` key is wrong.
2. **Permission area sort:** it is 45, but the plan said 40. Invoices moved to 46 to avoid the clash.
3. **`StaffContractLeakTest:232`:** the test has no assertion. Wrap it in `expect(...)->not->toThrow()`.

## Task 15 invoices, final review follow-ups (11/12/2026)
1. **Numbering test:** it does not exercise two real Sends, nor the `takeWithPdf` re-render path.
2. **GST:** it can drift by 1 cent when a part return on one invoice is followed by a void of another invoice for the same line.
3. **`MarkInvoiceEmailed`:** it still runs if the invoice was voided before the email went out. It then fails, and the failure is only logged.
4. **`Billables::delivered()`:** it loads every delivered order on each run, but the job timeout is 45 seconds.
5. **Rolled-back Send:** it leaves an orphan PDF file.
6. **StepUpTest:** "refuses a code already used at sign in" uses the real clock, so it can fail on TOTP timing. Freeze time in the test.

## 11C leavers (PR #47), final review follow-ups (11/12/2026)
1. **Remove now:** a delivered order that is not yet invoiced does not block it. Add the rule "has an unbilled employer line".
2. **Archived contracts:** they are never purged, so leavers there keep their name and email. Decide what happens, and document it.
3. **`Membership::query()`:** it skips soft-deleted leavers in the purge.
4. **Approvals:** an approval that starts mid-transaction can be missed in a small window. It fails safe: the step expires.
5. **Leaver tests:** "two leavers at the same time" runs one after the other. Rename it, or add a real race.
6. **`ApprovalPassedToStaff`:** add a negative test for limited staff outside the contract.
7. **Expired staff email link:** it redirects to the client sign-in.
8. **Plan checklist:** `docs/plans/task-11c-leavers.md` still has unticked review boxes. The work is done; tick them in the next 11C-area change.
9. **Draft adjustment notes:** they do not block removal. Decision: accepted.
10. **Session limit outside the panels:** routes outside the panels (exports, email links) do not check the 12-hour absolute session limit.

## S2a OWASP hardening (PR #51), final review follow-ups (11/12/2026)
1. **HTTPS redirect:** the `.htaccess` rule is skipped when a client sends `X-Forwarded-Proto: https` over plain HTTP. Secure cookies limit the effect.
2. **Payment alerts:** the per-record alert key means a Stripe outage emails once per stale order (`sweep_stripe_error`). Consider grouping these.
3. **Test depth:** `strictAuthorization` and the webhook throttle are tested by configuration only.

## B1 real order journey (PR #52) follow-ups (11/12/2026)
1. **Demo branch:** `DemoSeeder.php` (about line 757) skips orders written in the old breakdown shape. Remove that workaround when the demo branch is rebased onto B1.
2. **`ShipmentSync` re-alert:** the hourly-or-faster sync uses a 1-day alert key; fine. `DeliveredSweep` uses 23 hours so a daily sweep re-alerts every day.

## B2 engine keys (PR #54) follow-ups (11/12/2026)
1. **Per-person and per-rule approval overrides:** the builder has no form for them, so the engine paths (`people`, `rules` in the old `approvals` block, tie-breaking by strictness) were removed. If clients need "this department needs no approval", design the form and the engine together, and add the keys to the `approval` block.
2. **`employer` model uses the allowance first:** an employer-pays-everything contract still takes units from the person's allowance for covered products, then the company pays the rest. The money is the same (the company pays), but the allowance balance falls. Decide whether `employer` should skip the allowance like `person` does.
3. **`person` model ignores `card_extras_allowed`:** card is the only way to pay, so the setting does nothing. The builder form says so. Consider hiding the toggle when `person` is chosen.
4. **Allowance, decoration, freight, invoice and staff-details keys** are still B4's: one source of truth each, or remove from the builder.
5. **Demo seeder:** it publishes both key shapes (branch `claude/demo`). Remove the old shape when the demo branch is rebased onto B2.
6. **Freight cannot be tested yet:** the journey tests cannot check freight in the who-pays split, because checkout writes no freight lines. Add the freight checks when B4 (or later) makes checkout write them.
7. **Card lines on a `person` contract can move onto the allowance** through `AllowanceRequests` (line 49). This is deliberate: it needs a client request and staff approval.
8. **`help_contact` should become a small optional builder block.** Do not remove it.

## B3 accounts and options (PR #53) follow-ups (11/12/2026)
1. **Main admin who left:** `hasMainAdmin()` ignores `left_on`. Check that the leavers flow always replaces the main admin before the contract can run without one.
2. **Race test:** the lock added to `addPerson`, `moveAccount` and `inviteMainAdmin` is tested only for the refusal. A real two-connection race test is not written.

## B2 (PR #54) final review follow-ups (11/12/2026), planned for B4
- `recheck` freezes the stored data, not the normalised output. A hand-written `"1"` publishes, then the engine refuses it. This is deny-safe.
- `OrderApprovals.php:342` counts fully cancelled lines. It matters only for `restart()`.
- Real-path journeys for the employer and person payer models through ship, invoice and return.
- On a person contract, the staff allowance cover is not blocked.
- Two rare search flakes: `StaffScreensTest.php:83` ("Ivy" matches faker emails) and `OrdersDeskTest.php:130` (an order number can match digits in a faker email).

## B4a final review (PR #56) follow-ups (11/12/2026)
- **Audit-head deadlock still possible in `ContractBranding::rotateEntryKey`** (`app/Branding/ContractBranding.php:87-88`). It changes the unique `entry_key` on the contract row. That lock blocks audit inserts for the contract, so it can still deadlock against the audit head. Fix later with a partial unique index, or by taking the audit head first.
- **The generic `save()` keeps `lockForWrite` on purpose.** The interim reviewer raised this. The final reviewer confirmed it is correct.

## B4b journeys (PR #57) follow-ups (11/12/2026)
- **Checkout page wording:** a person with no ordering choice (for example `others` for someone who may only order for themselves) sees "This action is unauthorized." from the cart's gate. It is safe, but it should say why in plain words.
- **Search tests:** `assertDontSee` on a faker name (for example `AllowanceScreensTest.php:51`) can fail if one name holds another. It is rare. Give those people fixed names if it ever flakes.

## B4b review (PR #57) follow-ups (11/12/2026)
- **Route `demoWorld` setup through real services.** Today `demoWorld` and `shopWorld` write the setup rows directly (catalogue, prices, allowance groups and rules, addresses, accounts, memberships). Only the onboarding journey uses real services for setup.

## B4b final review (PR #57) follow-ups (11/12/2026)
- **Two billing-date rules:** `app/Orders/BillableFrom.php:68` repeats the date rule in `app/Invoicing/DueOrder.php:22`. An off-by-one in `BillableFrom` survived every journey, so the "Billable from" label on the orders desk can drift from the invoice run. Use one shared calculation, or assert the label in a journey.
- **Lock race test tidy-ups:**
  - `tests/Support/lock_race_worker.php:60` rounds the commit time to 4 decimals. Use 6.
  - The worker's 5-second wait for a waiter can flake on a stalled runner. It fails safe. Raising it to about 15 seconds is optional.
  - A killed test process leaves its `su_portal_race_*` database behind. Add a sweep for stale ones.
- **Journeys not yet covered end to end:**
  - A client admin ordering for others, and for several people at once. Today only the rules are tested (`WhoMayOrderTest`).
  - An invoice marked paid, and the client's invoice and spend screens.
  - A super admin restore with the one-time-code step-up.

## Demo (PR #58)
- **Staff role walk:** `DemoSeeder` creates only one staff user (the super admin), so `DemoScreensTest` walks the staff panel as the super admin alone. When the seeder adds a non-super-admin staff user (for example a catalogue or support role), add a walk for that role with an explicit expected refused list, as the client roles have.
