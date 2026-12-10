# Launch scope map: the whole product

The portal is a **complete B2B ecommerce platform**: products, orders, payments, invoices and delivery. Its difference is that each contract's setup decides who sees what, the price, who pays for each line, approvals and the delivery address. The contract engine sits on top of the shop; it does not replace it.

This map lists every part that must work on launch day (10 January 2027), by who uses it, and the task that builds it. **Gap** means no task covers it yet. Check this map at the start and end of every task.

Status on 10 December 2026: 31 days to launch. Owner decision: everything ships on launch day.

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

## Decision (owner, 10 December 2026)

**Every module must work on launch day.** Nothing is deferred: the whole product is ready on 10 January 2027.

## Tasks for every gap

| # | Task | Covers |
| --- | --- | --- |
| 11A | Orders desk, people directory, global search | Back office |
| 11B | Dashboards, reports and exports, tiered activity log viewer | Back office |
| 12A | Allowance ledger: reserve, release, refund back, yearly reset | Contract engine |
| 12B | Payer split per line, approval chains (over-allowance, manager) | Contract engine |
| 12C | Delivery rules, checkout fields, contract version recorded on each order | Contract engine |
| 12D | People's addresses (the person, admins above them, staff), the add-your-address prompt, address suggestions everywhere | Contract engine, shop |
| 13A | Storefront: catalogue, product page, cart screens (6B pricing), checkout | Shop |
| 13B | Ordering for others (admins, sub-agents, bulk), my orders, approvals inbox, client admin views | Shop |
| 14 | Stripe payments, verified idempotent webhooks, refunds (card and allowance) | Money |
| 15 | Employer invoices per period, recording payment, employee GST receipts, PDFs (Xero parked for version 2) | Money |
| 16 | Order changes (cancel, edit, returns, exchanges), ShipStation, Australia Post tracking, partial shipments, back orders | Back office, delivery |
| 17 | Emails: order confirmation, approval request and result, shipped, invoice, receipt; branded per contract | Messages |
| 18 | Staff catalogue screens: Lunar products, variants, images, stock (audited, opened one by one) | Catalogue |
| 19 | Recycle bin, restore with step-up, point-in-time recovery | Safety |
| 20 | Deploy script, cron and queues, alerts, daily health check, backups, load test, go-live rehearsal | Operations |

## Schedule (31 days)

Streams run side by side. Each task gets a short plan, then a Claude review, the build and tests, a Claude review, and one Codex review.

| Dates | Stream A (engine and money) | Stream B (shop) | Stream C (back office and operations) |
| --- | --- | --- | --- |
| 10–14 Dec | Finish 4A and 4B, 6A, 3 | 7 branding, 8 builder | 18 staff catalogue screens |
| 15–21 Dec | 12A allowances, 12B payer and approvals | 6B cart pricing, 13A storefront | 11A orders desk and people |
| 22–28 Dec | 14 Stripe and refunds, 12C delivery and checkout fields | 13B my orders, approvals, admin views | 16 order changes and ShipStation, 17 emails |
| 29 Dec – 3 Jan | 15 invoices and receipts | Fixes from end-to-end runs | 11B dashboards and reports, 19 restore |
| 4–7 Jan | **Feature freeze.** End-to-end test of every contract type (Aeralife-style, SimplyHelp-style, Manor Court-style), load test | | 20 deploy rehearsal on cPanel |
| 8–10 Jan | Fixes only, go-live | | |

## Risks the owner should know

- **The schedule is tight.** It holds only if three streams run in parallel and reviews keep pace.
- **Codex has no credits.** Every pull request needs Codex's approval to merge (AGENTS.md). Without credits, about 20 pull requests will be waiting at once by January. Topping up the credits, or a written exception from the owner, is needed this week.
- **Still unknown:** cPanel access and server details (PHP version, cron, shared hosting or own server). Task 20 needs them by 20 December.
- **Live services:** ShipStation, Australia Post, Stripe live mode and Xero accounts stay read-only and sandboxed until go-live; the owner sets up their sandbox or test keys.

## Milestones

The day-by-day plan is in `milestones.md`.

