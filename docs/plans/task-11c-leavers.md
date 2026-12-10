# Task 11C: leavers (plan)

**Owner:** Claude. **Reviewer:** Codex (Fable stands in). **Date:** 11/12/2026. **Base:** main db7cfc9.

## Facts from the code

- 4B's Reactivate would let a leaver back in.
- An approval step whose last client approver leaves would expire.
- Client admins cannot see the main admin, so only staff can mark a main admin as a leaver.
- The allowance reset already gives 0 to an inactive person.
- Emails are unique across all users, so a leaver's email blocks a new invitation anywhere.
- Audit rows are append-only and hash-chained, so old names in them cannot be removed.

## What 11C builds

The service `app/People/Leavers.php` adds one locked, audited action: **Mark as leaver**. It runs in one transaction. It locks the actor, then the person, then each order in ascending order, then the allowance accounts.

1. **Membership.** Sets `left_on` (a Sydney date, today or earlier) and `deactivated_at`, and clears `can_restore`. The row stays, so history and reports remain.
2. **Sign-in.** Increases `session_version`, which signs the person out. Open invitations are revoked.
3. **Orders where the leaver is the wearer.**
   - Orders awaiting payment, awaiting approval or approved are cancelled through `OrderExits::leave`. This releases the allowance and refunds card lines.
   - Orders already with the warehouse are listed for staff to decide.
   - Orders the leaver placed for other people are kept.
4. **Approvals.**
   - If no client approver is left, an open client step is re-routed to Southern Uniforms. A new method, `OrderApprovals::rerouteIfNoApprover`, does this; the lead gives OK for this 12B file.
   - Open allowance requests are declined.
5. **Allowance.** No ledger entry is written. Ordering already refuses an inactive wearer, so the balance stays frozen. The next reset expires it.
6. **Addresses.** Soft-deleted and audited. Only staff can restore them (the F1 decision).
7. **Personal data.** A daily command, `leavers:purge`, runs per contract.
   - After 90 days from `left_on`, it hard-deletes the leaver's addresses.
   - After 2 years, it de-identifies the person:
     - the name becomes "[removed]"
     - the email becomes `leaver-{id}@removed.invalid`
     - the password and MFA are cleared

   During de-identification, auditing is suppressed for that save, and an explicit `AuditRow` records "[removed]".
8. **Undo leaving.** The same people who can mark a leaver can undo it, until the person is de-identified. Undo does not bring back cancelled orders or addresses. 4B's Reactivate refuses a leaver; the lead gives OK for this edit to `ClientAccess::setActive`.

## Screens and permissions

- **Client:** a "Mark as leaver" action on `PeopleResource`. It needs `people.deactivate`, and the person must be below the actor (`lockActorAndTarget`). Nobody can mark themselves.
- **Staff:** "Mark as leaver" and "Undo leaving" on `PersonRecord`. They need the new action-only permission `Leave:Membership` and `StaffContracts::allows`. Only staff can mark a main admin, so a new main admin can be invited.
- **People lists:** both the people directory and the client people list show "Left dd/mm/yyyy" and have a filter for it.
- **Manifest:** `app/Features/client-people.php` adds `Leave:Membership`. No new pages.

## Data and money

- **Migration** `2026_12_14_090000` adds `left_on`, `left_by_type` and `personal_data_removed_at` to `contract_user`, plus a check that `left_on` is set only when `deactivated_at` is set.
- **Refunds** come only from `OrderExits` (cause `exit:cancelled`, idempotent).
- **Allowance releases** come only from `Allowances::release`.
- **11C computes no amounts.**
- **Audit:**
  - owen-it records the membership change.
  - One explicit `left` row lists the cancelled orders, the re-routed steps and the number of addresses.

## Risks and tests

- **Permissions in both directions:**
  - A client holder can mark a person below them. A peer, a higher person, the main admin, themselves and users without the permission are refused.
  - A staff holder can mark a leaver. Other roles and staff without MFA are refused.
