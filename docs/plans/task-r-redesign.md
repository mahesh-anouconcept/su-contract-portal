# Task R: full UI/UX rebuild (plan, stages R1 to R9; R10 after launch)

- **Owner:** Claude (lead). **Builder:** Sonnet subagents, one stage at a time. **Reviewer:** Codex (a fresh Fable review stands in while Codex is unavailable).
- **Date:** 12/12/2026. **Base:** main 993d0fe.
- **Amended 12/12/2026** after the Fable plan review (acting for the owner). Section 10 lists every change. Where section 10 and an earlier section differ, section 10 wins.
- **Name clash:** TASKS.md already has a row "R1 Rulebook". The redesign rows are labelled "Redesign R1" to "Redesign R9" (R10 is after launch).
- **Sources read for this plan:**
  - `AGENTS.md`, `TASKS.md`, `docs/brand.md`, `docs/plans/package-review.md`
  - Owner requirements (memory, 09/12/2026 to 12/12/2026): redesign order, Shopify-grade bar, contract setup in layers, CMS-style builder, security and control vision, boss feedback on demo v1
  - Screen audit of 12/12/2026 (27 staff screens, 2 broken-button bugs, 7 other bugs)
  - Ecommerce admin benchmark of 12/12/2026 (Shopify, Shopify B2B, BigCommerce B2B, Lunar, Medusa, Shopware)
  - Approved Figma design v1, file `cE4DiYEvnl28vN7ONYGl1u` ("SU Contract Portal — Product redesign")

## 1. Goal and limits

**Goal (owner, 12/12/2026):** "a premium SaaS product with top-level UI/UX without compromise, easy to use, B2B ecommerce that follows proper ecommerce standards and my vision for contracts". After design v1 the owner said: "the current direction is very good, go ahead and build".

**Limits:**
1. **The engine stays as it is.** Rules, money, contract scope, audit and permissions do not change, except in the places named in section 5. Every screen calls the existing services.
2. **Every stage is one reviewed pull request.** Each stage is usable on its own and leaves the app working.
3. **No screen is built before its design is approved.** Stages that need design v2 (comments, recovery, super admin, act on behalf, client portal, auth screens) wait for the owner's (or Fable's, quoting the owner) approval of those frames.
4. **"Done" means a person used every screen in a real browser.** Green tests and code reviews are necessary but not enough (owner feedback, 12/12/2026).

## 2. Figma reference (design v1)

| Page | Node | Used by |
| --- | --- | --- |
| 01 Foundations (principles, colour, brand slot, type, spacing, icons) | `2:2` (frame `22:2`; colour `22:24`; brand slot `22:246`; type `22:278`; spacing `22:332`; icons `22:408`) | R1 |
| 02 Components | `2:3` | R1 and every stage |
| 03 Information architecture (staff menu, client portal, task finder) | `2:4` (frame `21:2`) | R1, R8 |
| 04 Staff dashboard | `2:5` | R2 |
| 05 New contract setup | `2:6` | R3 |
| 05b Contract hub | `16:2` | R3 |
| 06 Product editor | `2:7` | R4 |
| 07 Contract catalogue and prices | `2:8` | R4 |
| 08 Order detail | `2:9` | R5 |
| Design v2 (being drawn): auth, order comments, recovery, super admin, act on behalf, client portal | not yet in the file | R5 (comments), R6, R7, R8, R9 |

The builder of each stage reads its frames with `get_design_context` at build time and records the exact frame IDs in the stage's PR.

**Design tokens taken from Figma (variables on `22:24`):**
- Neutrals: gray 0 `#ffffff`, 25 `#fbfbfc`, 50 `#f6f7f9`, 100 `#eef0f3`, 200 `#e4e7ec`, 300 `#d0d5dd`, 400 `#98a2b3`, 500 `#667085`, 600 `#475467`, 700 `#344054`, 800 `#1d2939`, 900 `#0e1726`.
- Brand navy: 50 `#eeeef8`, 100 `#dcdcf0`, 200 `#b9b8e0`, 500 `#4b48a0`, 700 `#302d73`, **800 `#242256` (primary)**, 900 `#1a1840`.
- Brand leaf (logo green): 50 `#f3f8ea`, **500 `#8fb949`**, 700 `#5e8a24`.
- Status: green 500 `#2e9e57`/700 `#1f7a42`; amber 500 `#d98a0b`/700 `#a15c07`; red 500 `#d93d3d`/700 `#b42323`; blue 500 `#3a6ff0`/700 `#2451c2`; violet 500 `#7a5af0`/700 `#5b3cc4`; teal 500 `#1a9a9a`/700 `#0e6e6e`; each with 50 and 100 tints.
- Semantic: `bg/canvas` gray 50, `bg/surface` white, `border/default` gray 200, `border/focus` blue 500, `text/primary` gray 900, `text/secondary` gray 600, `text/link` blue 700.
- Type: Inter. H1 24/32 semibold, H2 18/26, H3 15/22, body 14/20, small 13/18, caption 12/16, KPI 28/34 with tabular numbers. Geist Mono for order numbers and SKUs.
- Spacing on a 4-point scale. Radius 8 for controls, 12 for cards, 14 for dialogs.

## 3. Stage order (fastest value to the owner first)

| Order | Stage | Why here | Size |
| --- | --- | --- | --- |
| 1 | **R1** Theme and shell | Every later screen needs the theme, menu, top bar and patterns. Fixes the broken "Choose contract" buttons (audit B1). Goes first, alone. | M (4–5 days) |
| 2 | **R2** Staff dashboard and inboxes | The owner's first complaint: no proper home page, approvals broken. | M (4–5 days) |
| 3 | **R3a** Contract hub, accounts tree, CSV import of people | The centre of the product (owner, 09/12/2026). | L (6–7 days) |
| 4 | **R4b** Contract price grid | Owner could not edit prices. Runs in parallel with R5. | M (3–4 days) |
| 5 | **R3b** Guided setup and builder | Needs R3a and R4b (catalogue step). | L (5–6 days) |
| 6 | **R5** Orders and comments | Order page, timeline, comments. Runs in parallel with R4b. | L (6–7 days) |
| 7 | **R7** Act on behalf | Security-critical. Runs in parallel with R9. | M (5 days) |
| 8 | **R9** Auth screens | Small. First screen every client sees. | S (2–3 days) |
| 9 | **R8a** Client shop and checkout | What clients use every day. Runs in parallel with R6a. | L (6–7 days) |
| 10 | **R6a** Trash, Stripe key sets, super admin profile and recovery codes | Needed before go-live (folds in S2b). | M (4–5 days) |
| 11 | **R4a** Product editor | May be theme-only if time is short. | M (3–4 days) |
| 12 | **R8b** Client admin screens | May be theme-only if time is short. | M (4–5 days) |

