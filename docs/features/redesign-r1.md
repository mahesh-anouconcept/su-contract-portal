# Redesign R1: theme and shell

- **Theme:** one Vite-built Filament theme per panel (`resources/css/filament/staff/theme.css`, `.../portal/theme.css`). Both import `resources/css/tokens.css` (Figma design v1 colours, shadows, focus ring) and `shell.css`. Inter is self-hosted in `resources/fonts` (SIL Open Font License), so the content security policy has no font host. Who: everyone. Reverse: remove `viteTheme()` in the two panel providers.
- **Build:** `npm run build` writes `public/build` (not committed). CI builds it; the release uploads the CI build for the same commit, because cPanel has no Node.
- **Staff sidebar:** the dashboard, then three headings: Work (orders, approvals, returns, invoices, dispatch, people directory, allowance requests), Manage (contracts, products, reports and contract set-up screens), Admin (activity log, recycle bin, settings, staff, roles). Each page keeps its own `canAccess()`; a screen the person may not use stays hidden. Tested by `ShellNavigationTest` against the list of screens the sidebar showed before.
- **Bell:** the staff top bar has the Filament notification bell, polling every 30 seconds.
- **Search:** staff global search stays off until every searchable resource is limited to the person's contracts.
- **Status colours:** `color()` on `OrderState`, `ContractStatus`, `RefundStatus`, `InvoiceStatus::color()` and `OrderReturn::statusColor()`. Tested by `StatusColourTest`.
- **Client panel colour:** `ClientTheme` still sets the primary colour from the contract brand.
