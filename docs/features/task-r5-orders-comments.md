# Redesign R5: orders, comments and packing slip

Plan: `docs/plans/task-r-redesign.md`, section 4 "R5", with the amendments of sections 10 and 11. Figma: order `2:9` / `19:2`, comments `26:3` (staff single order, staff bulk order, client order).

## Screens and buttons

| Button or screen | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Staff order page (`/admin/order-desk/order?order=N`) | Items with who paid each line, totals, comments, a merged timeline, and person, contract, delivery and payment cards | One place to run an order | Staff who may see the order's contract | Read only | `OrderPageTest` |
| Packing slip (button, `/admin/order-desk/packing-slip?order=N`) | A printable page of what to pack, who it is for and where it goes. "Download PDF" draws the same slip. **No prices.** Contract fields marked "Packing slip" are shown | A slip for the parcel | Staff with `ViewAny:OrderDetail` for that contract | Read only | `OrderPageTest` |
| More (menu) | Holds Refund, Record another way of repaying, Return items, Cancel. Refund is hidden when nothing is refundable | Fewer buttons | As before | n/a | `StaffRefundsTest`, `CancelRestTest` |
| Comments (staff) | Post a comment to one of three audiences, edit or delete your own within 15 minutes, filter by audience | Notes for the client, or for us | `Comment:Order`, `CommentClientAdmins:Order`, `CommentInternal:Order`, one per audience | Delete within 15 minutes; later, post a new comment | `OrderCommentVisibilityTest`, `OrderCommentRulesTest`, `OrderPageTest` |
| Messages (client) | A person, approver or admin who may open the order reads the comments meant for them and posts. A client comment is always "Person and their admins" | Talk to Southern Uniforms about an order | The order's person, and admins who may see them | Edit or delete within 15 minutes | `ClientOrderPageTest` |
| Cover a paid item | Now picks the item from a list of the person's card-paid items instead of a typed number | Staff no longer need an internal number | Staff with `Adjust:Allowance` | As before | `AllowanceCoverTest`, `AllowanceLedgerTest` (existing) |

## Comment audiences (one rule, in `App\Comments\OrderComments`)

| Audience | Read by |
| --- | --- |
| Person and their admins | The order's buyer and wearer, and the admins above them, and staff |
| Client admins only | The admins above the order's people (main admin; anyone with `orders.view-team` or `orders.approve` who may see the person), and staff. Never the order's own person, even when they are an admin or branch manager themselves (their own order is read by the admins above them), and not a branch admin of another branch. The same rule decides who is emailed |
| Internal (Southern Uniforms only) | Staff only. A client query filters it out in SQL, so it is never loaded, shown, emailed or exported |

- The audience is fixed when the comment is posted. Text is plain, 1 to 2,000 characters, escaped on output. Posting is limited to 10 a minute per person.
- Edit and delete are the author's own, for 15 minutes. A delete is soft. Every edit and delete is an audit row with the before and after text (the history).
- A comment on a **bulk order** belongs to the batch (`order_batches`) and shows on every order in it. Its one "person" is the person who placed the batch, so the other wearers do not read it.
- Emails: everyone who may read a client-visible comment, except its author, gets "New comment on order #N" (switchable per contract). Internal comments email nobody. The in-app bell is not built: the portal has no notifications table yet.
- Contract scope: both tables carry `contract_id` with composite keys, so the database refuses a comment on another contract's order or batch.

## Engine changes

`BulkOrders` writes an `order_batches` row and stamps each order it places with `order_details.order_batch_id`. No pricing or rule change.

## Bulk order page (`/admin/order-desk/bulk?batch=`)

- **What:** one bulk order for staff (Figma 29:699): the people with their items and who pays, order total, approval, delivery, contract and the one comment thread the whole batch shares. "Packing slips" prints one slip per order (`order-desk/packing-slip?batch=`; the PDF download stays single-order).
- **Why:** staff handle a bulk order as one job. It is reached from the "Bulk order" badge on any of its orders.
- **Who:** staff with `ViewAny:OrderDetail` for the contract. Approve and Send back also need `Approve:Order`; each order runs through `OrderApprovals`, which checks the person and the order again, and one refused order never stops the rest.
- **How to reverse:** a comment can be edited or deleted for 15 minutes; an approval is reversed with the same actions on each order.
- **How tested:** `tests/Feature/OrderComments/BulkOrderPageTest.php` (page, whole-batch posting even if the browser lies, approve all, permission refusal, another contract's batch by id is a 404 on the page and the slips).
- **Not shown (no data yet):** the "over $1,000 needs approval" rule text, freight, "one carton / named bags", Reply and "Emailed to" on comments, "Show more" beyond six people is a toggle.

## Client order page (`/orders/{id}`)

Laid out to Figma 30:588: back link, number and state, Items, Messages, Progress, Who paid, Delivery. Payment stays buyer-only. Not shown (no data): Download receipt, Start a return, "1 item returned", delivered date, per-person allowance split, allowance-left box, Visa refund line.
