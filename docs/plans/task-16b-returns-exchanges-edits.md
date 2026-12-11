# Task 16B: returns, exchanges and order edits (plan)

**Owner:** Claude. **Reviewer:** Codex (Fable stands in). **Date:** 11/12/2026. **Base:** main 0130b44.

Task 16B is built as three PRs, in this order:
1. 16B-1 returns
2. 16B-2 exchanges
3. 16B-3 edits

Agreed with Task 15: `returned` counts only units that were credited or refunded. An exchange is not a return.

## What the code shows today

- Nothing writes `order_lines.returned`.
- The database check is `returned <= quantity`. It does not cap returns at `shipped`.
- `Allowances::returnUnit` already refuses once `returned >= shipped`.
- `ShipmentRecorder` only accepts orders that are `sent_to_shipstation` or `partially_shipped`.
- `StaffRefunds` caps refunds at the shipped value minus `staff:%` refunds only. A return refund is not counted, so a person could be refunded twice. 16B-1 fixes this.
- These already exist:
  - `OrderApprovals::restart`
  - the move `approved > awaiting_approval`
  - `ReturnsBlock` (`return_days` and reasons)
  - `TimeWindows::returnClosesAt` and `editClosesAt`

## 16B-1: returns

**Who can request a return:**
- the buyer, for their own order
- a client admin with the new `orders.request-returns` permission, for orders they can see (`ClientAccess::canSee`)
- staff with `Create:OrderReturn`

**Units that can be returned:** `shipped − returned − exchanged − units in open returns`.

**Return window:**
- The window closes at `returnClosesAt(delivered)`. It is open before delivery.
- A faulty item outside the window can be returned only on a staff request, with a reason.
- A change-of-mind return of a decorated item is refused if the Decoration block says so.

**Flow:** requested > approved or rejected (`Approve:OrderReturn`) > received (`Receive:OrderReturn`) > completed.
- At receipt, staff record each line's condition: as new, faulty, or wearer-damaged.
- Units not received, and wearer-damaged units on a change-of-mind return, are refused with no money.

**Completion** runs in one transaction. For each line:
1. Add the units to `returned`.
2. Card units first: `min(n, shipped − returned_before − employer_units)`. Refund these at unit price through RefundRequests, with the cause `return:<rma>:<line>`.
3. The remaining units are covered units. Call `returnUnit` once per unit.
4. Funded lines also use `returnUnit`.
5. No employer credit is written here. The next `invoices:bill` run either shrinks the draft or issues an adjustment note (`issueReturnCredits`).

**One refund cap.** Staff refunds and return refunds share one cap: the shipped value minus all counted refunds (a change to `StaffRefunds::counted`). If the cap cuts a refund, staff get an alert.

**Decoration and freight.** A linked card-paid decoration line is refunded its share. Move `linkedProductLine` into a shared helper. Freight is not refunded.

**Screens** (new manifest `app/Features/returns.php`):
- Staff pages: `ReturnsDesk` and `ReturnRecord`.
- Client page: `Returns`, showing my returns and team returns.
- The "Return" action is added to `OrderDeskRecord` and `MyOrders`.
- New area "Returns", sort 37, with action-only permissions `ViewAny:OrderReturn`, `Create:OrderReturn`, `Approve:OrderReturn` and `Receive:OrderReturn`.
- Add `orders.request-returns` to `ClientPermissions` and the access ceiling. The lead gives OK for this.

**Data.** Migration `2026_12_15_100000_create_order_returns.php`:
- `order_returns`: status, kind, reason, and a unique form token.
- `order_return_lines`: unique on (return, line).
- Composite same-contract foreign keys.
- A new check: `returned <= shipped`.

**Locks:** staff actor > order row > return row > allowance accounts (ascending) > refund rows. Returns never lock invoices, and never call `InvoiceGenerator` while the order lock is held. This stays consistent with Task 15's order: contract > invoices > counter.

**Idempotency:**
- Status moves happen under a row lock.
- Completion runs only from `received`.
- Refund causes are unique.
- Database checks block a second return of the same unit.
- Every model is audited, and each action writes an explicit audit row.

## 16B-2: exchanges

- An exchange creates a **replacement order**:
  - It has $0 lines carrying `exchange_of_line_id`.
  - It is pinned to the same contract version and uses a copy of the original address.
  - It starts `approved`, with no reserve and no payment.
  - It then follows the normal push, sync, tracking and delivered steps.
- The original line gets `exchanged += n`, and `returned` does not change. Billables bills 0 for exchange lines.
- A size at a different price is refused, with the message "return and reorder".
- The replacement ships after the original is received. Staff can choose "ship now" for a faulty item.
- **Data:** `exchanged` and `exchange_of_line_id` on order lines, with the check `returned + exchanged <= shipped`.

## 16B-3: order edits

**When:**
- The buyer can edit within `editClosesAt`, while the order is `awaiting_approval` or `approved` and not yet sent.
- Staff with the new `Update:Order` permission can also edit a `sent_to_shipstation` order that has no shipments.

**What can change:**
- quantity down
- quantity up, if the allowance or the employer covers it
- size, to the same product at the same price
- the address: 12D checks it again and freight is re-priced

An edit that adds card value is refused, with the message "cancel and reorder".

**Money:**
- Added units are reserved with `reserveLines`.
- Removed units are released.
- Removed card units are refunded with the cause `edit:<revision>:<line>`.
- Everything is re-priced on the server from the pinned version, in cents.

