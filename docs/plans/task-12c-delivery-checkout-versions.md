# Task 12C: Delivery rules, checkout fields and contract versions

**Goal:**
- every order goes to the place its contract allows;
- it collects the extra details its contract asks for;
- it keeps the exact contract rules it was placed under.

This follows the approved design ("Contract versions", "Time windows as settings") and the task 8 blocks.

**Packages:** none needed. This uses Lunar's order addresses and our contract parts. A package search found nothing reliable for per-contract checkout fields; they're stored as validated JSON on our own order record.

## Delivery rules

- **Where an order can go,** from the Delivery block (task 8):
  - the person's branch or site (the account's address);
  - the sub-agent's own address;
  - the person's own address (12D; home delivery, off by default).

  A contract may allow several. The first allowed one is the default.
- **One `DeliveryRules` service** returns the addresses a person may choose at checkout. Checkout (13A) and order edits (16) use it.
  - The server refuses any address not on that list. The browser never decides.
  - Ordering for someone else (13B) ships to the **wearer's** allowed address, or to the sub-agent, depending on the contract.
- **The order stores a copy** of the delivery address in Lunar's `lunar_order_addresses`, with recipient, phone and instructions. Later edits to the source address never change it.
- **Accounts get an address:** branches, sites and sub-agents. These use the same address fields and suggestions as 12D.

## Checkout fields

- **The custom fields block** (task 8) is stored as a list on the published contract version. Each field has a label, a type, who fills it in, where it shows, and whether it is required. For example: "Cost centre", "Purchase order number", "Employee ID".
- **At checkout,** fields filled in by "the person ordering" appear as form inputs.
- **Validation is built on the server** from the stored definition: type, required, maximum length 200, choices from the stored list only.
- **The values are saved on `order_details`:** our record, one per Lunar order, `BelongsToContract`, audited. It holds `contract_version_id`, `checkout_fields` (JSON of label and value) and the buyer, wearer and payer IDs from 12B.
- **Where they show:** the order page (staff and client), the packing slip (16) and the invoice (15), each where the field's settings say.
- **Output is always escaped.** Labels and values are plain text only, so a field can never inject markup.

## Contract versions

- **Publishing a contract** (task 8, Check and publish) freezes its parts as a **contract version**:
  - `contract_versions` table: `contract_id`, version number, effective-from date (Australia/Sydney), published by, published at, a JSON snapshot of every part.
  - Add-only: the app's database user can't UPDATE or DELETE rows. Audited.
- **The live version** is the newest one whose effective-from date has passed. A new version can be scheduled for a future date.
- **Every order stores the version** it was placed under. Approval (12B), back orders, returns (16) and invoices (15) all read the order's version, not the current one.
- **Allowance changes on publish:** the publisher picks "from next reset" (default) or "apply now". "Apply now" posts `adjust` entries dated at the effective date, with reason "contract vN" (12A).
- **The prices on an order** are copied onto its lines at submission (12B), so a later price change never alters it.

## Time windows (settings, per contract version)

| Window | Default |
| --- | --- |
| Order edit window | Starts at submission; closes at dispatch or when it runs out, whichever comes first |
| Return or exchange window | Counted from delivery |
| Approval expiry | 14 days |
| Cover window | 60 days from delivery |

All windows are computed in Australia/Sydney time and stored in UTC.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| Shipping to an address the contract doesn't allow | Server-side allow-list from `DeliveryRules`. A test posts a forged address ID. |
| A checkout field used for script injection | Plain text only, always escaped. A test uses a `<script>` label and value. |
| A published version edited later | Add-only table. A test shows UPDATE and DELETE are refused at the database. |
| An order judged by today's rules instead of its own | Every reader takes the order's stored version. A test publishes v2 mid-approval and v1's rules still apply. |
| Another contract's address or version used | `BelongsToContract` and composite foreign keys; two-client tests. |

## Tests

- Each delivery choice: allowed and refused.
- Ordering for others: the wearer's address.
- Each field type: required and optional, plus a forged extra field, which is ignored.
- Versions: scheduling, the live-version choice, "apply now" against "from next reset", and the order keeping its version through approval.
- Two-client tests for every table.

## Depends on

- 8: the blocks.
- 12A and 12B.
- 12D: addresses.
- 13A: the checkout screen.

## Revision 1 (interim plan review, accepted)

- **"Apply now" for a future-dated version:** its `adjust` entries are posted by the daily job **when the version goes live**, not at publish. The 12A balance sums every entry, so posting early would count them straight away.