**Launch order:** R1 → R2 → R3a → R4b → R3b → R5 → R7 → R9 → R8a → R6a → R4a → R8b.

**Parallel worktrees after R3a:** R4b with R5; R7 with R9; R6a with R8a. Each pair touches different files. R1 goes first alone, because it changes shared files.

**After launch:** R10 reports and analytics, R6b (settings hub, readable timeline) if time allows, and the items in section 10.2.

## 4. Stages

Each stage lists: scope, screens, reuse (existing classes), new models and migrations, permissions, packages to review, tests, risks and size. The common definition of done in section 6 applies to every stage.

### R1: Theme and shell

**Scope**
1. **Custom Filament theme for both panels, built with Vite.**
   - No Vite build runs today: `vite.config.js` builds only `resources/css/app.css` and `resources/js/app.js`, and the panels use Filament's prebuilt CSS from `public/css/filament`.
   - Create one theme per panel with `make:filament-theme` (`resources/css/filament/staff/theme.css`, `resources/css/filament/portal/theme.css`). Both import one shared token file `resources/css/tokens.css` that holds the Figma variables in section 2 as CSS custom properties and Tailwind v4 `@theme` values.
   - Register them with `->viteTheme(...)` in `app/Lunar/LunarPanelServiceProvider.php` (panel id `lunar`, path `/admin`) and `app/Providers/Filament/ClientPanelProvider.php` (panel id `portal`).
   - The client panel keeps `ClientTheme` and `ContractBrand`: the contract's brand colour fills the "Brand slot" (Figma `22:246`). `ContractBranding` already darkens colours that fail contrast.
   - **Fonts:** Inter and Geist Mono, both under the SIL Open Font License, self-hosted as `woff2` files in `resources/fonts`. No font CDN, so the CSP stays tight. Replace the unused `bunny('Instrument Sans')` entry.
   - **Build on deploy:** cPanel has no Node. CI runs `npm ci && npm run build` and fails on a missing manifest. The release uploads the `public/build` folder built by CI for the same commit. This changes the release script, which the lead owns.
2. **Sidebar with 10 items** (Figma `21:2`), grouped as Home; Work (Orders, Approvals, Returns, Invoices); Manage (Contracts, Products, Reports); Admin (Activity and trash, Settings).
   - The 29 current menu items move into hub tabs (R3), list tabs (R2) or the settings hub (R6). Until each stage lands, the old pages stay reachable from their new parent, so nothing is lost.
   - The menu comes from the feature manifests (`App\Support\FeatureManifests`). A manifest entry gains a `nav` key (group, sort, icon, parent). The loader still throws on a wrong or duplicate entry.
   - Each item still checks its own `canAccess()`. An item the person may not use is hidden.
3. **Top bar:** ⌘K / Ctrl+K search, notifications bell, help, profile.
   - **Search:** re-enable Filament global search with `->globalSearchResourceOptIn()` and `globalSearchKeyBindings(['command+k', 'ctrl+k'])`. Each searchable resource sets `getGlobalSearchEloquentQuery()` through the contract scope. Inside a contract hub, results are limited to that contract. First searchable types: contracts, orders, people, products.
   - **Bell:** turn on `->databaseNotifications()` in the staff panel (the client panel has it already; the `notifications` table exists). Poll every 30 seconds. Notifications go through the cron-driven queue, so they can arrive up to about a minute late; the empty state says "New notices arrive within a minute". A payload holds only IDs and labels the recipient may see.
   - **First notices:** the existing `ApprovalPassedToStaff`, `ReturnRequested`, `SystemAlert` and `SecurityAlert` notifications gain a `database` channel for staff.
4. **Patterns, as Blade components in `resources/views/components/ui/`:**
   - Page header: breadcrumb, title, status badge, one primary button, "More" menu.
   - Status badges: one map from `OrderState`, `ContractStatus`, `RefundStatus`, the invoice states in `InvoiceStatus` and the return states to the Figma status colours. Each state gets one `color()` and `label()` (on the enum, or on `InvoiceStatus` for invoices); no colour logic in views.
   - Empty states: icon, one sentence, the next action. Applied to every existing table.
   - **Undo toasts:** a Filament notification with an "Undo" action that calls a named reversing action for about 10 seconds. The reversing action re-checks its policy and is itself audited. Only actions with a safe reverse get Undo (status change, archive, remove from list). Money, emails and Stripe actions never do.
   - Dates DD/MM/YYYY in Australia/Sydney; money through `App\Lunar\Staff\Cents::format()`.
5. **Fix audit bug B1:** table pages that show no table until a contract is chosen skip `<x-filament-actions::modals />`. The shell layout renders the modals on every page, so "Choose contract" works.
6. **CSP:** the theme must add no new inline script. Add the Filament nonce to the three inline-script templates noted in the S2a progress note, so CSP can be enforced before 01/01/2027.

**Reuse:** `FeatureManifests`, `StaffPanelAccess`, `PanelAccess`, `ClientTheme`, `ContractBrand`, `ContractBranding`, `SignInBrand`, `SecurityHeaders`, the existing notifications in `app/Notifications`.

**New models and migrations:** none.

**Permissions:** none new. Search results and bell items are filtered by the existing policies and contract scope.

**Packages to review (rule 7):** none required. The npm side uses only what `package.json` already has (`tailwindcss`, `@tailwindcss/vite`, `vite`, `laravel-vite-plugin`). Optional and later: `pxlrbt/filament-spotlight` (command palette); not in R1.

**Tests**
- Global search: a staff member with access to contract A finds A's orders and never B's; a staff member without the orders permission finds no orders; inside hub A, results only from A. A client never sees the staff search.
- Bell: a notification is visible to its recipient only; another user's notification ID returns 404.
- Menu: each role sees exactly its allowed items (a dataset per role, both directions).
- Undo: the reverse runs only for the same person within the window, re-checks the policy, and writes an audit row; a second Undo does nothing.
- B1: a Livewire test opens "Choose contract" on Approvals, Invoices, Allowance set-up, People and Requests.
- Arch: no `{!! !!}` in the new components; every manifest `nav` entry points at a declared page.
- Browser: both panels at 1440 px and 390 px, compared with Figma `2:2`, `2:3`, `2:4`.

