# Redesign R8a: client portal (shop, product, cart, checkout, My orders, order)

Figma: shop `33:2`, product `33:180`, checkout `33:341`, My orders and order `30:588`. The contract engine is untouched: `Storefront` only gains display reads, money stays server side in integer cents, and every write still goes through `ContractCart`, `Checkout` and the existing order services.

## Screens and buttons

| Button or screen | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Top bar (brand slot, Shop, My orders, Returns, More, search, cart, account menu) | Brand name, initials or logo and colour come from the contract. Shop stays lit on product, cart and checkout. Terms, privacy and the contract's help email sit in the account menu (no page footer) | One calm shell per client | Any active member | Read only | `PortalShellTest`, `PortalRenderTest` |
| Shop > group pills | Filter by product group, with the count of products in it | Find a range quickly | Any active member | Click the pill again | `PortalRenderTest` |
| Shop > Sort | "Most ordered" (units on this contract's own orders, default), newest, oldest | Show what colleagues buy first | Any active member | Change the sort | `PortalRenderTest` |
| Shop cards | Colour dots from the option values' swatch colours, "Low stock" under 6 units, "Allowance" or "Employer pays" from `PayerSplit` | See cover and stock at a glance | Any active member | Read only | `PortalRenderTest` |
| Product > Colour, Size | Round swatches and a size grid from the Colour and Size option values. "n left" under 6, struck "Out" at zero. A SKU is never shown | Choose without codes | Any active member | Pick again | `PortalRenderTest` (no SKU, buttons) |
| Product > price line | Lowest price before a size is chosen, the chosen price after, "inc. GST" and "Paid from your allowance" | Know the price and cover early | Any active member | Read only | `PortalRenderTest` |
| Product > last ordered | Picks and mentions the size the person ordered last time (their own order lines) | Help them choose a size | The person | Pick another size | `PortalRenderTest` (also refused across contracts) |
| Product > Add to cart | Adds through `ContractCart`, which re-checks the variant and prices it on the server | Fill the cart | Order permission | Remove in the cart | existing cart tests |
| Product > Who pays for this item | Allowance, employer and you pay, and what stays in the allowance, from `Storefront::cover` (the same `PayerSplit` checkout uses) | See the split before buying | Any active member | Read only | `PortalRenderTest` (equals the engine) |
| Product > delivery note and Returns | "Embroidered to order, adds n business days" from the contract's decoration block; "Returns: n days after delivery" and reasons from its returns block | Set expectations | Any active member | Read only | `PortalRenderTest` |
| Checkout lines and Who pays | One chip per line (allowance, you pay, employer) and a split bar | See who pays each line | Order permission | Remove a line | existing checkout tests |
| My orders | Order number, grey sub-line (refund, tracking number, who it waits for, bulk order, placed by or for), items, totals, status | Know where each order is | The buyer or the wearer | Read only | `PortalRenderTest` |
| Order page > Progress | Ordered, approved by, shipped with carrier and tracking, delivered, returned and refunded, each with its date (Australia/Sydney) | Follow the order | The buyer or the wearer | Read only | `PortalRenderTest` |
| Order page > Who paid, lines | Allowance, employer, card, refund to card and what was paid; returned lines show the return date, the refund and a struck total | Match the card statement | The buyer or the wearer | Read only | `PortalRenderTest` |
| Messages > Send | Posts a message in the brand colour (see `OrderComments`) | Talk to the team | The buyer or the wearer | Edit within the window | existing comment tests |

## Not built, and why

- **Allowance in dollars** (Figma "$262.00 left of $450.00"): the engine's allowances are units, not money, so the meter and the product card count items. A dollar allowance is a contract-engine change.
- **Size guide link, "Fabric and care" and "Fit and measurements" accordions:** no such content exists on a product. It needs a product field and its editor control first.
- **Product thumbnails with no photos:** thumbnails show from the second photo; Figma's four grey tiles are placeholders.
- **Download receipt:** a receipt is a tax document with legal wording, which needs the owner's decision. The invoices module bills contracts, not people.
- **Card number field inside checkout** and "School pays" for non-allowance items: the engine takes card payment after the order is placed, and a person pays for items outside an allowance on this contract's payer model.
- **Order numbers like "SU-10471":** the engine's order reference is `#id`, used in emails and the staff desk.
- **Approver name in the approval note** and **"Staff uniform for"** wording: the engine's note and the branch name are generic.
- **Row menu in My orders:** Figma shows none, but Tracking, Return and Reorder live there and stay.