- **Limited staff:** a hidden contract returns 404.
- **Two clients:**
  - Contract A cannot mark contract B's person by ID.
  - B's orders are never cancelled.
  - The purge command touches only its own contract.
- **Money:**
  - Reserve then release nets to zero.
  - The card refund equals the unshipped card cents.
  - Running it again changes nothing.
  - A concurrent ShipStation push loses the lock race safely.
- **Sign-in and access:**
  - The leaver's old session is ended.
  - Reactivate is refused.
  - Ordering for the leaver is refused.
  - When the last approver leaves, approval goes to Southern Uniforms.
- **Purge:**
  - No old name appears in new audit rows.
  - Undo is refused after de-identification.
  - Dates use Sydney time.

## Order of work

1. Migration.
2. `Leavers`, with its tests.
3. Approval re-routing.
4. The `ClientAccess` refusal.
5. Client and staff actions.
6. The purge command. The lead adds the schedule line.
7. `docs/features/task-11c-leavers.md`.

## Open questions (Fable decides for the owner; the owner may override)

1. **How long to keep a leaver's name and email.** Default: 2 years; home addresses 90 days.
2. **Audit rows cannot be redacted.** Default: keep them, and say so in the privacy notice. This needs legal confirmation from the owner.
3. **May a client admin's "Mark as leaver" cancel the leaver's open orders?** Default: yes, under `people.deactivate`.

## Checklist

- [ ] Plan review (Fable)
- [x] Build
- [ ] Interim review (Opus)
- [ ] Final review (Fable), CI green, merge

## Changes from the Fable plan review (11/12/2026)

**Decisions by Fable, for the owner (the owner may override):**
- **(a) Retention.**
  - The address book is kept for 90 days.
  - Name and email are kept for 2 years. They are never removed while the person has an open order, an unpaid invoice or a failed refund.
  - Order, delivery and invoice records are kept for at least 5 years. This is an Australian tax record rule.
- **(b) Audit rows.** Keeping unredactable audit rows is acceptable, provided the privacy notice says so. Client admins never see the before and after values (11B decision).
- **(c) Cancelling orders.** "Mark as leaver" cancels the person's open orders under `people.deactivate`. The confirm step first lists the orders and amounts.
- **For the owner or a lawyer:**
  - the privacy notice wording
  - whether the 7-year company-records rule applies instead of 5 years
  - each client contract's privacy terms

**Required changes:**
1. **Lock order.** Lock the actor and target with `lockActorAndTarget` (ascending ids). Then lock all orders in ascending order, including the orders to re-route. Then lock the combined set of allowance accounts once. Do not let `OrderExits::leave` lock accounts per order, because that can deadlock across orders.
2. **Re-routing.** Scan every pending client step in the contract, not only the leaver's orders. Reset `expires_at`, audit it, and notify through `StaffContracts::recipientsFor`. Plain Deactivate has the same gap: call re-route there too.
3. **Undo.** Undo clears `left_on` only, so the person stays deactivated. It is refused gracefully when a new main admin now exists (`contract_user_one_main_admin`). Undo is **staff only**; there is no client button.
4. **A leaver is refused for:** Reactivate, resending an invitation, and recycle-bin restore.
5. **Purge.**
   - Use scoped `withoutAuditing`, re-enabled in `finally`.
   - The explicit `AuditRow` carries `contract_id` and field names only. The hash chain stays valid, because `Audit::create` links each row.
   - Skip a user who has another live membership.
6. **Personal data map** in the docs. List every place personal data is stored: Lunar order addresses, invitations, Stripe, ShipStation, backups and sent invoice PDFs. The purge never touches orders, the ledger, refunds or invoices.
7. **"Remove personal data now".** A staff-only action with a step-up code. It frees the email for re-hire elsewhere and serves deletion requests. It is refused while there are open orders, unpaid invoices or failed refunds.
8. **Partly shipped orders.** `PartiallyShipped` orders go on the staff list and are never passed to `leave`.
9. **Extra tests:**
   - two leavers marked at the same time
   - a person marked during an approval
   - running the purge again changes nothing
