# Redesign R7: act on behalf

Plan: `docs/plans/task-r-redesign.md`, section "R7: Act on behalf (impersonation)". Figma: `26:6` (person page with the dialog `35:331`, the banner `35:869`, the session record `35:886`). No package is used: this is built on Laravel's own guards (`stechstudio/filament-impersonate` was not adopted, see `docs/plans/package-review.md`).

## Screens and buttons

| Button or screen | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| "Sign in as this person" (staff person page, `/admin/people-directory/person?membership=N`) | Opens a dialog that asks for a reason (10 to 500 characters) and a fresh code from the authenticator app. Then signs the staff member in to that person's client portal for 30 minutes | Help someone by phone, or place an order for them | Staff holding `ActOnBehalf:Membership` (a super admin always does), who may see the person's contract | End the session | `ActingOnBehalfTest`, `ActingScreensTest` |
| Banner (every client page) | "You are acting as NAME for CONTRACT, STAFF (Southern Uniforms), started, ends, every action is recorded". Warns for the last 5 minutes. Has no close button | Nobody forgets that a session is open | Shown only while acting | n/a | `ActingScreensTest` |
| "End session" (banner) | Closes the session, signs the person out of this browser session, returns to the person's record. The staff sign-in is untouched | Stop acting | The acting staff member | Start again (needs a new code) | `ActingScreensTest` |
| Session record (`/admin/people-directory/acting-session?session=N`) | Who acted for whom, why, how it ended, and every row written during the session, including blocked attempts | Accountability | Staff with `ViewAny:Membership` who may see the contract | Read only | `ActingScreensTest` |
| "Acting on behalf" card (staff person page) | The person's sessions in the last 90 days, each linked to its record | Find a session | As the person page | Read only | `ActingScreensTest` |

## Rules (all enforced by the server, in `App\Auth\ActingOnBehalf`)

- **Who:** active staff with MFA and the `ActOnBehalf:Membership` permission, in a contract they may see (`StaffContracts`). Never a staff member (same email), a leaver, a deactivated person, a recipient, a person without an authenticator, or a person in a contract that has ended.
- **Start:** a reason of 10 to 500 characters, and a fresh code (`StepUp`, action `act_on_behalf`, target the membership) consumed once. A used code cannot start a second session. One open session per staff member (a database index). Refused if the browser is already signed in to a client portal.
- **Limit:** 30 minutes, no extension. Checked on every request and every Livewire call (`ClientPanelAccess`). Losing the permission or the contract, the person being deactivated, or the staff panel signing out ends it on the next check.
- **Session:** the session ID is regenerated at start and at end. The person is signed in on the `web` guard without a Login event (no sign-in email or security event), without a remember cookie, and without touching their other sessions. The staff guard is never changed.
- **Audit:** rows written while acting have the person as actor and `acting_staff_id` set; the hash chain includes the value (only when set, so older rows keep their hash). Start, end and blocked attempts are rows too. The contract admin sees the person's rows in their activity, marked "with Southern Uniforms staff acting for them".
- **Refused while acting:** changing a person's password, email, authenticator or recovery codes; accepting the terms; every client step-up (restore, delete); changes to roles, permissions, branches or deleting a person; the sign-in, authenticator and password pages; the client recycle bin; card payments (checkout refuses any order with a card total, and the card form will not open).
- **Granting the permission:** adding `ActOnBehalf:Membership` to a role, creating a role that has it, or giving a staff member a role that has it needs a fresh code from the staff member making the change (`StepUp`, action `grant-act-on-behalf`), used once. Removing it needs no code. Inviting a new staff member with such a role is refused; invite first, then give the role. Tested in `tests/Feature/Acting`.
- **Staff sign-in limit while acting:** if the staff member's 12-hour or idle limit passes during a session, the next request ends the session as `expired`, drops the browser session and returns to the staff sign-in. The person is never signed out and their remember token is not touched. Tested with time travel past both limits.
- **No email** goes to the person. Super admins get a security alert when a session starts (`SecurityAlerts`).

## Engine changes

- `ClientPanelAccess` checks the acting session first. It also stops clearing the contract context before a Livewire update's component runs (it now clears at the end of the request): before this, a real `/livewire/update` from a client page had no contract.
- `Audit` and `AuditRow` record `acting_staff_id`; `AuditChain` includes it when set.
- `User`, `Membership`, `ClientRole`, `TermsAcceptance`, `StepUp`, `Checkout`, `PaymentIntentService` and the client recycle bin refuse while acting.
- New: `act_on_behalf_sessions`, `audits.acting_staff_id`, `POST /acting/stop`, `ActingSessions` (staff reader), `ActingSessionRecord`.