**Risks**
- The Lunar panel loads its own assets; a custom theme may clash with Lunar's CSS. Spike this first (half a day).
- A Filament upgrade can change view names that the theme targets. Style through Filament's CSS hooks (`fi-*` classes), not by copying vendor views.
- Search can leak across contracts if one resource forgets the scope. The two-client test covers each searchable resource.

### R2: Staff dashboard and cross-contract inboxes

**Scope**
1. **Home (Figma `2:5`):** greeting, date range (today, 7 days, 30 days, this month, last month, this financial year from 01/07, custom) and contract filter.
   - **Needs attention** tiles: awaiting Southern Uniforms approval, stuck with client approvers, to ship, payment failed, returns to inspect, invoices overdue, ShipStation errors. Each tile opens the matching filtered list, so the count and the list always agree (fixes the audit finding).
   - **KPI cards** with change against the previous period: net sales ex GST, orders, average order value, open receivables.
   - **One chart:** sales over time by contract. **Tables:** latest orders, contract health (set-up progress, expiry).
2. **Orders inbox:** all contracts, contract column and filter. Tabs as saved views: All, Awaiting approval, To ship, Payment failed, Returns, Cancelled, with count badges. Filters, search and sort persist per session. Bulk actions: approve, print packing slips (R5 provides the slip), send to ShipStation, export.
3. **Approvals inbox:** one list across contracts, with tabs "Waiting for us", "Waiting for client approvers" (fixes audit B2) and "Allowance requests". Reject needs a reason.
4. **Returns inbox:** cross-contract, with the 5-day target shown.
5. **Invoices inbox:** draft, issued, overdue, paid; ageing (current, 1–30, 31–60, 61–90, 90+ days); card payments that are not invoiced, as a tab.

**Reuse:** `StaffHomeTiles` (replaced by the new widgets), `LockedDashboard`, `StaffOrderReader`, `OrderViews`, `OrderSummary`, `OrderApprovals`, `OrdersExport`, `StaffReturnReader`, `ReturnViews`, `InvoiceStatus`, `InvoiceSender`, `AllowanceRequests`, `ContractFigures`, `StaffReportReader`, `ShipStationSyncState`, `StaffContracts` (which contracts a staff member may see). Pages replaced in place: `OrdersDesk`, `OrderApprovalsPage`, `ReturnsDesk`, `InvoicesPage`, `AllowanceRequestsPage`.

**Engine changes:** none. The cross-contract lists read through the existing staff readers, which already limit a staff member to the contracts in `StaffContracts`.

**New models and migrations:** none.

**Permissions:** existing ones. Bulk actions check the policy per record and write one audit row per record (rule 5: no query-builder bulk writes).

**Packages to review:** `flowframe/laravel-trend` (chart data; or a plain grouped Eloquent query, no package), `malzariey/filament-daterangepicker-filter` (or two date pickers and a preset select, no package). `leandrocfe/filament-apex-charts` is already installed through Lunar; using it directly makes it a direct dependency, so record it. **Recommendation:** use Filament's built-in chart widget and a plain query first; add a package only if the built-in result falls short of the Figma frame.

**Tests**
- Each tile count equals the row count of the list it opens (same query object).
- Staff with access to contract A only: A's orders, approvals, returns and invoices appear; B's never do, by list, by tile count, by export and by direct ID.
- Bulk approve: allowed role succeeds per record; other roles refused; a record that changed state meanwhile is skipped and reported.
- Date and contract filter values are validated before any query (Filament does not validate filter forms).
- Real path: place an order through `Checkout`, see it under "Waiting for client approvers", approve as the client admin, see it move to "To ship".

**Risks:** dashboard queries on Neon. Cache tile counts for 60 seconds per user and contract set; no cache across users.

### R3: Contract hub and guided new-contract setup

Two pull requests: **R3a** (hub with tabs, accounts tree, versions) and **R3b** (guided setup and builder).

**Scope, R3a: contract hub (Figma `16:2`)**
1. Contract list with health columns: status, set-up progress, people, orders this month, end date.
2. One hub per contract. Header: name, status, "Invite people" (always visible), "Preview portal". Tabs: Overview, People, Catalogue and prices (R4 fills the grid), Allowances, Orders, Invoices, Addresses, Branding (with a portal preview), Emails, History.
3. **People tab: accounts tree.**
   - Head office on top, branches and sub-agent accounts below, as a tree (owner: "accounts link like a flow chart").
   - A **"Move to" action** (pick the new parent from a list) moves a node. Drag and drop is after launch. The move is validated (same contract, no cycles, the parent allows people under it) and audited.
   - Each account has switches: "People under it" on or off (off makes a sub-agent account), type, delivery address. People are listed under their account, with invite, move between branches and leavers.
4. **History tab:** versions with effective dates, and roll back (version compare is after launch). A roll-back publishes a new version that copies the chosen snapshot; history is never rewritten.
5. **Bulk CSV import of people** (Filament `ImportAction`, contract-scoped): a staff member or client admin uploads a CSV; each row is checked (same contract, valid account, no duplicate email) and shows its own error; valid rows create held invites. The importer writes through `ClientInvitations`, one audit row per person. Formula injection is blocked on any export.
6. Links replace plain text (audit: "chosen in the catalogue", "Delivery addresses page").

**Scope, R3b: guided setup and builder (Figma `2:6`)**
1. **Stepper:** Client, People, Catalogue, Rules, Branding, Publish. Each step explains why it is asked (boss feedback: the wizard asked for things without saying why). Progress is saved after each step as a draft version; the person can leave and come back.
2. **People step:** build the accounts tree and enter admin and manager logins inline. **Invites are held and sent only on publish.**
3. **Rules step: the builder** (CMS model, owner 09/12/2026): Contract → Parts → Blocks → Fields. No wires or ports.
   - Left: block palette (premade blocks from `BlockRegistry`, plus "custom block").
   - Middle: parts; drag a block into a part; reorder inside a part.
   - **Required blocks are locked:** shown with a lock icon, cannot be removed (for example invoicing and returns).
   - Right: live preview of what a client person will see (checkout fields, who pays, delivery).
   - Below: **flow summary** in plain English ("Orders over $250.00 go to the branch manager. Allowance first, then card.").
4. **Pre-publish check:** every required part filled, catalogue not empty, at least one main admin, branding set. Each problem links to the step that fixes it. Replaces the green "Required" badges that read as done.
5. **Publish:** `ContractPublisher` publishes the version, then sends the held invites.

