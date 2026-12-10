# Task 12A build notes

Deviations from, and choices left open by, the approved plan (`docs/plans/task-12a-allowances.md` on `claude/allowances`).

1. **Order lines are a port.** `App\Allowances\OrderLines` (lock the order row, line facts, shipped counts, `coverUnits`) is what 13A implements. Until then `NoOrderLines` is bound: no line exists, so reserve, release, return and cover refuse. Tests use `Tests\Support\StubOrderLines` over a stub table. `order_line_id` has no foreign key yet; `unit_no ≤ quantity` and per-line counts are checked in code under the order lock until 13A adds them in the database.
2. **Refund requests (14) and the invoice line (15)** are not built. Cover calls `OrderLines::coverUnits()` in the same transaction, which writes the refund request and moves the units to the employer. If it throws, nothing is covered (scenario 8's synchronous part). The failed-refund alert and alternative refund belong to 14.
3. **Retroactive policy column omitted.** The owner decision makes cover a staff action under the default forward-only policy, so nothing would read it (YAGNI). Settings hold reset basis, anchor date, period and cover window.
4. **"Individual adjustment first"** is the `adjust` ledger entry on top of the resolved rule, not an override of it.
5. **Starter vs replacement:** the starter grant uses the best starter rule, falling back to the best each-period (replacement) rule; resets use replacement rules.
6. **Publishing = saving a group's rules.** `AllowanceRules::saveRules()` refuses an ambiguous set; `assertPublishable()` is there for task 8's contract publish.
7. **Person details** (`started_on`, `department`, `employment_type`, `job_role`) are new nullable columns on `contract_user`. Nothing writes the last three yet (task 8 / 11A). `started_on` is set when the allowance starts.
8. **Daily job also starts missing accounts** (people activated before 12A, or groups added later), so a new group reaches everyone.
9. **Adjustment end with zero unused:** nothing is posted, and the next daily run checks it again until the next reset (an expiry, once posted, is unique per adjustment).
10. **Staff screens** are three pages under "Allowances" in the staff panel, choosing the contract with `?contract=` (locked for the page's life). Task 8 (contract page) and 11A (people directory) will host them; the services stay the same. The pages are excluded from Shield's page permissions and check `Update:Contract` / `Adjust:Allowance` themselves; `StaffPanelAccess` allows their routes.
11. **New staff permissions** `Update:Contract` and `Adjust:Allowance` are action-only (`StaffPermissions::ACTION_ONLY`) until their resources exist. The SU "assigned contracts" scope doesn't exist yet, so staff with the permission reach every contract.
12. **New folder `app/Allowances`** holds the services, like `app/Lunar/Cart`.
13. **Contract version (12C)** is a nullable column, left empty until 12C.
14. **A line is reserved whole.** `reserveLines` refuses part of a line and the same line twice in one call (12B splits payers into separate lines), so the per-line release and return counts always match the reserves. A line with any released or returned unit can't be reserved again.
15. **One approved request covers at most the units it approved.** `cover()` locks the request row and counts the covers already posted under it.

## Required in 13A and 16

- **13A:** a foreign key on `allowance_entries.order_line_id` to the real order lines table.
- **13A:** a composite same-contract foreign key on `allowance_adjustment_requests.order_line_id`, and a check when the request is made that the line belongs to that person and was paid by card.
- **13A:** database checks that `unit_no <= quantity` of its line, and that the released and returned counts per line never exceed the line's units.
- **13A and 16, partial covers:** a partly covered line stays "paid by person"; `returnUnit` is told which unit came back (covered or paid), so a return never refunds both the money and the allowance (scenario 7).
- **13A (with 14 and 15):** `coverUnits` writes the refund request (task 14) and the invoice line (task 15), with a database trigger that checks the total.
