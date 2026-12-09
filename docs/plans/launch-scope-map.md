# Launch scope map: the whole product

The portal is a **complete B2B ecommerce platform**: products, orders, payments, invoices and delivery. Its difference is that each contract's setup decides who sees what, the price, who pays for each line, approvals and the delivery address. The contract engine sits on top of the shop; it does not replace it.

This map lists every part that must work on launch day (10 January 2027), by who uses it, and the task that builds it. **Gap** means no task covers it yet. Check this map at the start and end of every task.

Status on 10 December 2026: 31 days to launch.

## 1. Foundations

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Contracts, contract scope (client separation), audit trail | everyone | 5 | Done |
| Sign-in for staff and clients, app MFA, step-up codes, invitations | everyone | 3 | Built, in review (#8) |
| Staff roles, two-super-admin floor, restore grants | SU staff | 4A | Built, waiting for the final Codex review (#11) |
| Client memberships, client roles, client invitations | client admins | 4B | Planned |
| Branding per contract (logo, colours, `/c/{key}`, branded emails) | clients | 7 | Plan approved (#9) |
| Speed rules, R2 storage | everyone | 10 | In review (#10) |
| Deploy script, cron and queues, failed-job and backlog alerts, daily health check, backups | SU super admin | **Gap** | Rules in AGENTS.md; nothing built |

## 2. Contract engine (what makes us different)

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Contract builder: parts, blocks, fields; check and publish | SU staff | 8 | Plan (#12): **stores the setup only** |
| Account tree: main account, branches, managers, sub-agents | SU staff, client admins | 4B and 8 | Partly planned |
| Catalogue per contract: which products and variants, contract prices | SU staff | 6A | Plan in review (#6) |
| Allowance ledger: yearly allowance per person, reserve at order, release on cancel, refund back | employees, admins | **Gap** | Block exists in 8; nothing acts on it |
| Who pays per line: allowance, employee card, or split | employees | 6B (price stage only) | **Gap** for the payer split |
| Approvals: over-allowance and manager approval chains | branch and client admins | **Gap** | |
| Delivery rules: home, work site, branch, sub-agent | employees | **Gap** | Block exists in 8 |
| Checkout fields per contract | employees | **Gap** | |
| Contract versions with proof (what applied to each order) | SU staff | **Gap** | |

## 3. Shop (client side)

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Browse the contract catalogue, sizes, images | employees | **Gap** (storefront screens) | |
| Cart with contract pricing | employees | 6B | Planned |
| Checkout: address, fields, payer split, card payment | employees | **Gap** | |
| Ordering for others (admins and sub-agents, bulk) | client admins, sub-agents | **Gap** | |
| My orders, order status, tracking, allowance balance | employees | **Gap** | |
| Approvals inbox | branch and client admins | **Gap** | |
| Client admin views: their people, orders, spend (see down, never sideways) | client admins | **Gap** | |

## 4. Money

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Stripe card payments, verified and idempotent webhooks, payment states | employees | **Gap** | Rules in AGENTS.md |
| Refunds: card refunds and allowance refunds | SU staff | **Gap** | |
| Employer invoices for allowance-funded lines, per invoice period; record payment | SU accounts, client admins | **Gap** | |
| Employee tax receipts (GST), numbering, PDF | employees | **Gap** | |
| Xero export | SU accounts | **Gap** (could follow launch) | |

## 5. Back office (SU staff, after setup)

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Orders desk across all contracts: filters (contract, branch, person, payer, status, date), the order page (who, approvals, payer split, delivery), status changes, notes, CSV export | SU staff | **Gap**: proposed 11A | Lunar's order screens exist, locked in 4A |
| Order changes: cancel, edit lines, returns and exchanges | SU staff | **Gap** | |
| People directory across contracts: contract, branch, role, last sign-in, orders, allowance | SU staff | **Gap**: proposed 11A | |
| Global search: order number, email, name | SU staff | **Gap**: proposed 11A | |
| Products, variants, images and stock screens (Lunar's, made audited) | SU staff | **Gap** | Locked in 4A |
| Dashboards: all contracts and per contract | SU staff | **Gap**: proposed 11B | |
| Reports: spend by contract, branch, person; allowance use; exports | SU staff, client admins | **Gap**: proposed 11B | |
| Activity log viewer, tiered (see down, never sideways) | SU staff, client admins | **Gap** | Audit rows are already written |
| Recycle bin and restore (step-up), point-in-time recovery | SU super admin | **Gap** | Gate built in 4A |

## 6. Delivery and messages

| Part | Who | Task | Status |
| --- | --- | --- | --- |
| Send orders to ShipStation; Australia Post tracking back | SU staff | **Gap** | Sandbox only until go-live |
| Partial shipments, back orders | SU staff | **Gap** | |
| Emails: order confirmation, approval request and result, shipped with tracking, invoice, receipt (branded per contract) | everyone | **Gap** (7 covers the branding only) | |

## What this means

- **About 30 parts have no task.** Most of the shop, money, back office and delivery is still to plan. That is the bulk of an ecommerce platform.
- **Lunar already covers much of the core** (orders, order lines, transactions, customers, stock, tax), so many gaps mean "open and extend Lunar's part, contract-aware", not "build from scratch".
- **31 days is tight for all of it.** The owner needs to choose:
  - what is required on day one;
  - what can follow within weeks of launch (likely: Xero export, partial shipments, advanced reports).
- **Proposed order:**
  1. Finish the foundations in review (3, 4, 6A).
  2. Build the shop flow end to end: storefront, cart, checkout, Stripe, allowance ledger, payer split, approvals.
  3. Orders desk and people directory.
  4. Invoices and receipts.
  5. Emails.
  6. ShipStation.
  7. Dashboards and reports.
  8. Deploy and operations, before go-live.
  9. Load test.

## One master task list

Each branch carries its own copy of `TASKS.md`, so no copy shows the whole product. This map lives on `main` as the master list. Task branches link to it.
