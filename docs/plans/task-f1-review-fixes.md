# Task F1: review follow-ups on built features (plan)

**Owner:** Claude. **Reviewer:** Codex; Fable stands in while Codex is out. **Date:** 11/12/2026.

These items come from `docs/plans/review-follow-ups.md`. They cover only features that are already merged. Items for unbuilt tasks (15 invoices, 16 ShipStation) stay with those tasks.

## What

1. **Send the emails that built features owe.** Task 17 built the email classes, the contract switches and branding, but nothing sends some of them yet:
   - Order confirmation, sent when an order is placed (13A).
   - Approval request, sent to the approvers (12B and 13B).
   - Approval result, sent to the person who placed the order (12B).
   - Card receipt (14).
   - Refund notice (14).
   - System alert: check whether Task 20's health alerts already cover it. Wire it only if they do not.

   Each email goes through Task 17's sender, so it respects the contract's on/off switch, uses the contract's branding and is audited. Each email is queued and carries `contract_id`. It is sent after the transaction commits (`afterCommit`), so a rolled-back order never sends an email.
2. **12D address email.** Move 12D's `AddDeliveryAddress` email onto Task 17's `AddressReminder`, so it gets the contract switch, branding and audit.
3. **Recycle bin gap.** `PersonAddress`, `AllowanceGroup`, `AllowanceRule` and `AllowanceGroupProduct` get soft deletes, restore through the recycle bin, and tests. Unique keys must allow a re-add after a soft delete. Copy the Task 19 pattern and the #32 re-add fix.
4. **No bulk writes from staff pages.** Extend the arch rule that bans bulk writes and query-builder writes from the catalogue page to every staff and client page.
5. **Branding (#33).**
   - `save()` checks permission before it stores the logo.
   - The help email in the `mailto:` link is encoded.
6. **Duplicate entries.** Remove any duplicate list entries left over from the merge chain.

## Who

Behaviour for users does not change, except that the emails above are now sent.

## What could go wrong

- An email goes to the wrong contract's people, or uses the wrong branding.
- An email is sent for an order that was rolled back.
- An email is sent twice when the order is retried.
- A restore brings back a row into a contract that does not own it.
- A soft-deleted allowance rule still affects pricing or funding.

## Tests

- **Emails:** for each email, test:
  - it is sent on the event, to the right recipients
  - it is not sent when the contract switch is off
  - it is not sent on rollback
  - a two-client test: contract B's people never receive contract A's email
- **Restore:** two-client tests for restore. A soft-deleted rule or group stops counting in allowances and funding. A re-add after a soft delete works.
- **Arch rule:** it covers every page.

## Changes from the Fable plan review (11/12/2026)

**Scope**
- **Added: export file clean-up (#38, "before launch").** Exported files that contain names are removed by a scheduled prune after a short retention, and the prune is tested.
- **To confirm, with a test for each:**
  - #35: publish re-runs each block's `check()`.
  - #27: `expirePayment` returns false where expected.
- **System alerts are not wired here.** Task 20's health alerts and `SystemAlert` on failed emails already cover them. Payment alerts belong to 11A.

**Emails**
- Set `afterCommit` once, in `App\Notifications\QueuedPortalNotification`.
- Emails run no contract-scope middleware. Each trigger builds all its data inside the transaction and passes plain values.
- Trigger points:
  - **OrderConfirmation:** `OrderSubmission::submit`, shared by Checkout and BulkOrders. It is not sent when an "already placed" order is replayed.
  - **ApprovalRequest:** `OrderApprovals::openStep`. It goes to active client-admin approvers only. Southern Uniforms staff steps send no email. Pending (invited) approvers get none.
  - **ApprovalResult:** `decide()`. It is sent only on the final Approved or Rejected, never between steps.
  - **CardReceipt:** `OrderPayments::received`, only when that returns true.
  - **Refund:** `RefundReconciler::apply`, on the move to succeeded, not in `RefundSender`.
- The 12D address email moves to `AddressReminder` and uses a signed, expiring link to "My details". `EmailContent` refuses links that are not signed.

**Recycle bin (decided by Fable, acting for the owner)**
- **`PersonAddress`:** soft delete and restore. A restored address never becomes a second default.
- **`AllowanceRule` and `AllowanceGroupProduct`:** no soft delete. A publish replaces the whole set, and restoring one row could clash with the unique index. The audit holds the history. Mark both as "decided" in `RecycleBinRulesTest`.
- **`AllowanceGroup`:** stays a hard delete. Deletion is already refused once anyone has an account. Add a test for that refusal.

**Extra tests**
- A webhook replay or checkout retry sends no second email.
- A pending approver gets no email.
- A restored address is not a second default.
- The arch rule has an explicit allow-list for the legitimate model `save()` calls.
