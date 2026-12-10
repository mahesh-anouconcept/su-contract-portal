# Leavers (Task 11C)

A person who leaves a client's organisation is marked as a **leaver**. They are signed out, their open orders end, their saved addresses go, and their name and email are removed after a set time. The row stays, so orders, the allowance ledger, refunds and reports keep their history.

## Buttons and rules

| Button or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Mark as leaver (client People list) | Shows the person's open orders and amounts, then marks them as a leaver. They are signed out at once, their open invitation is revoked, and they can't be reactivated or restored from the recycle bin. Orders where they are the wearer and that wait for payment, wait for approval or are approved are cancelled (the allowance is given back and card lines are refunded). Their open allowance requests are declined. Their saved addresses go to the recycle bin | The client says the person has left | A client admin with `people.deactivate`, for a person strictly below their own level, in their own part of the organisation. Never themselves, a peer, a higher person or the main admin | Staff only (Undo leaving). Cancelled orders and removed addresses do not come back | `LeaversTest` (both directions, deactivated and no-MFA actors, other branch, two clients), `LeaverScreensTest` |
| Mark as leaver (staff person page) | The same, for any person including a main admin (so a new main admin can be invited) | Back office changes, or the main admin leaves | Staff with `Leave:Membership` and an authenticator app, in a contract they may see. A hidden contract is a 404 | Undo leaving | `LeaversTest` (staff roles, no MFA, limited staff), `LeaverScreensTest` |
| Undo leaving (staff person page) | Clears the leaving date and who marked it. The person **stays deactivated**: a client admin can then reactivate them. Refused once the name and email are removed, and refused for a main admin when a new main admin exists | A mistake, or the person came back | Staff with `Leave:Membership`. There is no client button | Mark as leaver again | `LeaversTest` (undo), `PersonalDataTest` (refused after removal) |
| Orders with the warehouse | Orders already sent to the warehouse or partly shipped are **not** cancelled. The person page lists them for staff to decide | Goods may already be on their way | Staff who open the person page | Staff cancel or let them ship | `LeaversTest`, `LeaverScreensTest` |
| Orders the leaver placed for others | Kept as they are | Someone else still needs those uniforms | Automatic | n/a | `LeaversTest` |
| Approval re-routing | If a client approval step has nobody left to decide it, it goes to Southern Uniforms, its time starts again, and the staff who may approve are emailed. It scans every open client step in the contract, not only the leaver's orders. A plain Deactivate does the same | An order must never expire because its approver left | Automatic | n/a | `LeaversTest` |
| Reactivate, resend invitation, recycle-bin restore | Refused for a leaver, with a plain reason | A leaver must not get back in by a side door | n/a | Undo leaving first (staff) | `LeaversTest` |
| Remove personal data now (staff person page) | Deletes the person's addresses for good, sets their name to "[removed]", their email to `leaver-{id}@removed.invalid`, and clears their password and app code. Needs a fresh one-time code for this person. Refused while they have an open order, an unfinished refund (a failed refund repaid another way counts as finished) or an unpaid invoice, or while another live membership uses the same sign-in. An invoice is per contract, so it counts for a person when it is a draft, or sent with money still owed, and one of its lines is for an order the person wore or bought. Paid, void, discarded and adjustment-note invoices never block | Deletion requests, and re-hiring with the same email | Staff with `Erase:Membership` and an authenticator app | Not reversible | `PersonalDataTest` |
| Daily purge (`leavers:purge`, 03:45 Sydney) | One job per contract that is not archived. 90 days after the leaving date: the person's addresses are deleted for good. Two years after: the person is de-identified, unless something blocks it (as above). Dates are Sydney dates | Retention decided 11/12/2026 | Automatic | Not reversible. A second run changes nothing | `PersonalDataTest` (day 89 and 90, Sydney time, repeat, blocked, own contract only, job and schedule) |
| "Left dd/mm/yyyy" and "Leavers only" filter | Shown in the client People list and the staff people directory | Find leavers | Same as those lists | n/a | `LeaverScreensTest` |

## How it works

