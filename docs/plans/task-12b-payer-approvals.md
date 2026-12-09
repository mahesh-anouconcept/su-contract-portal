# Task 12B: Who pays each line, and approvals

**Goal:** every order line records who pays for it. An order goes through the right approvals before it ships: none, Southern Uniforms, the client admin, or both. This follows the approved design ("Order and payment states", "Approval routing", "Built in-house" item 4).

## Who pays each line (the payer)

- **Each order line stores:**
  - `payer`: `employer` or `employee`;
  - `funded_by_entry_id`: the allowance reserve, for employer lines;
  - the unit price in cents and the line total in cents, both from 6A's guarded price service, never from the browser.
- **One `PayerSplit` service decides it at submit,** inside 12A's transaction:
  1. A line whose product counts against an allowance group is employer-funded while the allowance lasts.
  2. A quantity above the available allowance splits into two lines: the funded part (employer) and the rest (employee).
  3. **Employee lines are allowed only if the contract allows card extras** ("Who pays" block, task 8). Otherwise the order is refused, with a clear message: "You have 1 top left. Remove 1 top to continue".
  4. A product with no allowance group is paid by the employee (if extras are allowed), or by the employer if the contract says the employer pays everything (Manor Court-style).
- The buyer, the wearer and the payer are stored separately. This covers ordering for others: sub-agents, and recipients without a login (13B).
- **Totals:**
  - The employer total and the card total are computed on the server, in integer cents, including GST.
  - The card total is what 14 sends to Stripe Checkout.
  - The employer lines go to the employer invoice (15).

## Order states

Stored on the order as a state, with **allowed transitions only**:

> `draft → awaiting_payment` (only if there are card lines) `→ awaiting_approval` (only if required) `→ approved → sent_to_shipstation → partially_shipped / shipped → delivered`

The side exits are `rejected`, `approval_expired`, `payment_expired` and `cancelled`.

- **Implementation choice:** the design names `spatie/laravel-model-states`. That's a new package, which needs the owner's approval (rulebook rule 7).
  - **Default:** a small transition table in our own code (one enum plus an allowed-transitions map), written state by state with audits. It's about 60 lines and needs no new package.
  - The owner can choose the package instead.
- **Every transition:**
  - runs in a transaction;
  - locks the order row and checks the current state;
  - is audited (from, to, actor, reason).

  A repeated or out-of-order event changes nothing. This matters for Stripe webhooks (14).
- **On any side exit:** 12A releases every reservation, and 14 refunds every paid card line in full.

## Approvals

- **Modes, per contract:**
  - `none`;
  - `su`;
  - `client_admin`;
  - `both`: sequential, client admin first, then SU;
  - `over_allocation_only`: approval is needed only if the order has an employee-paid line. The approver is the contract's default approver, which is SU by default.
- **How the mode is resolved:** with the same priority as allowances. A per-person setting comes first (for example "auto-approve this person"), then the most specific matching rule, then the contract default.
- **`order_approvals`** (`BelongsToContract`, audited):
  - the order;
  - the step (1 or 2);
  - the approver kind (`su` or `client_admin`);
  - the decision: pending, approved or rejected;
  - the person who decided, when, and a reason (required for a rejection);
  - `expires_at`: the contract's approval window, 14 days by default.
