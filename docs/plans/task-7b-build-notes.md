# Task 7B build notes: branded sign-in page

Built against Task 7's "Before sign-in" section and revisions 1 and 2 (`docs/plans/task-7-contract-branding.md` on `claude/contract-branding`).

## Built

- `contracts.entry_key` (random 24 letters and digits, unique, nullable, database CHECK). Created and reset on the staff Contract branding screen (`ContractBranding::rotateEntryKey`, permission `Update:ContractBranding`, audited).
- `GET /c/{entryKey}/login` (signed): `BrandedSignInController::show` checks the signature and the current key, remembers the contract id in the session and redirects to `/login`. Any failure forgets the contract and redirects to the same plain page.
- `GET /c/{entryKey}/logo` (signed, current key): the sign-in page's logo.
- `SignInBrand`: the guest brand lookup. It reads the session and never sets `ContractContext`.
- `Login::isUserAllowedToAccessPanel` also requires membership of the contract the visitor came through. Filament runs it at the password, at the one-time code and at the final sign-in, so a member of A has no session through B's address.
- `Login::mount` applies the contract colours; the panel's brand name and logo closures use `SignInBrand` when there is no contract context.
- `ClientTheme` now replaces Filament's colour manager each request, because Filament caches its palette on first use and ignores later registrations (found by the Task 7 review).

## Decisions and loose ends

- The remembered contract is stored as its entry key and lasts for the 120-minute sliding session. Only a bad `/c/…` address or a key rotation clears it (a rotated key no longer matches, so the page is plain). A person who opened B's link and then signs in at `/login` is still refused if they are not in B.
- The entry key is stored in audit rows (old and new value). Audit rows are staff-only; the signature, not the key, is what is trusted.
- No expiry on signed links; reset the key to cancel them.
- The code step and the final sign-in are tested (`BrandedSignInTest`, "at the one-time code and the final sign-in"): a member signs in through their own address with a valid code; a member of A gets no challenge through B's address; a valid code is refused if the remembered contract changed to B after the password step; and a plain sign-in still works if the remembered contract was cleared. The check reads the live session each time.
- A refusal because of the wrong contract counts as a failed attempt, the same as a wrong password. So 10 of them in 15 minutes lock the account (see the feature reference). This is deliberate: it stops anyone probing which people belong to which contract. Support: if a member is locked out, they wait 15 minutes, and should sign in at the plain address or their own contract's address.
- `SignInBrand` is bound as scoped and keeps the contract it read for the current remembered key in memory, so one page render makes one query. The memo is dropped by `enter()` and `forget()`, and is ignored when the remembered key changes.
- Emails still need the contract's brand (Task 17), and may link to the branded sign-in address through `SignInBrand::signInUrl()`.