- **One service:** `App\People\Leavers` does Mark and Undo. `App\People\PersonalData` does the removal. Both run in one database transaction with their audit row.
- **Lock order:** the actor and the person, then the person's open allowance requests, then every order that matters (the leaver's open orders and every order with a client step open) in ascending order id, then the first audited write, then every allowance account those orders reserved against, once, in ascending id. This is the order the order actions already use (order, audit chain head, accounts), so a leaver and a cancel can't wait on each other. A test records the lock sequence.
- **Money:** this task computes no amount. Orders end through `OrderExits::leave` (state, release of unshipped allowance through `Allowances::release`, refund requests with the cause `exit:cancelled`, once). A repeat changes nothing.
- **Allowance:** no ledger entry is written for the leaver. Ordering already refuses a deactivated wearer, so the balance is frozen, and the next daily reset expires it.
- **Audit:** the person's own change is audited by owen-it. One explicit `left` row lists the cancelled, warehouse and re-routed orders (numbers only), the declined requests and the address count. The removal writes explicit rows with the contract and field names only, never a name or email, and switches owen-it off for those saves (it would record the old name). The audit chain stays valid because every row is linked on insert.
- **Permanent delete:** the leaver's saved addresses are the one permanent delete in the app (owner decision, 90 days). The architecture test names `app/People/PersonalData.php` as the only exception.
- **Database:** `left_on`, `left_by_type` and `personal_data_removed_at` on `contract_user`. A check keeps `left_on` only on a deactivated person, and `left_by_type` set exactly when `left_on` is.

## Retention (decided by the deputy owner on 11/12/2026; the owner may override)

- Saved addresses: 90 days after the leaving date.
- Name and email: 2 years after the leaving date, and never while the person has an open order, an unfinished refund or an unpaid invoice.
- Order, delivery and invoice records: at least 5 years (Australian tax records). The purge never touches orders, the allowance ledger, refunds or invoices.
- Audit rows are append-only and cannot be redacted. They keep old names, emails and addresses. The privacy notice must say so. Client admins never see audit before and after values.
- **For the owner or a lawyer:** the privacy notice wording, whether the 7-year company-records rule applies instead of 5 years, and each client contract's privacy terms.

## Personal data map

Where a leaver's personal data lives, and what the purge does about it.

| Place | What it holds | Removed by the purge or "Remove now"? | What to do about the rest |
| --- | --- | --- | --- |
| `users` | Name, email, password hash, app code secret and recovery codes | Yes, at 2 years (or now) | n/a |
| `password_reset_tokens` | Reset tokens by email | Yes, deleted with the email | n/a |
| `contract_user` | Branch, role, start date, department, employment type, job role | No. It is not an identity on its own and the row carries order history | Kept |
| `person_addresses` (and its recycle bin) | Saved delivery addresses | Yes, at 90 days (or now) | n/a |
| `user_invitations` | Token hashes and dates, no email | No | Kept |
| Lunar order addresses and order records | Delivery name, address, phone and email copied onto each order | **No.** Orders are kept at least 5 years | Kept for tax records |
| Allowance ledger, refund requests | Numbers and ids | **No** | Kept |
| `audits` | Old and new values, which may hold names, emails and addresses | **No.** Append-only | The privacy notice says so |
| Stripe | Payment and receipt details for card payments | **No.** Held by Stripe | Handle a deletion request in the Stripe dashboard (needs a person) |
| ShipStation (Task 16, not built) | Shipping name, address, phone | **No** | Handle a deletion request in ShipStation |
| Backups | Everything above as it was on the backup day | **No** | Removed data leaves backups as old backups rotate out (`backup:clean`) |
| Sent emails | Copies in the recipients' mailboxes | **No** | Outside our control |
| Sent invoice PDFs (Task 15) | Names and addresses | **No** | Invoices are kept as tax records. Check what the PDFs show of a wearer's name |
| CSV exports | Names | Pruned hourly after the retention (Task F1) | n/a |
| Queued emails and failed jobs | Encrypted; failed jobs pruned weekly after 30 days | Pruned | n/a |

This table lists what is known from the code today. Verify it again now that invoices (Task 15) and ShipStation (Task 16A) are built.

## Not built, and why

- No client "undo": the plan review made undo staff only.
- No change to Lunar's order addresses: they are tax records.
- Real two-process lock races are not tested (the test suite is single process). The lock order is tested by recording the lock sequence.
