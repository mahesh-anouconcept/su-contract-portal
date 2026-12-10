# Task 16: Order changes, ShipStation, tracking, part shipments and back orders

**Goal:**
- orders can be changed within the contract's window;
- orders are sent to Southern Uniforms' separate ShipStation store;
- shipping and tracking come back automatically;
- back orders and part shipments are handled per line;
- returns and exchanges work.

This follows the approved design ("Order edits", "Back orders and part shipments", "The ShipStation loop is automated, in isolation").

**Packages:**
- None for ShipStation. The only package is small, with one maintainer (package review). ShipStation's API is plain REST, so we use **Laravel's built-in HTTP client** and verify ShipStation's webhooks ourselves.
- Australia Post tracking comes through ShipStation (eParcel is connected there), so no Australia Post package is needed.

## ShipStation (sandbox or a separate test store until go-live, rule 9)

- **Sending:**
  - when an order reaches `approved`, a cron job (every minute, per contract with the context set) sends it to ShipStation's create-order API, with only the lines to ship, the delivery address copy and the order number;
  - state moves to `sent_to_shipstation`;
  - the ShipStation order ID is stored;
  - sending is idempotent: our order number is ShipStation's order key, so a retry updates instead of duplicating.
- **Coming back:**
  - ShipStation's "shipment created" webhook is verified, then the shipment is fetched from the API, never trusted from the webhook body;
  - each shipped line records its carrier, tracking number and tracking link;
  - state moves to `partially_shipped` or `shipped`;
  - the "shipped" email goes out (17);
  - 12A marks the funded units as used.
- **A daily reconciliation job** compares open orders against ShipStation and fixes any missed webhook.
- **Delivered:** from carrier tracking via ShipStation where available; otherwise 14 days after shipping, for the window calculations.

## Order changes (within the edit window, 12C)

- **When they're allowed:**
  - `awaiting_approval`, or `approved` before sending;
  - if sent but not shipped, an SU admin edit first cancels the ShipStation order through the API, applies the edit, then re-sends;
  - after any line has shipped, the change becomes a return or exchange.
- **The ledger and money,** as the design says:
  - removing a funded line releases its units (12A);
  - adding a funded line reserves, or becomes an employee-paid line if extras are allowed;
  - a size or colour swap posts nothing;
  - a removed card line is refunded through a refund request (14);
  - added card value opens a new payment for the difference, and the edit is discarded if it isn't paid within 60 minutes.
- **Approval re-runs** when the rules say so (12B).
- **Every edit is a new order revision.** The previous revision is kept and audited.
- **Cancel:** by the person (before approval, if the contract allows) or by staff (any time before shipping). Releases and refunds go through 12B's side exit.

## Back orders and part shipments

- Each line has a status (`ordered`, `back_ordered` with an expected date, `shipped`, `cancelled`) and quantities per status.
- **Part shipments** are a contract setting. If off, the order waits until every line can ship.
- **A cancelled back order** releases its units and refunds the paid lines.

## Returns and exchanges (within the return window, 12C)

- **Staff record a return:**
  - choose lines and quantities;
  - give a reason (from the Returns block);
  - choose exchange (same item, another size) or return.
- **An exchange** creates a zero-cost replacement line and posts no ledger entry.
- **A return:**
  - a funded unit gets a `return` entry (12A rules);
  - a paid unit gets a refund request (14);
  - an employer-funded unit becomes a credit line on the next invoice (15).

## Tests

- Sending, retries and idempotency, against a mocked ShipStation.
- Webhook verification, and the forged-webhook refusal.
- A missed webhook is found by reconciliation.
- Each edit case:
  - funded and paid;
  - add, remove and swap;
  - an unpaid difference that is discarded;
  - an edit after sending, with cancel and re-send.
- Back orders and part shipments, with each setting.
- Exchange against return: ledger, refund and invoice credit.
- Windows in Australia/Sydney time.
- Two-client tests, and both directions for each permission.

## Owner action needed

- **By 21 December:** approval to create the separate ShipStation store (or test access), and its API keys in `.env`.

## Revision 1 (interim plan review, accepted)

1. **Order edits for launch, the simplest safe form:**
   - Edits that **add card value are refused**: "Cancel and reorder". Staff can do that on the person's behalf, which keeps full admin control without a second payment.
   - **An edit is a pending revision.** Its new reserves post at once. Releases, refund requests and the ShipStation cancel happen only when the revision commits. A discarded edit releases its reserves and changes nothing else.
   - **Line IDs stay stable;** a revision is a snapshot. Reserves, refunds and invoice sources keep pointing at the same lines.
   - **12B's transition map gains:**
     - `sent_to_shipstation → approved` (after a successful ShipStation cancel);
     - `approved → awaiting_approval` (approval re-runs).
2. **ShipStation webhooks are trusted only through a secret:**
   - A secret token in the webhook URL, checked with `hash_equals`.
   - The body's `resource_url` is **ignored**. Shipments are fetched from the fixed ShipStation API host only, so no request goes to an address from the webhook.
3. **Shipments are processed once:**
   - Unique `shipstation_shipment_id`, and unique shipment lines on our side.
   - `lineItemKey` = our order line ID.
   - The webhook and the daily reconciliation can both see a shipment safely.
4. **One ShipStation order per dispatch batch:** `<order>-1`, `<order>-2`, and `<order>-X1` for exchanges. Back orders and replacements never overwrite a shipped order. The order is found through a sanctioned lookup by key, then its contract context is set.
5. **Rate limits:** sends are batched, honour `X-Rate-Limit-Reset`, and resume next minute.
6. **"Delivered" for the windows** is a computed date (tracking, or shipped + 14 days). It is not a state change, unless tracking confirms delivery.
