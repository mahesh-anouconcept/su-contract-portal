# Cart (Task 6B)

Each client person has one cart in their contract. Phase B provides the internal cart service (`App\Lunar\Cart\ContractCart`). The shop screens that call it arrive in a later task, so there are no buttons yet. Prices are always worked out on the server, in AUD cents, from the contract's own price list. Lunar adds GST.

| Operation | What it does and why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- |
| View cart | Shows the person's own cart with every line priced again from the contract's current prices: unit price, subtotal, GST and total. A line the contract no longer sells (item removed from the contract, product unpublished), has no price for, or that is sold in packs, is shown as unavailable with a short reason. It is left out of the totals, never priced from somewhere else, and never deleted automatically. | Activated client people with MFA, an active membership and "Order uniforms for themselves" (within the contract's ceiling) | Not needed | `ContractCartTest`: each contract's own price on one shared SKU, a changed price, each kind of unavailable line, totals without it |
| Add to cart | Adds a variant the contract sells and has priced, or adds to the quantity already in the cart. Lunar's quantity and stock checks apply. Variants sold in packs are refused until pack pricing is built. The browser sends only the variant and quantity, never an amount. | Same as above | Change the quantity or remove the line | `ContractCartTest`: another contract's variant, a variant with no price for this contract while another contract has one, a pack variant, quantity and stock limits, forged amounts |
| Change quantity | Sets a line's quantity, within Lunar's quantity and stock checks, then prices the whole cart again. Refused on an unavailable line; still works on the other lines while one is in the cart. | Same as above, on their own cart only | Change it back | `ContractCartTest`: another member's or another contract's line by ID is not found, an unavailable line, and nothing changes |
| Remove line | Removes a line from the person's own cart, then prices the rest again. This is also how a person clears an unavailable line. | Same as above, on their own cart only | Add the item again | `ContractCartTest` |
| Checkout readiness (internal, for the checkout tasks) | `assertCheckoutReady()` returns the priced cart, and refuses while the cart is empty or still holds an unavailable line | Same as above | Remove the unavailable lines | `ContractCartTest` |

**Reference data:** a migration adds the default language, AUD, a product type, a default tax class and 10% GST in an Australian tax zone when they are missing, each with an audit row. It never changes records that exist. Setting a price without AUD shows "The AUD currency is missing". Contract catalogue lists live and draft contracts only (archived ones are not offered), found by search. Variant forms show a refusal (for example a duplicate SKU) as a message. Tested in `CatalogueReferenceDataTest`.

**Rules:**

- **Every change is all or nothing.** If anything is refused, including the repricing, no change is saved.
- **Every change is audited** with the person as actor and the contract recorded. If the audit write fails, the change is undone.
- **Lunar's own cart methods are switched off on this path:** add, update, remove, clear, associate a user or customer, merge, addresses, shipping option, tax zone and order creation. So are guest and session carts, the cart merge at sign-in, and discounts.
- **Prices are stored excluding GST,** fixed in `config/lunar/pricing.php`, not read from the environment. Owner decision pending on GST-inclusive prices; changing it needs a migration of every stored price.
- **Database guards:**
  - A line's cart must be in the same contract (composite foreign key).
  - Each cart belongs to a membership of its contract.
  - Each person has one open cart.
  - A cart has one line per variant.
  - Lines hold product variants with a quantity of at least 1.
  - A cart never holds a Lunar user, customer, merge or coupon.
- **Tests:** `ContractCartTest` covers all of these.