**Approval:**
- In `awaiting_approval`, the open steps are cancelled and approval restarts.
- In `approved`, `restart()` runs if the employer total or the address changed.
- A sent order that would need approval again is refused.

**ShipStation:** after commit, the order is pushed again with the same `SU-{order}-1` key (upsert). A shipment that arrives with the old quantities is skipped and raises an alert.

**Data:**
- an `order_revisions` table (snapshot, actor, reason), audited
- line ids stay the same

## Tests (each PR)

- **Permissions:** both directions of every permission, for staff and client.
- **Contract separation:**
  - Limited staff get a 404.
  - Two-client tests on every return and revision.
- **Money:**
  - On a mixed order, money nets to zero across card refunds, allowance units and billing.
  - A return before billing lowers the bill.
  - A return after a sent invoice creates an adjustment note.
  - Returning units that are on a draft shrinks the draft.
  - Staff refunds plus return refunds cannot go over the cap.
- **Repeats and races:**
  - A double return or a double click is refused.
  - A return racing a shipment: both lock the order row, and the return re-reads `shipped`.
- **Exchanges:** `returned` does not change, and the replacement ships through `FakeShipStationApi`.
- **Edits:** a sent order is upserted with the same key. A shipment with old quantities raises an alert.
- **Time windows:** tested across Sydney daylight-saving changes.

## Open questions (Fable decides for the owner)

1. Who can request a return on the client side? **Default:** the buyer, plus client admins with `orders.request-returns`.
2. Faulty items outside the window? **Default:** staff request only, with a reason, and no cap.
3. Price difference on an exchange? **Default:** refused, return and reorder.
4. When does the replacement ship? **Default:** after receipt, or "ship now" for a faulty item.
5. Overpayment after an invoice is paid? **Default:** stays an open follow-up, settled offline.

## Checklist

- [ ] Plan review (Fable)
- [x] 16B-1 build (review and merge pending)
- [ ] 16B-2 build, review, merge
- [ ] 16B-3 build, review, merge

## Changes from the Fable plan review (11/12/2026)

### Owner decisions, made by Fable for the owner

The owner may override any of these.

1. **Who can request a return:** the buyer, plus client admins with `orders.request-returns`.
2. **Faulty item outside the return window:**
   - Only staff can request it, a reason is required, and there is no cap.
   - The client screen says "Contact Southern Uniforms".
   - `return_days = 0` blocks change-of-mind returns only.
3. **Exchange price difference:** refused. The client returns the item and reorders.
4. **When a replacement ships:** after the return is received. "Ship now" for a faulty item needs `Approve:OrderReturn`.
5. **Overpayment on an invoice already paid:** the adjustment note is the record, and it is settled offline.
6. **Return freight** (lead default, kept simple, YAGNI): the portal records no return-freight charge. The returns slip says how to send items back. Who pays is agreed outside the portal.

### 16B-1 returns: required changes

1. **Card units formula.** Clamp it to `max(0, min(n, shipped − returned_before − employer_units))`.
2. **Branch on who pays.**
   - Employer lines: no refund. The units only count as returned, and billing credits them.
   - Card lines: card units are refunded; covered units use `returnUnit`.
   - Funded lines use `returnUnit`.
   - Never call `RefundRequests::request` with 0 or on an employer line.
3. **Refund cap.**
   - The cap counts only `staff:%`, `return:%` and `cover:%` refunds.
   - It does not count `cancel_rest`, `exit:` or `edit:` refunds, which are for units that never shipped.
   - The cap base is the shipped value.
4. **Decoration.** Decoration is credited or refunded only on **faulty** returns. Billables follows the same rule. Freight is never refunded.
5. **SpendReport** subtracts returned employer units, so reports match invoices. Add a test.
6. **Locks.**
   - Client actor: lock the membership before the order.
   - Lock the original order before its replacement.
7. **RMA number, slip and emails.**
   - Each return gets an RMA number and a printable returns slip, a plain HTML print page with no PDF.
   - Emails go out when a return is requested, approved or rejected, received, and refunded.
8. **Leavers.** Open returns block `PersonalData::blockers()`. A leaver's return is staff-only. If 11C has not merged yet, record this as a follow-up for 11C.
9. **No new order states.** The trigger on order state moves stays as it is.

### 16B-2 exchanges: required changes

- **Returning a replacement unit.** It is settled on the original line: `exchanged −= n`, `returned += n`.
- **A replacement that never ships** (cancel, cancelRest or Leavers) turns into a return on the original line. The buyer cannot cancel a replacement.
- **Reports and allowances.**
  - Replacement orders are left out of SpendReport order counts and `topItems`.
  - Replacement lines have no allowance group.
  - Billables returns 0 for them.
- **Emails:** "replacement shipped".

### 16B-3 edits: required changes

- **Allowance changes.** Add a named Allowances method for changing quantity. `reserveLines` refuses partial quantities.
- **Refund cap base.** Redefine it so edit refunds do not block a later cancel. This applies in PHP and in the `refund_requests_check_cap` trigger.
- **Re-pushing to ShipStation.**
  - Store the pushed revision on the dispatch, and retry until it matches.
  - Stamp the revision in the payload.
  - A shipment that comes back with a mismatched revision is skipped with an alert.
  - Add a staff action to resolve a skipped shipment.
- **Approval restart.** Add a named OrderApprovals method for an order still `awaiting_approval`. Recompute the employer, card and tax totals.

### Order of work

1. 16B-1 is built first.
2. 16B-3 can start once 16B-1's shared refund cap has merged.
3. 16B-2 is built last.