- **Who may approve:**
  - **The client-admin step:** a client admin with the `orders.approve` permission, whose account subtree contains the buyer's account, and whose level is higher than the buyer's (see down, never sideways; 4B).
  - **Nobody approves their own order.**
  - **The SU step:** staff with the `Approve:Order` permission. They must be signed in on the staff guard, re-read under a lock (4A's actor pattern).
- **Rejecting** ends the order: it releases the reservations and refunds the card. **The expiry job** runs hourly and moves orders past `expires_at` to `approval_expired`, with the same release and refund.
- **Card lines** are charged at submission, before approval. A rejection refunds them in full, as the design requires.

## Screens

- **The approvals inbox:**
  - Client admins see it in the client panel (13B). SU staff see it on the orders desk (11A).
  - It shows the order, the buyer, the wearer, the lines with their payer, the allowance effect, and Approve or Reject.
- **The order page** shows the approval trail and the payer on each line.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| The browser sends a price or a payer | Both are ignored. The server prices every line and decides the payer. Tests send forged values. |
| An order approved twice, or approved after it was rejected | A row lock, a state check, and allowed transitions only. A race test runs two approvals at once. |
| A branch admin approves another branch's order, or their own | The subtree and level check, and the self-approval refusal. Both directions are tested. |
| The expiry job and an approval race | Both take the order row lock. Whichever comes second sees the new state and does nothing. |
| Money and allowance disagree after a side exit | One transaction per exit: state change, releases, and refund requests queued after commit. The tests check every exit's ledger and refund. |
| A contract changes mid-order | The order stores its contract version (12C), and approval uses the stored version's rules. |

## Tests

- **Payer split:**
  - all funded;
  - part funded, part card;
  - extras not allowed (refused);
  - Manor Court-style, where the employer pays all;
  - GST and cents exact.
- **Each approval mode**, end to end, including `both` in sequence and `over_allocation_only`.
- **Every side exit** releases the reservations and requests the refunds.
- **Permissions both ways for each approver kind.** Two-client tests on approvals and orders.
- **Races:** double approval; approval against expiry.

## Depends on

- 12A: allowances.
- 6A and 6B: prices and cart.
- 4A and 4B: permissions.
- 14 does the actual Stripe charges and refunds; 12B only requests them, through one interface.

## Open questions for the owner (defaults used until answered)

1. Order states: our own small transition table (default), or the package `spatie/laravel-model-states`?
2. Default approver when the mode is `over_allocation_only`: SU (default, from the design doc), or the client admin?

## Revision 1 (interim plan review: 6 blocking, 8 non-blocking; all accepted)

1. **Lock order:** as in 12A revision 1: the staff actor re-read without the global lock, then the order row, then every allowance account in ascending id, taken up front. Every transition, approval, expiry and cover follows it.
2. **Refunds happen exactly once and survive a crash:**
   - A side exit writes `refund_requests` rows (unique order line plus reason) **in the same transaction**.
   - A cron job, every minute, sends them to Stripe using the row id as the idempotency key (task 14).
   - Nothing is dispatched "after commit" that a dead PHP process could lose.
3. **Allowed transitions map, written out in the build:**
   - `payment_expired`: nothing was paid, so no refund; it releases the reservations.
   - `rejected`, `approval_expired`, or `cancelled` before shipping: refund every paid line.
   - `cancelled` after part of the order shipped: only paid, unshipped lines are refunded and released.
   - Cancelling expires the open Checkout Session.
   - A payment that arrives for an order already on a side exit writes a refund request (a test covers this race).
4. **Approver fallback:** if no client approver is eligible (the main admin's own order, or nobody higher with `orders.approve`), the client step goes to SU. A test covers the main admin ordering under `client_admin` and `both`.
5. **Client approvers are re-read** (membership, active, level, permission, subtree) under the order lock when they decide.
6. **SU approvers** use the `Approve:Order` permission, re-read without 4A's global staff-access lock. When the SU "assigned contracts" scope exists, approvals check it.
7. **Stale `awaiting_payment` orders:** the hourly job also sweeps orders older than 70 minutes. It confirms each session's status with Stripe, then expires the order, in case the expiry webhook was missed.
8. **`both` mode:** each step's `expires_at` counts from the start of that step. It is stored in UTC and computed in Australia/Sydney.
9. Depends on 12C (contract version stored on the order).

## Revision 2 (interim re-review: 1 blocking, accepted)

- **Refund requests are keyed to their cause:**
  - unique (order line, cause), where the cause is the side exit, cancellation or edit event that triggered it;
  - each stores its amount in cents;
  - a check keeps the total requested for a line at or below what was paid on it.

  A second partial cancellation of the same line is a new cause, so it is refunded. A retry of the same cause is refused.

## Owner decision (10 December 2026)

Order states use **`spatie/laravel-model-states`** (approved; package review in PR #14), not our own transition table. The allowed-transitions map from Revision 1 point 3 is written as the package's transition configuration. Every transition still runs in a transaction, under the lock order and with an audit row.
