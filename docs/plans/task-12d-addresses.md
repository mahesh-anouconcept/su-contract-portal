# Task 12D: People's addresses and address suggestions (plan, owner request 10 December 2026)

**Goal:** every person can have their own delivery address (home or other). It's ready for contracts that deliver to people, and is useful later even where delivery goes to a branch. Typing an address anywhere on the site suggests real Australian addresses, so entries are fast and correct.

This settles a conflict: the task 8 plan said "never a home address", but the approved design delivers to residences for Aeralife-style contracts. **Decision:** home delivery is a per-contract option in the Delivery block (8), off by default.

## Who does what

| Who | What |
| --- | --- |
| The person | Adds and edits their own address from "My details". |
| Admins above them (see down, never sideways, 4B) | Add or change the address of people in their own subtree, with a client permission `people.manage-addresses`. |
| Southern Uniforms staff | Can add or change any person's address (an audited staff permission). |
| Checkout (13A) | Uses the address the contract's Delivery block allows: the branch, the sub-agent's own address, or the person's address. |

## The prompt to add an address

- **The prompt appears** if the contract delivers to people and the person has no address:
  - a banner on every client page: "Add your delivery address so your orders can be sent to you";
  - a required step at checkout.
- It can be dismissed for the session, but ordering stays blocked until an address exists. This is a check on the server, not only the banner.
- Admins see a "No address" filter and badge on the People list, so they can fill gaps for their team.
- **Bulk reminder email (admins):** sends "Please add your delivery address" to people without one, at most once a week per person.

## Data

- **`person_addresses`:**
  - Standard fields: `BelongsToContract`, audited, composite foreign key to the membership.
  - Address fields: label (Home, Work), recipient name, line 1, line 2, suburb, state (an enum of Australian states and territories), postcode (4 digits), country (AU), phone, delivery instructions.
  - `is_default`: one per person, by a partial unique index.
  - `gnaf_pid`: nullable; the source ID when the address was picked from a suggestion.
- Personal data: shown only to the person, the admins above them and SU staff. Audited before and after. Not exported in reports unless a report needs it.
- An order stores a **copy** of the address it shipped to (13A). Editing an address later never changes past orders.

## Address suggestions (autocomplete)

**One reusable Filament address field,** used everywhere an address is typed:
- people's addresses;
- branch and account addresses;
- sub-agent addresses;
- checkout;
- staff screens.

As you type, it suggests matching Australian addresses. Picking one fills every field, and manual entry is always allowed.

**The suggestion source, three options. The owner chooses; the rulebook allows free services only:**

| Option | Cost | Reliability | Notes |
| --- | --- | --- | --- |
| **A. G-NAF, the national address file, stored in our own database (recommended)** | Free, open government data, updated quarterly | Very high: no outside service to fail or change terms | Every Australian address, about 15 million. Imported into PostgreSQL with a search index, refreshed quarterly by a command. Needs about 3–5 GB of database storage; check the Neon plan allows it. |
| B. Google Places Autocomplete | Free monthly allowance, then paid per request | High | Needs a billing account and API key. It can cost money if usage grows, so it needs the owner's written approval. Its terms also require showing results with Google branding. |
| C. A public OpenStreetMap service (Photon or Nominatim) | Free | Low for production: shared public servers with fair-use limits, and Nominatim's policy forbids autocomplete | Not recommended. |

- **Typing safety:** suggestions are throttled per person, and need at least 4 characters. Server-side validation never trusts the browser's filled fields: postcode and state must match, and the suburb must exist in G-NAF when option A is used.

## Tests

- Both directions for each role:
  - a person edits only their own address;
  - an admin edits only addresses in their subtree, below their level;
  - peers and other branches are refused.
- Two-client tests.
- One default per person.
- Ordering is blocked without an address when the contract delivers to people, and allowed when it delivers to branches.
- Orders keep the address copy after an edit.
- The suggestion search returns only well-formed results, and is rate-limited.

## Depends on

- 4B: memberships and levels.
- 8: the Delivery block.
- 13A: checkout.

## Owner decisions

**Decided 10 December 2026:** option A, G-NAF in our own database. Before building, confirm the Neon plan's storage allows about 3–5 GB.

1. The suggestion source: **A, G-NAF in our database (recommended)**, B (Google), or C.
2. The `people.manage-addresses` client permission is in the registry. Admins get it only if the contract's ceiling allows it.
