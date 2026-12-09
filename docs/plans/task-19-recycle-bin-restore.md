# Task 19: Recycle bin and restore

**Goal:** nothing a person deletes is lost. Client-owned records are soft deleted, listed in a recycle bin, and restored only by the right people with a fresh one-time code. A record can also be rebuilt from its audit rows.

**Who uses it:** super admins, staff holding an audited restore grant, and a client main admin with `can_restore` (own contract only).

**Packages:** none. Laravel `SoftDeletes` and our audit log (`owen-it/laravel-auditing`).

## Behaviour

1. **Soft delete:** every client-owned model (those with `contract_id`) gets `deleted_at` through a new migration (merged migrations are never edited). Deleting never removes a row. Deletes are audited with before and after values.
2. **Recycle bin screens:**
   - **Staff panel:** all contracts, filterable by contract and type. Shows who deleted it, when, and why.
   - **Client panel:** only the main admin with `can_restore`, only their own contract.
3. **Who may restore:**
   - Staff: only through the existing `restore.any` gate (4A): super admins, plus staff holding an audited restore grant.
   - A client main admin with `can_restore`: only inside their own contract, checked again on the record.
   - Nobody else. A restore permission is never stored as a normal Shield permission (4A).
4. **Every restore needs a fresh one-time code:** `StepUp::consume` with action `restore` and the record as target. A code is used once and bound to that record. The restore is audited, and the contract context is checked before the record loads.
5. **Restore checks the whole picture:** a restored record whose parent is still deleted, or whose related records are in another contract, is refused with a clear message. It restores the parent first, or not at all.
6. **Point-in-time recovery:** a staff action "Rebuild from audit" on a record's history. It shows the record as of a chosen time, built from audit before and after values, and the user confirms, with a fresh code. It writes a new audited change; it never edits history. The audit table stays append-only.
7. **Nothing is deleted automatically.** There is no purge job. Permanent deletion is a super admin decision, one record at a time, with a fresh code and a typed reason, and it is audited.
8. **Contract deletion and archive restore** (staff panel) are serious actions. Each needs `restore.any` and a fresh code. Deleting a contract hides it and its data; it removes nothing.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| A client restores another contract's record | Contract scope applies to trashed queries; ownership checked again on restore; two-client test by ID |
| A reused or stale code restores a record | `StepUp::consume` is single use and bound to action and target; tests reuse a code and use it for another record |
| A restore breaks money (an order, an allowance entry, an invoice) | Money and ledger rows are never restored by this screen; they are corrected by compensating entries (12A, 14) |
| Trashed records leak into lists, reports or search | The soft delete scope is on by default; a test checks each list |
| `withTrashed()` used to bypass the contract scope | The recycle bin builds on the same contract scope; review checklist item; test |
| A rebuild-from-audit writes bad data | It runs through the model and its Form Request rules, and is audited |

## Tests

- Soft delete and restore for each client-owned model, with audit rows.
- **Must be refused, both directions:** super admin and a granted staff user succeed; staff without a grant, a client main admin without `can_restore`, and every other role are refused (403 or 404). A client main admin with `can_restore` succeeds in their own contract only.
- **Two-client:** a contract A admin cannot list, view or restore contract B's trashed record by ID.
- A restore without a code, with a wrong code, or with a used code is refused.
- Parent-still-deleted and cross-contract relations are refused.
- Rebuild from audit gives the expected values and writes a new audit row.
- Contract deletion and archive restore need a fresh code.

## Depends on

- 4A (`restore.any`, `StepUp`), 4B (client `can_restore`), audit log, every task that adds a client-owned model (the soft delete migration lists them).

## Owner actions

- Confirm who gets restore grants and `can_restore` by 4 January.

## Revision 1 (interim plan review: blocking points accepted)

1. **Codes are bound to the exact record:**
   - The step-up target is `morph_class:id`, so a code for Address #7 can't restore Membership #7.
   - Separate actions: `restore`, `rebuild-audit`, `force-delete`, `delete-contract`, `restore-archive`.
   - A test uses a code confirmed for one record type on another, and it is refused.
2. **Staff reach other contracts only through 11A's staff reader:**
   - The reader is limited to the contracts each staff member may access.
   - **A restore:** load the record, set `ContractContext` from its stored `contract_id`, then re-read it inside that scope in a locked transaction.
   - **A client restore:** re-read `can_restore`, main-admin status and the contract inside the transaction. Step-up runs on the client guard.
   - No `withoutGlobalScopes` anywhere.
3. **Parents and records that carry access:**
   - **A deleted parent:** restoring a child is **refused**. Restore the parent first, with its own code.
   - **Memberships come back deactivated.** Their role is re-checked against the ceiling and the restorer's level, `can_restore` and restore grants are cleared, and pending invitations come back revoked.
   - **Money and ledger rows can't be deleted at all.** Corrections are new entries.
4. **Rebuilding from the audit log is safe:**
   - Each model has an allow-list of fields that can be rebuilt. It never includes `contract_id`, credentials, MFA or tokens, access flags, or money.
   - Values are validated with the model's rules, plus the same-contract relation rule, inside the record's contract.
   - Gated by `restore.any` plus a fresh code.
   - Audit rows are read only through the scoped record, never looked up by audit id.
5. **Soft deletes and unique values:** partial unique indexes (`where deleted_at is null`) for reusable values such as emails and SKUs. A restore that would clash is refused with a clear message.
