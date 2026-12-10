# Emails (Task 17)

Every email the portal sends is branded, carries its contract, uses signed links only, and holds only the recipient's own data. Most emails are queued (encrypted) and sent by cron. A contract email goes only to a person with an active membership in that contract; any other person is skipped and a warning is logged. Reset and invitation links are signed and expire. Emails whose trigger belongs to a later task (invoice sent, shipped) are built and tested here, and have no trigger yet. Task F1 wired the order, approval, payment and address emails (see the section at the end).

| Button or email | What it does and why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- |
| Contract emails screen: switch on or off | Staff open Contract emails, choose a contract, and switch an optional email on or off: order confirmation, approval result, shipped, address reminder. A switched-off email is not sent for that contract. Money, access and approval emails (approval request, invoice, card receipt, refund, invitation) have no switch. Every change is audited. | Staff holding Shield permission `View:ContractEmailsPage` (plan name: `contract.emails.update`) | Switch it back on | `EmailsTest`: both directions of the permission, required emails refused, audit rows, switched-off email not sent |
| Contract emails screen: send a test to me | Sends the staff member a sample of one email, with made-up data, to their own address only. It ignores the contract's switch, so staff can check the look. | Same staff | Not needed | `EmailsTest`: refused without the permission |
| Emails screen (client portal) | Read-only list of the contract's emails: required or optional, on or off. | The contract's main admin only | Not needed | `EmailsTest`: main admin sees it, branch admin and user are refused |
| Order confirmation | To the buyer: their own lines and delivery address. Built; sent by task 13A. | The buyer | Switch off per contract | `EmailsTest`: renders, two-client brand and data |
| Approval request | To the approver, showing the buyer's name and lines. The one email with someone else's data (follows 12B's approver rules). Required. Sent by task 12B. | The approver | Not possible | `EmailsTest` |
| Approval result | To the buyer: approved or rejected. Sent by task 12B. | The buyer | Switch off per contract | `EmailsTest` |
| Shipped, with tracking | To the buyer or recipient contact. Sent by task 16. | The recipient | Switch off per contract | `EmailsTest` |
| Invoice sent | To the contract's billing contact. Required. Sent by task 15. | Billing contact | Not possible | `EmailsTest` |
| Card receipt and refund | To the card payer. No card detail is ever shown. Required. Sent by task 14. | The card payer | Not possible | `EmailsTest`: no-secrets scan, Sydney time |
| Add-your-address reminder | To an employee with no delivery address. Sent by task 12C. | The employee | Switch off per contract | `EmailsTest` |
| Client invitation, staff invitation, password reset | Queued encrypted, so the live link never sits readable in the jobs table. Staff invitation and password reset have no contract. | The invited person or user | Resend a new link | `EmailsTest`, `PasswordResetTest` (jobs table holds no token) |
| System alert | Health, backup and failed-job alerts to `EMAIL_ALERT_TO`. Sent at once, never queued. No contract, no customer data. A failed portal email also triggers one. | Super admin | Not needed | `EmailsTest` |

**Rules:**

- **Emails with no contract are a named list:** password reset, staff invitation and system alert (`EmailType::contractless()`). Every other email is refused without a contract, and a missing or archived contract refuses the email at send time.
- **Required emails** (money, access, approval) cannot be switched off. The service refuses, and a stray database row is ignored.
- **Brand:** the layout reads logo and colours from `config/emails.php` (a placeholder until task 7 stores them per contract). Contract emails show the contract's name.
- **Links** must be signed URLs of this site (`EmailContent` refuses anything else). Times show in Australia/Sydney.
- **Sending record:** each sent email is audited (recipient, email key, contract; no body or link). A final failure is audited against the contract.
- **Mail driver, host and from address come from `.env`.** Locally it is `log`.

## Order emails wired in Task F1

Each trigger queues the email inside its own transaction. The email is released after the commit (`QueuedPortalNotification::AFTER_COMMIT`, true for every queued email except the staff invitation, which keeps its old rule that a failed send rolls the invitation back), so a rolled-back change sends nothing. The trigger reads every value while the contract is set and passes plain values on (`App\Emails\OrderEmails`). The queued email then goes through the same checks as every portal email: active membership in the contract, the contract's on/off switch, the contract's brand, an audit entry. Every link is signed and expires after 30 days. The order, approval and address links go through `/email-link/{page}` (`EmailLinkController`), which checks the signature and expiry, then opens the portal page (which still needs sign-in). An expired or altered link opens nothing and sends the person to the normal sign-in. The portal pages themselves are not signed, so normal navigation is unaffected.

| Email | Sent when | To | Not sent when | How it is tested |
| --- | --- | --- | --- | --- |
| Order confirmation | `OrderSubmission::submit` places an order (checkout and bulk orders both use it). | The buyer | The contract switched it off; the order rolls back; the order was already submitted (a replay is refused first). | `OrderEmailsTest`: sent to the buyer, switch off, rollback, replay, two-client |
| Approval request | `OrderApprovals::openStep` opens a client-admin step. | Active client-admin approvers who may decide it (above the buyer, activated, sign-in set up). | A Southern Uniforms step (staff have their own inbox); an approver who has not activated yet; any other contract's people; a rollback. | `OrderEmailsTest` |
| Approval result | `decide()` on the final approval, or on a rejection. | The buyer | Between two steps; the contract switched it off; a rollback. | `OrderEmailsTest` |
| Card receipt | `OrderPayments::received` moves an order out of "awaiting payment". | The buyer (the card payer) | A repeat or out-of-order event (`received` returns false); a late payment that is refunded in full (the refund email follows instead); a rollback. | `OrderEmailsTest` |
| Refund notice | `RefundReconciler::apply` moves a refund request to done. | The buyer (the card payer) | A refund that is still pending or has failed; a repeat event (already settled); a rollback. | `OrderEmailsTest` |

System alerts are not wired here: Task 20's health alerts and `SystemAlert` on a failed email already cover them. Payment alerts belong to 11A.
