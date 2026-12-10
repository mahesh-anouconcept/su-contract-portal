# Milestones: 10 December 2026 to launch on 10 January 2027

The day-by-day plan to ship the whole product (see `launch-scope-map.md`). **Plan everything first, then build in three parallel streams.** Tick each line when it is done. The lead updates this file at the end of every day, and reports to the owner at each weekly checkpoint.

"Done" means built, tests green and the Claude review approved. Merging also needs the final Codex review and the owner's OK, so pull requests can be done before they are merged.

Streams: **A**, engine and money; **B**, shop; **C**, back office and operations.

## Week 1 (Thu 10 – Sun 13 Dec): plan everything

Every task gets a short plan (what, who, what could go wrong, tests) and a Claude review before any new building starts. This lets three streams build without waiting on each other.

- [x] **Thu 10:** milestones agreed; plans for 4B (client memberships and roles), 12A (allowance ledger), 12B (payer split and approvals). **Done**, and ahead: 4B built (PR #17, 330 tests green; its interim review is running). 12A and 12B plans have had three review rounds (PRs #15 and #16).
- [x] **Fri 11:** plans for 12C (delivery, checkout fields, contract versions; 12D addresses plan already written), 13A (storefront and checkout), 13B (my orders, ordering for others, approvals inbox, client admin views), 14 (Stripe and refunds). **Done on Thu 10** (PRs #18 and #19; reviewed in two rounds).
- [x] **Sat 12:** plans for 11A (orders desk, people, search), 11B (dashboards, reports, activity log), 15 (invoices and receipts), 16 (order changes, ShipStation, tracking). **Done on Thu 10** (PR #20, reviewed; Xero parked for version 2).
- [x] **Sun 13:** plans for 17 (emails), 18 (staff catalogue screens), 19 (recycle bin and restore), 20 (deploy, operations, load test). Claude takes over 6A from Codex (Codex is out). Plans **done on Thu 10** (PR #21, reviewed). 6A takeover still to do.
- [ ] **Checkpoint 1 (Sun 13):** every plan written and reviewed; 4A done; data model checked across all plans (orders, ledger, invoices) so the tasks fit together.

## Week 2 (Mon 14 – Sun 20 Dec): foundations and the engine

- [ ] **Mon 14:** A: 6A build (Lunar adoption). B: 7 branding build. C: 4B build starts.
- [ ] **Tue 15:** A: 6A done. B: 7 done. C: 4B continues.
- [ ] **Wed 16:** A: 12A allowance ledger. B: 6B cart pricing. C: 4B done.
- [ ] **Thu 17:** A: 12A done. B: 6B done; 8 contract builder starts. C: 18 staff catalogue screens.
- [ ] **Fri 18:** A: 12B payer split and approvals. B: 8 continues. C: 18 done; 11A orders desk starts.
- [ ] **Sat 19:** A: 12B continues. B: 8 done. C: 11A continues.
- [ ] **Sun 20:** A: 12B done. B: 13A storefront starts. C: 11A done.
- [ ] **Checkpoint 2 (Sun 20):** an order can be priced and approved by contract rules (no payment yet); staff can see orders and people. **Owner deadline: cPanel access and server details.**

## Week 3 (Mon 21 – Sun 27 Dec): shop, payments and delivery

- [ ] **Mon 21:** A: 14 Stripe starts. B: 13A continues. C: 16 order changes and ShipStation start.
- [ ] **Tue 22:** A: 14 continues (webhooks, refunds). B: 13A done (catalogue, cart, checkout). C: 16 continues.
- [ ] **Wed 23:** A: 14 done. B: 13B starts. C: 16 continues (tracking, partial shipments).
- [ ] **Thu 24:** A: 12C delivery, checkout fields, contract versions. B: 13B continues. C: 16 done.
- [ ] **Fri 25:** A: 12C done; 12D addresses and suggestions. B: 13B continues. C: 17 emails start.
- [ ] **Sat 26:** A: 15 invoices starts. B: 13B done. C: 17 done.
- [ ] **Sun 27:** A: 15 continues. B: first end-to-end run per contract type, with fixes. C: 10 speed rules in place.
- [ ] **Checkpoint 3 (Sun 27):** an employee can order, pay by card or allowance, and get a confirmation email; staff can ship it and track it.

## Week 4 (Mon 28 Dec – Sun 3 Jan): money, reports, safety, operations

- [ ] **Mon 28:** A: 15 continues (employer invoices, recording payment). B: fixes from the end-to-end run. C: 11B dashboards and reports start.
- [ ] **Tue 29:** A: 15 continues (GST receipts, PDFs). B: client admin views polished. C: 11B continues (activity log viewer).
- [ ] **Wed 30:** A: 15 done (with the Xero export). B: fixes. C: 11B done.
- [ ] **Thu 31:** A: 19 recycle bin and restore. B: fixes. C: 20 deploy script, cron and queues.
- [ ] **Fri 1 Jan:** A: 19 done. C: 20 alerts, health check, backups.
- [ ] **Sat 2:** C: 20 done; staging deploy on cPanel.
- [ ] **Sun 3:** **Feature freeze.** Every task done.
- [ ] **Checkpoint 4 (Sun 3):** the whole product is on staging.

## Week 5 (Mon 4 – Sun 10 Jan): prove it, then go live

- [ ] **Mon 4:** end-to-end test of an Aeralife-style contract (employee self-order, allowances, card for extras, home delivery).
- [ ] **Tue 5:** end-to-end tests of a SimplyHelp-style contract (sub-agents, bulk orders, sub-agent isolation) and a Manor Court-style contract (employer pays, work site delivery).
- [ ] **Wed 6:** load test; security pass (every role refused where it should be, two-client tests across every module).
- [ ] **Thu 7:** go-live rehearsal on cPanel: backup, deploy, migrate, smoke test, rollback drill.
- [ ] **Fri 8:** fixes only. All pull requests merged (Codex reviews and owner OK).
- [ ] **Sat 9:** final check with the owner; live Stripe, ShipStation and Australia Post keys set.
- [ ] **Sun 10:** **go live.**

## Owner deadlines (blockers)

| By | What |
| --- | --- |
| Sun 20 Dec | cPanel access and server details (PHP version, cron, shared hosting or own server) |
| Mon 21 Dec | Stripe test keys, ShipStation and Australia Post sandbox access |
| Sat 9 Jan | Live keys for Stripe, ShipStation and Australia Post |

## How we stay on time

- **One task per stream at a time.** Routine screens are built by Sonnet subagents and security-critical code by the lead (Opus). The lead integrates.
- **The end of each day:**
  - tick this file;
  - update `TASKS.md` and the pull request checklists;
  - push.
- **Nobody waits for an absent agent (owner, 10 December).** If Codex is out, Claude builds and reviews (interim review) and work goes on in stacked pull requests. Codex reviews the waiting pull requests when it is back, oldest first, then they merge in order.
- **Slipping:** if a day slips, the owner hears that day, with what moves and why. The freeze date (3 January) does not move.

- **Acceptance (task A1):** every existing contract is rebuilt on staging and passes its journeys before go-live. Rule sheets are written as soon as read-only Aeralife access exists.
