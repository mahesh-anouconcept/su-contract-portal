# R3b: guided contract set-up, builder and held invites

Every entry: what, why, who, how to reverse, how it is tested.

## Held invitations (top priority)

- **What:** While a contract has no published version, every invitation (main admin, managers, people, CSV import) is saved as held. No email is sent. Rows show "Invite held until you publish" with Resend and Cancel.
- **Why:** The client must not get a sign-in link for a contract that is not final.
- **Who:** Staff who may invite (`Create:Membership`).
- **Reverse:** Cancel the held invitation. Cancel is audited.
- **Release:** Publishing sends each held invitation once, after the publish commits. A failed publish sends none. Held links cannot be used. Left, deactivated or already active people are revoked, not sent. Invitations to a live contract send at once.
- **Tests:** `tests/Feature/Setup/HeldInvitesTest.php`, `tests/Feature/Hub/ContractHubTest.php`.

## Guided set-up page (`/admin/contracts/{slug}/setup`)

- **What:** Six steps (Client, People, Catalogue, Rules, Branding, Publish) with an overview checklist, a "what staff will get" panel and a list of invites ready to send. Each problem links to the step that fixes it.
- **Who:** Staff with `ViewAny:Contract`. Each action keeps the permission of the page it reuses. Limited staff get 404 for other contracts, by slug and by id.
- **Reverse:** Nothing is live until Publish. Every save is a draft save.
- **Tests:** `tests/Feature/Setup/ContractSetupTest.php`.
- **Buttons:** Review and publish (needs `Publish:Contract`, runs `ContractPublisher`), Preview portal, Save client, Invite people, Import, Cancel held invitation, Guided set-up (hub).

## Builder focus mode

- **What:** Top bar, block palette (click to add), part chips, block cards, live preview and "How this contract works". Required blocks show a lock and cannot be removed. The server refuses a save that drops one.
- **Who:** `ViewAny:Contract` to view, `Update:Contract` to add or save.
- **Reverse:** Unsaved additions are lost on reload. Saved parts keep versions.
- **Tests:** `tests/Feature/Setup/BuilderFocusTest.php`, `tests/Feature/Builder/*`.

## Roll back a version (engine)

- **What:** `ContractPublisher::rollBack` publishes a copy of an old snapshot as the next version, audited as `rolled_back`. It runs the publish checks that depend on today's contract on the old snapshot (a product that left the contract, the person-pays rule), under the same contract row lock. A success releases held invitations, as a publish does, after commit.
- **Who:** both `RollBack:Contract` and `Publish:Contract`. The History tab button needs both.
- **Step-up:** none. A roll back publishes a new version and is itself reversible, so it is a publish, not a "restore".
- **Invitations:** `ClientInvitations::send()` locks the contract row first, so an invitation made while a first publish runs is either held and released by it, or sent at once. Lock order is contract, membership, invitation in `send()` and in publishing. Accepting an invite (`ClientAccess`) locks membership then contract; a deadlock there fails safely (one transaction is refused and can be retried).
- **Tests:** `HeldInvitesTest`, `ContractHubRollBackTest`.
