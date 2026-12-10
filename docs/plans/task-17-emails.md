# Task 17: Emails

**Goal:** every email the portal sends is branded for its contract, is sent from the queue, and carries no secrets or other people's data. Admins can switch some emails off per contract.

**Who uses it:** employees, approvers, client admins and sub-agents receive them. SU admins and client main admins set the switches. Super admin sees failures.

**Packages:** none. Laravel notifications and mailables, Laravel's queue, and the mail driver from `.env`.

## The emails

| Email | To | Can be turned off per contract? |
| --- | --- | --- |
| Order confirmation (13A) | the buyer | yes |
| Approval request (12B) | the approver | no |
| Approval result: approved, rejected (12B) | the buyer | yes |
| Shipped, with tracking (16) | the buyer or recipient contact | yes |
| Invoice sent (15) | the contract billing contact | no |
| Card receipt (14) | the card payer | no |
| Refund (14) | the card payer | no |
| Invitation (4B) | the invited person | no |
| Add-your-address reminder (12C) | the employee | yes |
| Password reset (3) | the user | no |

Emails that carry money, access or a required action cannot be turned off. The rest can.

## Behaviour

- **One base layout** reads the contract's logo and colours from task 7. Staff emails and password reset (no contract) use the Southern Uniforms brand.
- **Every notification implements `ShouldQueue`** and carries `contract_id`. The job sets the contract context on start and clears it on finish (rule 2). A job with missing context fails and alerts, and sends nothing.
- **Cron sends them:** the schedule runs `queue:work --stop-when-empty --max-time=50` every minute (task 20). Mail goes out within a minute or two. Password reset and invitation use the same queue, so the plan accepts that delay.
- **Switches:** a `contract_email_settings` table (`contract_id`, email key, enabled), audited. Screen: a "Emails" tab on the contract in the staff panel, and a read-only list for the client main admin. Only staff with the Shield permission `contract.emails.update` change it.
- **Links** are signed URLs with an expiry. An email never contains a password, a card detail, a full address of someone else, or another contract's data. A recipient sees only their own order lines and their own delivery address.
- **Sending record:** each send and failure goes to the audit log (who, which email, which contract, no body).
- **A "send a test to myself" button** for staff, per email, using sample data.
- The mail driver, host and from address come from `.env`. The code never names a provider.

## What could go wrong, and the guard

| Risk | Guard |
| --- | --- |
| An email shows another contract's brand or data | Brand and data are read under the job's contract context; two-client test renders both |
| A secret or token in the body | Signed, expiring links only; a test greps every rendered email for passwords, tokens and card numbers |
| A queued job runs with no contract | Refused and alerted; a test proves it sends nothing |
| A required email is switched off | The switch is rejected on required emails, in the Form Request and in the policy |
| Mail provider is down | Retries with back-off, then a failed job; the health check alerts (task 20) |
| Wrong time shown | Dates formatted in Australia/Sydney |

## Tests

- Each email renders, uses the right contract's logo and colours, and is queued, not sent inline.
- Switched-off emails are not sent; required emails ignore a switch.
- **Must be refused:** a client admin without the permission cannot change a switch; a staff user without `contract.emails.update` cannot; a client admin of contract A cannot read or change contract B's switches (by ID).
- **Two-client:** contract A's order email never includes contract B's brand, lines or address.
- No-secrets test over every rendered email. Expired and tampered signed links are refused.
- Missing contract context fails the job.

## Depends on

- Task 7 (brand), 12B, 13A, 14, 15, 16, 4B (invitation), 20 (cron and queue).

## Owner actions

- **Decide the mail service (SMTP provider) by 28 December.** Open question. Any SMTP works; Postmark or Amazon SES were the design's suggestion. Until then, staging uses a log driver or Mailpit.
- Give the sending domain's DNS access (SPF, DKIM) by 4 January, so mail is not marked as spam.

## Revision 1 (interim plan review, accepted)

- **Emails with no contract are a named, tested list:** password reset, staff emails, and system and health alerts.
- **Health, backup and failed-job alerts are sent at once, not queued,** so a stuck queue can't block its own alarm.
- **Invitation and password-reset emails** are queued encrypted (`ShouldBeEncrypted`), and `failed_jobs` is pruned weekly, so live tokens never sit in the jobs table or in backups.
- **The approval request** goes to the approver and shows the buyer's lines. This is the one exception to "own data only", and it follows 12B's approver rules.
