# Task 19 build notes: recycle bin and restore

Plan: `docs/plans/task-19-recycle-bin-restore.md` on `claude/ops-plans`, with Revision 1. This file lists what was built, and where the build differs from the plan.

## Built

- **Migration `2026_12_10_090000_add_recycle_bin_soft_deletes`:** `deleted_at` on accounts, client roles, memberships (`contract_user`), invitations, contract products and contract product variants. `archived_from` and `archived_at` on contracts. Partial unique indexes (`where deleted_at is null`) for role names, one membership per person, the one live main admin, and the one open invitation.
- **`App\Restore\RecycleBin`:** staff and client restore, preview and rebuild from audit, contract archive and archive restore. Step-up target is `morph_class:id`. Actions are `restore`, `rebuild-audit`, `delete-contract` and `restore-archive`.
- **`Recoverable` and `RecycleBinRecord`:** per-model label, parent checks, restore checks, restore preparation, rebuild allow-list and rules.
- **`MoneyRecord` and `RefusesDeletion`:** money and ledger rows refuse every delete. Contracts use `RefusesDeletion` too (archived, never deleted).
- **Screens:** staff `RecycleBinPage` (list, restore, rebuild from audit, archive, archive restore, client restore) and client `RecycleBinPage`.
- **Architecture tests:** every contract-owned model is recoverable, a money record, or named as not handled; permanent deletes are banned in `app/`.

## Deviations and open points

1. **Staff reader (11A) does not exist on this branch.** Revision 1 point 2 limits staff to the contracts each person may access. Here every staff member passing `restore.any` reaches every contract, as the gate itself does today. When 11A adds its staff reader, it must add its contract-access check in all of these places: `RecycleBin::inRecordsContract()`, `archiveContract()`, `restoreArchivedContract()`, the contract filter options in the staff `RecycleBinPage::table()`, and `RecycleBinPage::bindContract()`. The archive pair and the page lists also cross contracts.
2. **One unscoped read.** `inRecordsContract()` reads the record's stored `contract_id` with a query-builder lookup by key (no Eloquent scope bypass), then reads the record again inside the contract scope under a row lock. `withoutGlobalScope` is not used. Only the soft-delete filter is lifted, in `AuditedWrites::lockedCurrentRow` and the `onlyTrashed()` and `withTrashed()` reads.
3. **Permanent delete (`force-delete`) is not built.** The task scope does not list it. The plan's step 7 (a super admin deletes one record for good, with a code and a typed reason) is still open. Code is banned from calling `forceDelete` until it is reviewed.
4. **"Who deleted it, when, and why":** who and when come from the audit row. There is no "why" yet, because no delete button asks for a reason.
5. **Memberships and invitations deleted:** no screen deletes them yet; the recycle bin handles them when one does. A deleted person can't sign in (`ClientMembership` reads through the soft-delete filter).
6. **Prices, carts, cart lines and customer groups** are not soft-deleted by this task. A price is a catalogue price, not a ledger row, so it is not a `MoneyRecord`; its changes stay audited, and corrections to ledger money are new entries. Carts are scratch data that Lunar already soft deletes. They are named in the architecture test.
7. **Catalogue selections keep a full unique key** (`contract_id, product_id` and `contract_id, product_variant_id`), because composite foreign keys point at them. A partial index cannot be a foreign key target. A deleted selection blocks adding the same item again, so the answer is to restore it.
8. **Rebuild allow-list is deliberately small:** accounts (`name`) and roles (`name`). `who_orders` is left out because it decides who may order, which is an access setting. People, invitations and catalogue selections have none. Relation fields (such as an account's parent) are left out because they change who sees whom. A model that adds one must validate it with `SameContract`.
9. **`StaffPanelAccess`:** the route `pages.recycle-bin` is added to the routes reachable with MFA. The page itself checks `restore.any`.
10. **Step-up replay window:** a code confirmed for a restore is valid for 5 minutes and is burned only if the restore later fails on an unexpected database error. Every refusal (deleted parent, clash with a live record or live person, bad level, rebuild name clash) happens before the code is spent, so the person keeps it.
- **Shield config:** `RecycleBinPage` is added to `config/filament-shield.php` page exclusions, so no stored `View:RecycleBinPage` permission exists. Access is the `restore.any` gate only.

## Final-review fixes

- **Step-up brute force:** code window narrowed to 1 (current step and one either side). 5 failures in 15 minutes lock step-up for that guard and person for 15 minutes, even for a right code. 10 failures in an hour advance the person's `session_version` (every session ends on its next request) and log at critical level. No ops or alert mail exists on this branch, so the super admin alert is the critical log entry only; the alerts task must turn it into mail. Every grant, refusal, lock and sign-out writes an audit row (never the code). Tests use a clocked Google2FA (`tests/Pest.php`), and the `stepUp()`, `staffCode()` and `clientCode()` helpers move the test clock on instead of using future codes.
- **Restore grant gap:** `StaffAccounts::change` and `StaffRoles::applyRoles` refuse any change to a grant holder unless the actor is an active super admin. Deactivation ends the grant through `RestoreGrants::revokeForDeactivation` (audited).
- **Closed contracts:** `RecycleBin::inRecordsContract` refuses archived ("restore the archive first") and ended contracts, for restore, preview and rebuild.
- **Restore audit values:** `RestoreAuditValues` hands the before and after values to the `restored` audit row (`deleted_at` and each field `prepareRestore` changes).
- **Preview:** the rebuild preview reads without row or staff-access locks.