## One master task list

Each branch carries its own copy of `TASKS.md`, so no copy shows the whole product. This map lives on `main` as the master list. Task branches link to it.

## Gaps found by the Fable business review (10 December 2026)

Each gap is assigned to an existing task, so its builder covers it. Rows marked **owner** wait for the owner's answer.

| Gap | Goes into | Notes |
| --- | --- | --- |
| Bulk loading of employees (CSV: name, email, branch, role, allowance details, start date) with batched invitations | **4B follow-up, built with 13B** | Contracts reach about 1,500 people, so invitations can't be one at a time |
| Leavers: deactivating someone cancels their open, unshipped orders (allowance released, card lines refunded) | **11A** (uses 12B side exits) | The ex-employee's history stays read-only |
| Contract end: ordering stops on the end date, a final invoice is raised, history becomes read-only, then archived (task 19) | **15 + 19** | Archive, never delete (owner) |
| Freight: who pays delivery, per contract (free, employer, employee, flat or by weight) | **12C follow-up** | **owner:** does any contract charge freight? |
| Minimum and maximum quantity per item and per order, beyond allowance units | **12C follow-up** (contract rules) | |
| Embroidery and logos: lead time, price, no returns on decorated items | **18 + 16** | **owner:** is anything decorated to order? |
| Terms and privacy: accept at first sign-in, a privacy page, employee-data retention period | **13A** (acceptance) **+ 19** (retention) | Retention period needs owner sign-off before go-live |
| Support: help page and a contact per contract | **13A** (storefront footer) | |
| Admin training and a staff guide | **20** (`docs/` runbook and guide) | |
| Application error tracking | **20** | Free option only: Laravel's log, mailed by health checks; no paid service |
| eParcel labels and daily manifest | **16** | Through ShipStation |
| Stale docs: task 15 header still lists Xero; the design's host says Laravel Cloud | Lead fixes now | AGENTS.md (cPanel) wins |
| Moving off the Aeralife portal | **Decided (owner, 10 Dec 2026): no migration** | Existing contracts are not moved. Instead, task A1 rebuilds and tests every one of them |

**Can wait until after launch:** size guide tool, an accessibility audit, overdue-invoice reminders, low-allowance emails, Xero, and holding stock while items sit in a cart.

**Cuts suggested by the review (not taken):** the owner requires every module working at launch, so nothing is cut. If the 27 December checkpoint slips, these would be considered first: point-in-time screens in 19, extra dashboards in 11B, the k6 load test, bulk approve in 13B, exchanges in 16, and global search in 11A.

## Task A1: Acceptance testing with every existing contract (owner, 10 December 2026)

**Owner's words:** "we are not going to migrate existing contracts to this portal but we will extensively test it in real time with all existing contracts and it has to satisfy everything."

- **What:** in staging, rebuild **every current contract** with the contract builder:
  - its products and prices;
  - who pays;
  - allowances and resets;
  - approvals;
  - delivery and checkout fields;
  - roles, branches and sub-agents.

  Then run its real journeys end to end:
  - invite;
  - order: allowance, card, mixed, ordering for others;
  - approve or reject;
  - pay;
  - ship (ShipStation sandbox);
  - return, exchange or cover;
  - refund (Stripe test mode);
  - invoice;
  - reports;
  - contract end.

  Use synthetic people only. No real customer data goes into staging.
- **Pass rule:** every rule each contract has today works in the new portal, or is written down as a gap and fixed before go-live. Nothing is left as "close enough".
- **Source of the rules:** the current Aeralife portal, **read-only** (rulebook rule 9). An agent records each contract's settings in `docs/acceptance/<contract>.md` (no personal data) before rebuilding it.
- **Automation:** each contract's rule sheet becomes an automated end-to-end acceptance test, so it is checked again on every release.
- **When:** contract sheets are written as soon as read-only access exists. Rebuilds start once 13A, 14, 15 and 16 are on staging. **All contracts pass before go-live.**
- **Owner action:** read-only Aeralife admin access, or an export of each contract's settings. This is needed now, because it is on the critical path.
