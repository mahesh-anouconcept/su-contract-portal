# G1: stock and checkout integrity

Plan: `docs/plans/gap-plan-2026-12-15.md`, group G1 and "Owner answers" (15/12/2026): "mostly our warehouse holds the stock". Migration: `2026_12_23_090000_add_stock_integrity.php`.

## How a variant sells

| Setting | Stored in | Meaning |
| --- | --- | --- |
| Warehouse holds the stock (default) | Lunar's `purchasable` = `always` | The portal never counts it, never shows a number or a low-stock badge to a client, and never refuses an order for it |
| Portal tracks stock | `purchasable` = `in_stock` | Checkout locks, re-checks and reduces the count. Cancels and returns add units back. Clients see "n left" and the Low stock badge |
| Unavailable | `product_variants.unavailable_at` (new, null by default) | The shop shows the size as out, the cart flags it, checkout refuses it. Works for both settings. Archive is the older, permanent way to stop selling a size |

Staff see stock numbers on every staff product screen whatever the setting.

## Changes

| Change | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Variant form > "Portal tracks stock" and "Unavailable" (Variants relation manager, "Edit all variants") | Two switches saved through `VariantWrites::update` (audited). The grid's Stock view labels a cell "Warehouse" or "Unavailable"; a warehouse-held size never shows amber or red | Let staff pick which sizes the portal counts, and withdraw a size without archiving it | `Update:ProductVariant` | Switch back | `CheckoutStockTest` (staff settings, both directions) |
| Take stock at checkout | `OrderStock::take` runs last in `Checkout::place`: locks the tracked variants in ascending id, re-checks the count (and that the size is not withdrawn), reduces it, writes a `stock_movements` row ("Order #n placed", no staff) and records the units each line holds (`order_lines.stock_held`) | Two people can no longer buy the last unit | The signed-in buyer | Cancel the order | `CheckoutStockTest`, `StockRaceTest` (two real connections: one wins, one is refused, stock 0) |
| Database check | `stock >= 0` on variants; `0 <= stock_held <= quantity` on order lines | A second line of defence | n/a | Migration down | `CheckoutStockTest` |
| Cart flags a short line | `ContractCart` sets a tracked line aside ("Only 2 left", "out of stock") and a withdrawn size ("no longer available"); checkout then refuses the cart. Lunar's add and update checks use the same rule (`ProductVariant::canBeFulfilledAtQuantity`) | Config validators only run on add or update | The buyer sees the reason | Fix the cart | `CheckoutStockTest` |
| Give stock back | `OrderStock::restore` runs last in `OrderExits::leave` (cancel, reject, expiries), `cancelRest` (only the units that will not ship) and `ReturnCompletion` (accepted units that are not faulty). A line gives back at most what it still holds, so a repeat adds nothing. Faulty units are not put back: staff count them by hand | Keep the count true | Staff and the buyer, as before | Staff stock set (movement history keeps the trail) | `CheckoutStockTest`, `ReturnStockTest` |
| Leaver race | `Checkout::place` locks the buyer and the wearer in one statement in ascending id (the order `ClientAccess::lockActorAndTarget` uses for Leavers), so a wearer marked as a leaver a moment ago reads as inactive and the order is refused. The bulk order locks both the same way | A manager's order could be placed while staff marked the wearer as a leaver | The buyer | n/a | `CheckoutIntegrityTest` |
| Price fingerprint | `CheckoutPage` keeps a hash of the preview it showed (totals and per line: item, quantity, price, GST, payer, allowance group). `place` works the same hash out inside the transaction and refuses with "Prices or who pays changed. Check your order again." if it differs; the page then shows the new preview. The browser never sends an amount. Bulk orders show no preview, so they pass none | A price or payer change between preview and "Place order" went unseen | The buyer | Press Place order again | `CheckoutIntegrityTest` (service and page) |

## Lock order

As each path really takes it (all end with the variants, in ascending id):

- **Checkout:** buyer and wearer rows together (ascending id, as Leavers locks them), the audit chain head (the order's own write is the first audited write), allowance accounts (ascending id), variants.
- **Cancel, expiry, reject, return, cancel-the-rest:** the order row and the audit head (the head first on a staff cancel; first audited write; `cancelRest` calls `AuditChain::lockHead()` explicitly), allowance accounts, variants.
- **Staff writes that lock a variant** (`StockWrites::set`, `VariantWrites::update` and `archive`, `PriceWrites::setVariantPrice`): the audit head first (`AuditChain::lockHead`), then the variant. `PriceWrites::setBasePrice` locks the product first, then the audit head, then the variants.

The global order is **product, audit head, variants** for staff writes and **people, audit head, accounts, variants** for orders. No checkout path locks a product, and every staff product writer locks the product first, so the two never invert. The audit head is always taken before any variant, and no two paths can wait on each other.

Units go back to a variant even if staff switched it to warehouse-held after the order, because they physically return (tested). A migration that finds a negative count resets it to 0 and writes a movement row for each.

## Not done here

- Lines that are not variants (freight, decoration) are skipped by stock, and have no `stock_held`.
- The staff low-stock tile, the product list's Low stock tab and the list's amber stock figure count tracked sizes only (a warehouse-held count is not ours to warn about).