**Reuse:** `ContractList`, `ContractOverview`, `ContractBuilder`, `ContractVersionHistory`, `AccountsPage`, `AccountAddresses`, `ContractBrandPage`, `ContractEmailsPage`, `PeopleDirectory`, `PersonRecord`, `StaffContractAccessPage`; engine: `AccountTree`, `AccountAddresses`, `AccountLock`, `ContractParts`, `ContractPublisher`, `ContractSnapshot`, `ContractVersions`, `ContractSettings`, `BlockRegistry` and the blocks in `app/ContractEngine/Blocks`, `ClientInvitations`, `ClientMembership`, `MainAdminAlert`, `Leavers`, `ContractBranding`.

**Engine changes (named):**
1. `AccountTree`: a `move(Account, ?Account $newParent)` method with the validation above, if one does not exist.
2. `ClientInvitations`: invites can be created as "held" and released by `ContractPublisher` after a successful publish.
3. `ContractVersions`: `rollBackTo(ContractVersion)` publishes a copy of an older snapshot as a new version.
4. `BlockRegistry`: each block declares `isRequired()`; the builder reads it (the publisher already refuses a contract without required parts).

**New models and migrations:**
- `user_invitations.held_until_publish` (boolean, default false; new migration).
- `contract_setup_progress` is not needed: progress is computed from the draft version.

**Permissions:** existing contract permissions. New action-only permissions: `contracts.roll_back` (granted to super admin by default), `accounts.move`. Contract deletion keeps its TOTP step-up.

**Packages to review:** none. `saade/filament-adjacency-list` is not used (drag and drop is after launch). Filament's built-in `ImportAction` covers the CSV import.

**Tests**
- Two-client: a staff member without access to contract B cannot open B's hub, move B's accounts, read B's versions or roll B back (404 for each, by ID).
- Cross-contract: moving an account of A under a parent of B is refused.
- Held invites: no email before publish; exactly one email per person after publish; a failed publish sends none.
- CSV import: a row for another contract's account is refused; a duplicate email is refused; no email before publish; each row audited.
- Roll-back: creates a new version; the old versions are unchanged; audited.
- Required blocks: removing one is refused in the UI and in the server action.
- Real path: create a contract through the stepper, publish, accept the invite, sign in as the client admin, place an order.

**Risks:** the builder is the largest screen. Keep live preview read-only and fed from the draft snapshot, so it cannot drift from what the engine prices.

### R4: Catalogue and contract price lists

Two pull requests: **R4a** (product editor) and **R4b** (contract price list grid).

**Decision to make first (half-day spike, then Fable decides):** adopt Lunar's admin product pages, or keep our own `ProductResource` in the Figma layout.
- **For Lunar's pages:** professional, already built (media with reorder and primary image, collections tree, identifiers, availability); owner feedback asks to prefer Lunar's own screens.
- **Against:** variant data is spread over separate sub-pages, there is no variant matrix or bulk edit, and Lunar's pages write directly to Lunar models. Our catalogue writes go through `ProductWrites`, `VariantWrites`, `OptionWrites`, `ImageWrites`, `StockWrites` and `GlobalCatalogueWriter`, which validate and audit.
- **Recommendation:** keep our own one-page editor (Figma `2:7`) and reuse Lunar's models and media storage. Adopt a Lunar page only where the spike proves its writes pass through our audited models and catalogue guards (likely candidates: collections tree for product groups, identifiers).

**Scope, R4a: product editor (Figma `2:7`)**
1. Product list with thumbnails, SKU, price range, stock, status (Active, Draft, Archived) and tabs: Products, Groups, Stock, Decoration.
2. One-page editor: title, description, status, product group, media gallery (drag to reorder, primary image), options, **variant matrix** (size × colour grid with SKU, base price, stock, active toggle; "generate variants from options"), "contracts using this product".
3. **No tags and no collections** are built. Only the existing product groups are kept.
4. Bulk actions on the list: set status, add to group, archive. Each record is written through the writers in a transaction (one audit row each).

**Scope, R4b: contract price list grid (Figma `2:8`)**
1. In the hub's Catalogue tab: "Add products" picker, then a grid of every variant the contract sells, with the base price alongside the contract price.
2. Edits are pending until one **Save**. Bulk change selected rows by % or $ (preview first). **CSV import** fills the pending grid; nothing is written until Save.
3. Save asks for a **reason** (required). Every change takes effect on save. Scheduled price dates are after launch.
4. Each row calls `ContractCatalogueWrites::setPrice()` in one transaction, with one audit row per row.

**Reuse:** `ProductResource`, `VariantsRelationManager`, `ImagesRelationManager`, `ProductOptionsPage`, `ContractCatalogue`; `Catalogue`, `CatalogueBuilder`, `ContractCatalogueWrites` (`setProducts`, `setVariants`, `changeVariant`, `setPrice`, `overview`), `GuardedUnitPrice`, `Cents`, `MoneyInput`; `filament/spatie-laravel-media-library-plugin` (installed).

**Engine changes (named):** none. Pricing (`GuardedUnitPrice`) is unchanged.

**New models and migrations:** none.

**Permissions:** existing catalogue and contract-catalogue permissions. **Client admins can never change prices** (see section 7).

**Packages to review:** none. Filament's built-in `ImportAction` and `ExportAction` cover CSV; both need explicit contract scoping and `preventFormulaInjection()` on exports.

**Tests**
- Money: % and $ bulk changes round to whole cents on the server; the browser's preview figures are never trusted; negative or zero prices refused.
- Two-client: a staff member without access to contract B cannot price B's variants or import into B. A variant not sold by the contract is refused.
- Client roles: every client role is refused on every price endpoint (403/404).
- Real path: change a price with a reason; check the shop shows the new price and the audit row holds the reason.

**Risks:** the variant matrix is the largest single UI piece. Large contracts may sell thousands of variants; the grid paginates and groups by product.

### R5: Orders, comments and packing slip

**Scope (Figma `2:9`; comments from design v2)**
1. **Order page (staff):** header with order number, contract, status badges (approval, payment, fulfilment) and primary actions; main column with line cards showing **who paid per line**, fulfilment cards with tracking, a payment card (Stripe charges and refunds, invoice link) and the **timeline**; side column with person, branch, delivery address, PO number and custom checkout fields.
2. **Timeline:** one merged list of audit events (readable, not raw field dumps), state changes, shipments and comments.
3. **Order comments with visibility:**
   - Three audiences: **"Person and their admins"** (the person, their approver and client admins), **"Client admins only"**, and **"Internal (Southern Uniforms only)"**.
   - Default is "Internal (Southern Uniforms only)" for staff. A client's own comment is always "Person and their admins".
   - On single orders and on bulk orders (one thread for the whole batch, shown on each order in it).
   - Comments visible to clients notify them (bell and email, by preference). Comments cannot be edited; a mistake is corrected with a new comment. Deleting one is a soft delete by its author within 10 minutes, audited.
4. **Packing slip:** a printable page and PDF for one order. The bulk packing-slip PDF is after launch.
5. Fixes from the audit: hide Refund when nothing is refundable (order #14); "Cover a paid item" picks a line, not a typed internal item number; the "Post , tracking" typo; a back link.

**Reuse:** `OrderDeskRecord`, `OrderScreens`, `OrderSummary`, `OrderViews`, `PayerSplit`, `OrderStates`, `OrderStateChange`, `RefundCap`, `StaffRefunds`, `RefundRequests`, `CoveredUnits`, `Shipment`, `ShipmentLine`, `TaxBreakdowns`, `ActivityLog`, `InvoicePdf` (PDF pattern), `ReturnSlipData` (slip pattern), `BulkOrders`.

**Engine changes (named):** `BulkOrders` records a batch row and stamps each order it places with the batch ID, so a bulk order has one thread. No pricing or rule change.

**New models and migrations:**
- `order_batches`: `contract_id`, `placed_by_user_id`, `batch_key` (unique per contract), timestamps. `order_details.order_batch_id` nullable FK (or the equivalent order-side table).
- `order_comments`: `contract_id` (NOT NULL, FK), `order_id` nullable, `order_batch_id` nullable (exactly one set, check constraint), `author_type`/`author_id` (staff or client user), `visibility` (`person_and_admins`, `client_admins`, `internal`), `body` (plain text, max 2,000 characters, escaped on output), `deleted_at`. Composite FK so the order or batch belongs to the same contract. Audited.

**Permissions:**
- Staff: `orders.comment`, `orders.comment_internal`, `orders.comment_client_admins`.
- Client: a person may comment on their own orders; an approver or admin on orders they may already see (existing `OrderViews` rules). A person never sees "Client admins only" comments. Clients never see or receive internal comments, in the page, the bell, emails, exports or search.

**Packages to review:** none (`barryvdh/laravel-dompdf` is approved). `tapp/filament-auditing` is not needed: the merged timeline is built.

**Tests**
- Visibility: an internal comment is invisible to every client role, and a "Client admins only" comment is invisible to the person and approvers who are not client admins, by page, Livewire call, notification payload, email and export; a "Person and their admins" comment is visible to the person and their approver, and not to a person in another branch without rights.
- Two-client: commenting on, reading or listing comments of contract B's orders or batches from contract A is refused by ID.
- Bulk order: the batch thread shows on every order in the batch, and only there.
- Refund button hidden when the refundable amount is 0 cents; the server refuses anyway.
- Real path: bulk order through `BulkOrders` → comment for "Person and their admins" → client admin sees it and is notified.

**Risks:** comment text is user input shown to other people. Plain text only, escaped, no Markdown. Rate limit comment posting.

### R6: Recovery and super admin (split into R6a and R6b)

**R6a (launch)**
1. **One Trash** across all types (contracts, accounts, people, products, roles, staff, addresses, allowance records) with filters by contract, type, person and date. Restore needs a fresh TOTP code (`StepUp`), as today.
2. **Stripe test and live key sets (folds in S2b):** two named sets, one active; switching sets needs TOTP; keys encrypted; the UI never shows a full key. S2c (AES-256-GCM, Argon2id) stays its own task and is on the launch list.
3. **Super admin profile and recovery codes:** a super admin keeps their own profile page and can view and regenerate their MFA recovery codes (each action needs a fresh code).
4. Audit fixes: a deleted role missing from the bin; `PersonAddress`, `AllowanceGroup`, `AllowanceRule` and `AllowanceGroupProduct` gain soft deletes.

**R6b (only if time allows; otherwise after launch)**
1. **Settings hub:** business details, staff and roles (role builder from templates; at least two super admins), integrations, email templates, security.
2. **Readable activity timeline:** plain sentences ("Priya changed the price of Scrub top · Navy · M from $32.00 to $34.00. Reason: supplier increase."), filters, and "Undo" on reversible entries. Undo is offered only when the field still holds the "after" value; otherwise the entry offers "Restore this value" with a warning. An undo is audited.

**After launch:** sign-in history, notification preferences.

**Reuse:** `RecycleBin`, `RecycleBinRecord`, `Recoverable`, `RestoreAuditValues`, `AuditRebuild`, `RestoreGrants`, `StaffRestoreGrant`, `StepUp`, `ActivityLog`, `StaffActivityLog`, `ClientActivityLog`, `StaffAudit`, `AuditChain`, `SuperAdminFloor`, `StaffRoles`, `StaffPermissions`, `Integrations`, `ManageIntegrations`, `IntegrationSetting`, `BusinessDetailsStore`, `SecurityEvents`, `SessionLimits`. Pages replaced in R6a: `RecycleBinPage` (both panels), `IntegrationsPage`. R6b replaces `BusinessDetailsPage`, `StaffResource`, `RoleResource`.

**Engine changes (named):** `RecycleBin` lists across contracts for staff who may see them; soft deletes on the four models above; `Integrations` stores two key sets.

**New models and migrations:** soft-delete columns on the four models; key-set columns on `integration_settings`. No `notification_preferences` table before launch.

**Permissions:** existing restore rules (super admin by default, delegable only by the super admin, never passed on by a client admin). New: `integrations.switch_mode` (super admin only).

**Packages to review:** none.

**Tests:** restore without a fresh code refused; restore with a code used twice refused; client top admin with a grant restores only their own contract's records and never another's; a client admin cannot grant restore; the last two super admins cannot be removed; switching Stripe sets audited and TOTP-gated; recovery codes need a fresh code; a person cannot open another person's profile.

**Risks:** R6b "Undo" on an old change can conflict with later changes (see above).

### R7: Act on behalf (impersonation)

**Decision (Fable, 12/12/2026):** build our own. Install no package. `stechstudio/filament-impersonate` is not adopted (see `docs/plans/package-review.md`): it supplies none of the required controls and assumes one guard. `lab404/laravel-impersonate` is not used either (one guard, no controls). This is security-critical work: Opus review, then Fable.

**Scope (design v2)**
1. A staff member with the `act_on_behalf` permission opens a client person (hub People tab or person record) and chooses "Act on behalf".
2. The dialog asks for a **reason** (required, 10–500 characters) and a **fresh TOTP code**. The server consumes the code once (`StepUp::confirm()` then `consume()`, action `act_on_behalf`, target the membership).
3. The server signs the person in to the client guard (`web`) in the same browser session and regenerates the session ID. The staff guard stays signed in. One session per staff member: a second start is refused.
4. A **banner that cannot be dismissed** shows on every client page: "You are acting for Priya Shah (Coastal Care Health). Started 10:42 am, ends 11:12 am. Reason: … [End]".

**Required server-side controls (all enforced by the server, never only hidden in the UI)**
1. `act_on_behalf` permission: super admin only by default. Granting it needs a fresh TOTP code.
2. Fresh TOTP code, consumed once.
3. Reason of 10 to 500 characters.
4. **30-minute limit**, no extension, checked on every request and every Livewire call.
5. One session per staff member.
6. Audit rows carry `acting_staff_id`, and `AuditChain` includes it inside the hash chain.
7. **Refused while acting:** change of password, email, MFA or recovery codes; accepting terms; the person's saved card; every step-up action (restore, delete); changes to roles and permissions; opening the staff panel as the person.
8. No "remember me" cookie. No sign-in email or sign-in security event for the person. No change to the person's own sessions: their other sessions stay open.
9. The session ends when the staff member presses End, signs out, loses the permission, or loses access to the contract; it also ends when the limit passes.
10. **Never** acts for staff, leavers, or a person in a contract that has ended.
11. No email goes to the person.
12. Super admins are alerted when a session starts (`SecurityAlerts`).
13. The session shows in the client admin's activity log of that contract.

**Ends cleanly:** the client guard is signed out, the session row is closed with its end reason, and the staff member returns to the person's record.

**Reuse:** `StepUp`, `ClientAccess`, `ClientMembership`, `PanelAccess`, `StaffContracts`, `EntryPointUserResolver`, `AuditRow`, `AuditChain`, `SecurityEvents`, `SecurityAlerts`, `SessionLimits`, `TermsAcceptance`, `PersonRecord`, `ClientActivityLog`.

**Engine changes (named):** `EntryPointUserResolver` and `AuditRow` record the acting staff member; `AuditChain` includes the new column in the hash for new rows. No money or rule change. Card payment, terms acceptance and the other refused actions check `ActingOnBehalf::active()` and refuse.

**New models and migrations:**
- `act_on_behalf_sessions`: `contract_id` (NOT NULL, FK), `staff_id`, `user_id`, `membership_id` (same contract, composite FK), `reason`, `started_at`, `expires_at`, `ended_at`, `end_reason`, `ip_address`, `user_agent`. Audited; no update except the end fields.
- `audits.acting_staff_id` nullable (new migration; the existing migration is never edited). The app's database user keeps no UPDATE or DELETE on `audits`.

**Permissions:** `act_on_behalf` (staff, action-only, super admin only by default).

**Packages to review:** none (decision above).

**Tests**
- Both directions: a staff member with the permission, a fresh code and a valid reason starts a session; without the permission, without a code, with a reused code, or with a short or long reason, refused. Every client role is refused. A second session for the same staff member is refused.
- Two-client: a staff member with access to contract A only cannot act for a person in contract B (by membership ID and by user ID).
- During the session: every refused action above is refused by the server; every allowed action writes an audit row with `acting_staff_id`, and the hash chain verifies.
- Time limit: after 30 minutes the next request and the next Livewire call end the session. Losing the permission or the contract access ends it on the next request.
- No remember cookie, no sign-in email, and the person's other sessions are unchanged.
- Never targets staff, leavers or ended contracts.
- End: the client guard is signed out; the staff guard is still signed in; the session row is closed once.
- Real path: act for a person, place a company-paid order through `Checkout`, end, and check the order's timeline shows "by Southern Uniforms staff on behalf of".

**Risks:** high. Session fixation is handled by regenerating the session ID. The client panel's required MFA must not force the acting staff into the person's MFA set-up page: that route is refused while acting.

### R8: Client portal rebuild (brand-themed)

Two pull requests: **R8a** (shop, product page, cart and checkout, my orders) and **R8b** (approvals, team allowances, invoices and spend, people and branches). Design v2 client frames are required first.

**R8a and R8b may be theme-only if time is short** (new theme and shell, same screens).

**Scope**
1. **Shop:** catalogue by product group with contract prices; **allowance meter** always visible (used, remaining, period end).
2. **Product page:** gallery, size and colour pickers, size chart, price, "covered by allowance" hint.
3. **Cart and checkout:** who pays per line (allowance first, then card; or company pays), custom fields from the contract, delivery address set by the contract (never home unless the contract allows it), terms.
4. **My orders:** status, tracking, returns within the window, **comments visible to the person** (from R5). Shows $0.00 or the amount the person paid; no "who pays" column (boss feedback).
5. **Admin and approver screens:** approvals (approve, reject with reason, edit quantities), team allowances and top-up requests, invoices with ageing and statements, spend reports, people and branches within the access ceiling.
6. Every screen uses the contract's brand slot and logo.

**Reuse:** `Shop`, `ProductPage`, `CartPage`, `CheckoutPage`, `OrderConfirmationPage`, `MyOrders`, `TeamOrders`, `BulkOrder`, `OrderApprovalsInbox`, `MyAllowance`, `TeamAllowances`, `ContractInvoices`, `SpendSummary`, `PeopleResource`, `ClientRoleResource`, `ClientOverview`, `Returns`, `ReturnSlip`, `MyDetails`; engine: `Storefront`, `Checkout`, `CheckoutPreview`, `PayerSplit`, `Balance`, `Allowances`, `AllowanceRequests`, `OrderApprovals`, `WhoMayOrder`, `DeliveryChoice`, `CheckoutFields`, `ClientFigures`, `SpendReport`, `ClientAccess`, `ClientPermissions`, `ClientTheme`.

**Engine changes:** none.

**New models and migrations:** none.

**Permissions:** existing client permissions and the access ceiling.

**Packages to review:** none.

**Tests:** existing journey tests must stay green unchanged (they prove the rebuild did not change rules). New: allowance meter equals `Balance` for the person; a person never sees another person's orders or comments; an approver sees only their branch; two-client by ID on every page.

**Risks:** the Stripe card form in Livewire (a known issue in 13A). Keep the existing mount fix and test card entry in test mode in the browser walk-through.

### R9: Auth screens (both panels, branded)

**Scope (design v2):** sign in, MFA set-up (QR and recovery codes), MFA challenge, request reset, reset password, invite accept (set password, then MFA set-up), expired-invite page with "ask for a new invite". Staff screens use Southern Uniforms navy; client screens use the contract brand from `SignInBrand`.

**Reuse:** `App\Filament\Auth\Login`, `RequestPasswordReset`, `ResetPassword`, `AuditedAppAuthentication`, `BrandedSignInController`, `BrandLogoController`, `SignInBrand`, `ClientInvitations`, `StaffInvitations`, `PasswordReset` notification, `resources/views/invitations`.

**Engine changes:** none. **New models:** none. **Permissions:** none. **Packages:** none.

**Tests:** existing sign-in, MFA and invite tests stay green unchanged; brand shown only for a valid contract address; no account enumeration (same message for unknown and known emails); expired invite shows the help contact.

**Risks:** low. Do not copy Filament's auth views; style them through the theme and render hooks.

### R10: Reports and analytics (after launch)

**R10 moves to after launch** (Fable, 12/12/2026). Report subscriptions are after launch too. The spend report refund fix below is **not** deferred: it is a separate fix task now.

**Scope:** a Reports area with one page per report: chart on top, table below, filters (date range with comparison period, contract, branch, product, status), CSV and XLSX export, and optional scheduled email.

Reports: sales over time (ex and inc GST); sales by product, variant and size; by contract, branch and person; payer split (company, allowance, person's card); allowances issued, used, remaining and expiring; returns rate and reasons; approval turnaround; fulfilment time and late orders; invoice ageing; stock on hand and low stock; Stripe payments, refunds and failures. Client admins get their own-contract subset.

**Reuse:** `StaffReports`, `SpendSummary`, `ContractFigures`, `ClientFigures`, `ReportLines`, `ReportsExport`, `StaffReportReader`, `SpendReport`, `OrdersExport`, `TeamOrderExporter`, `ContractExporter`, Filament `ExportAction`.

**Engine changes:** none. Fix the audit finding first: "Spend by branch and month" does not subtract a refund, and Employee Pays shows $0.00. That is a money bug; it is raised now as its own fix task and is not left for R10.

**New models and migrations:** `report_subscriptions` (user, report, filters, frequency) only if the owner wants scheduled emails (Fable decides).

**Permissions:** existing report permissions; exports scoped with `modifyQueryUsing()` and the contract scope; formula injection prevented.

**Packages to review:** as R2 (only if R2 adopted one).

**Tests:** each figure equals the same figure computed from orders in a real-path journey (including a refund); two-client on every report and export; a client admin's export holds only their contract.

**Risks:** slow queries at scale. Add a nightly summary table only when a report becomes slow.

## 5. Engine changes, all in one place

| Stage | Change |
| --- | --- |
| R1 | none |
| R2 | none |
| R3 | `AccountTree::move`; held invites released by `ContractPublisher`; `ContractVersions::rollBackTo`; `BlockRegistry` required flag read by the UI |
| R4 | none |
| R5 | `BulkOrders` writes an `order_batches` row; `order_comments` |
| R6a | cross-contract `RecycleBin` for staff; soft deletes on four models; two Stripe key sets |
| R7 | `audits.acting_staff_id` in `AuditRow`, `EntryPointUserResolver`, `AuditChain`; card payment and terms refuse while acting |
| R8, R9 | none |

Everything else in `app/ContractEngine`, `app/Orders`, `app/Allowances`, `app/Payments`, `app/Invoicing` and `app/Returns` is called, not changed.

## 6. Definition of done (every stage)

1. All AGENTS.md checks pass: `herd php artisan test` (php83 binary in worktrees), Pint, Larastan, `composer audit`, the secret scan, and the arch tests (manifests, `canAccess()`, raw SQL allow-list).
2. **Both directions of every permission** and **two-client tests** for every new page, action, model and Livewire method.
3. **Real-path tests** through `Checkout`, `ContractPublisher`, `BulkOrders` and the other real services, not helpers that skip them.
4. **Browser walk-through with screenshots** of every screen in the stage, at 1440 px and 390 px, for each role that can open it (super admin, staff, client admin, approver, employee), stored on the PR. A fresh reviewer acting as a non-technical user follows the testing guide and reports anything confusing.
5. **Design review** against the Figma frames and the benchmark (Shopify admin, BigCommerce B2B): spacing, type, colours, empty states, one primary action.
6. **Docs:** `docs/features/task-r<N>-<name>.md` with every button (what, why, who, how to reverse, how it is tested), and an update to `docs/demo/testing-guide.md`.
7. **Reviews:** Opus interim review (security-critical for R3, R4, R6, R7), fixes, a new reviewer until clean, then the Fable final review. Marked "Interim review (Claude subagent); Codex re-review pending".
8. **Owner sign-off** on the PR after the owner (or Fable quoting the owner) has used the screens. Without it, the stage is not done, even with green CI.

## 7. Decisions taken for the owner

1. **Menu and hub: approved.**
   - **Decision:** build the 10-item menu and one contract hub per contract, as drawn in Figma `2:4` and `16:2`.
   - **Reason:** the owner said "the current direction is very good, go ahead and build" after seeing design v1, which contains both. The audit found 29 menu items grouped by table and several tasks that took 4 or more clicks or were not findable; the hub brings each to 1 or 2 clicks.
2. **Who pays: keep two options now; per-product-group split later.**
   - **Decision:** the "Who pays" block offers (a) allowance first, then the person's card, and (b) company pays. A split by product group (for example company pays for tops, the person for extras) becomes a later block.
   - **Reason:** these two options are built, tested and used by the three demo contracts. The boss asked for one contract-level choice instead of per-product settings (09/12/2026). The block model (owner, 09/12/2026) lets a new split be added later without changing existing contracts (YAGNI now).
3. **Client admins cannot change contract prices. Staff only.**
   - **Decision:** every price and catalogue change is a Southern Uniforms staff action, with a reason. Client roles are refused on every price endpoint, and tests prove it.
   - **Reason:** the boss said the main client admin "can never change the catalogue", and once a contract's products are set "only SU admins can change them, and every change must attach proof/reason" (09/12/2026).
4. **Inter for the interface.**
   - **Decision:** Inter (tabular numbers for money) for all UI text; Geist Mono for order numbers and SKUs; Scada, the Southern Uniforms brand font, only in the logo and marketing pages.
   - **Reason:** this is the type in the approved Figma foundations (`22:278`). Inter is designed for dense screens and has tabular figures. Both fonts are free (SIL Open Font License) and are self-hosted, so the budget and CSP rules hold.
5. **Brand green: `#8FB949`, for accents only.**
   - **Decision:** `#8FB949` (Figma `leaf/500`) is the accent green, with `#F3F8EA` (leaf 50) and `#5E8A24` (leaf 700) as tints. Navy `#242256` stays the primary colour for buttons and links.
   - **Reason:** `docs/brand.md` records `#8FB949` taken from the logo pixels (`public/images/brand/logo.png`), and the Figma file uses the same value. White text on this green fails contrast, so it is used only for charts and small marks.
   - **Owner to confirm, not blocking:** `docs/brand.md` also records `#A2E332` on the website's icons, and asks the owner which green is official and whether an SVG logo exists. The build uses `#8FB949` until the owner answers; changing it later is one token.

## 8. Open questions (Fable first, owner only if Fable cannot answer)

1. Built assets on cPanel: **decided: upload the CI build** (`public/build`) with each release.
2. Act on behalf: decided in R7. No email goes to the person. Super admins are alerted. The session shows in the client admin's activity log.
3. Act on behalf for a person who has not accepted the terms: decided in R7. Accepting terms for the person is refused while acting; ordering stays blocked as today.
4. Scheduled monthly spend emails to client admins: after launch.
5. More than one stock location: not planned (Lunar has one stock figure per variant).
6. Official green and SVG logo (owner; not blocking). The build uses `#8FB949`; owner to confirm against `#A2E332`.

## 9. Checklist

- [ ] Plan review (fresh Claude subagent, then Fable): Fable changes applied 12/12/2026
- [ ] Design v2 frames: one Fable approval for all (section 10.5)
- [ ] R1 theme and shell
- [ ] R2 dashboard and inboxes
- [ ] R3a contract hub, accounts tree, CSV import of people
- [ ] R4b price list grid (with R5)
- [ ] R3b guided setup and builder
- [ ] R5 orders, comments, packing slip
- [ ] R7 act on behalf (with R9)
- [ ] R9 auth screens
- [ ] R8a client shop and checkout (with R6a)
- [ ] R6a Trash, Stripe key sets, super admin profile (with S2b)
- [ ] R4a product editor
- [ ] R8b client admin screens
- [ ] R6b settings hub, readable timeline (if time allows)
- [ ] Separate fix task now: spend report refund and Employee Pays figures (money bug from the audit)
- [ ] Launch list tasks: B4c (freight, decoration) and S2c (AES-256-GCM, Argon2id)
- [ ] Feature freeze 03/01/2027; last week for staging, CSP enforcement, cPanel release and B4c

## 10. Amendments of 12/12/2026 (Fable review, acting for the owner)

1. **Launch order:** R1 → R2 → R3a → R4b → R3b → R5 → R7 → R9 → R8a → R6a → R4a → R8b. After R3a, three pairs run in parallel worktrees: R4b with R5; R7 with R9; R6a with R8a.
2. **Cut to after launch:** R10; scheduled price dates; drag-and-drop accounts tree (use a "Move to" action; the `saade` package is not used); version compare; sign-in history; notification preferences; report subscriptions; bulk packing-slip PDF. The spend report refund fix stays now, as a separate task.
3. **R6 is split.** R6a (one Trash, Stripe key sets, super admin profile and recovery codes) is for launch. R6b (settings hub, readable timeline) only if time allows. R4a and R8b may be theme-only if time is short.
4. **Feature freeze is 03/01/2027.** The last week is for staging, CSP enforcement, the cPanel release and B4c. B4c (freight, decoration) and S2c join the launch list.
5. **Design v2 frames:** one Fable approval covers all of them. The build does not wait for the owner.
6. **R7:** build our own; install no package. The required controls are in the R7 section.
7. **Order comments** have three audiences: "Person and their admins", "Client admins only", "Internal (Southern Uniforms only)".
8. **R3a** gains a bulk CSV import of people (Filament `ImportAction`, contract-scoped).
9. **Tags and collections:** build none. Keep the existing product groups only.
10. **Confirmed:** menu and hub; who-pays options; client admins cannot edit prices; Inter; brand green `#8FB949` (owner to confirm against `#A2E332`, not blocking). Open question 1: upload the CI build.
11. **Workflow for every stage:**
    - One Sonnet builder writes the tests first, then builds.
    - The builder does a browser walk-through at 1440 px and 390 px for each role, with screenshots on the PR.
    - One fresh review per stage: Opus for R3, R4b, R5, R6a and R7; Sonnet for the others. It also checks design and use by a non-technical person.
    - A re-check covers the fixed points only.
    - One Fable merge review covers each batch of 2 to 3 PRs.
    - Haiku does lookups.

## 11. Design v2 approval (Fable, acting for the owner, 12/12/2026)

Design v2 is approved, with these fixes applied in code by the builder:

1. Order comments: the composer, badges and filter tabs use exactly three audiences: "Person and their admins", "Client admins only", "Internal (Southern Uniforms only)".
2. Comments: Edit and Delete both have a 15-minute window. An edited comment shows "edited" and keeps its history. The audience cannot change after posting.
3. Stripe live key set: no "Send test refund". Show a read-only "Check connection" instead.
4. Act on behalf: the modal and the banner use one wording. The modal lists every refused action, or says "account, security and role settings".
5. Shop: show the low-stock tag and the payer tag together.
6. The builder also covers comments on bulk orders and checkout while acting. Neither is drawn.

Decisions on the open questions:

1. While acting, card payments are off, for saved and new cards. If the cart needs the person's card, refuse the order and keep the cart. The employer pays the excess only where the contract already says so.
2. Acting has a fixed 30-minute limit with no extension. The banner warns at 5 minutes. A new session needs a new code and reason.
3. Trash keeps items for 30 days, and for 90 days for contracts, people and price lists. Orders, invoices and payments never go to trash.
4. Client admins may raise allowances only when a contract setting allows it. The setting is off by default. Southern Uniforms sets a per-person cap. Each raise needs a reason and is audited.
5. When there are two approvers, the branch manager or the main admin may approve. The first decision is final and locked. A later attempt shows "already decided by [name]". Nobody approves their own order.
