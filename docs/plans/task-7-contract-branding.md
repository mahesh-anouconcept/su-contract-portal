# Task 7: Contract branding (each client's portal looks like theirs)

**Why:** each client's staff should feel they are in *their* uniform portal, from the first screen.

## What a contract can set (super admin, contract setup)
- **Display name,** for example "Aeralife Uniforms".
- **Logo:** PNG, JPG or WebP, at most 1 MB.
  - **SVG is refused,** because an SVG file can carry scripts.
  - Every upload is re-encoded on the server, which strips hidden content. It is stored under a random name.
- **Primary colour** (hex). Saving is refused unless white text on that colour passes WCAG AA contrast (4.5:1), so buttons always stay readable.
- **Accent colour:** optional, used for highlights only.
- **Portal address slug,** for example `/c/aeralife`. It is unique and chosen by the super admin.
- Every setting is audited. The previous logo is kept, so a change can be undone.

## Where the brand appears
- **Before sign-in:** `/c/{slug}/login` shows that client's logo and colours.
  - An unknown slug shows the plain Southern Uniforms page, the same as for any wrong address.
  - Signing in only succeeds for a member of that contract (task 4).
- **After sign-in:** the client panel header, colours and page title follow the person's current contract.
- **Emails** (invitations, order confirmations) and **order PDFs** (later tasks) carry the client logo.
- **Footer:** "Supplied by Southern Uniforms" in small text (owner to confirm).
- **No branding set:** the Southern Uniforms brand is used (`docs/brand.md`).
- **The staff panel (Lunar) always uses the Southern Uniforms brand.**

## How (reuse Filament)
- The client panel sets `->brandName()`, `->brandLogo()` and `->colors()` from closures that read `ContractContext`. These are Filament 4's own options, so no package is needed.
- Logos are stored on a non-public disk. A small controller serves them only for a known slug or the active contract, and only as image types.

## Tests
- A's sign-in page shows A's logo and never B's.
- A signed-in user of A sees A's brand. An unknown slug gets the default page.
- SVG, renamed files (PHP content with a `.png` name), oversized files and colours with poor contrast are all refused.
- A's logo URL can't be fetched as another contract.
- Only the super admin can change branding, and every branding change is audited.

## Not now
- Custom domains per client (for example `uniforms.aeralife.com`): they need DNS and SSL work on the host. Possible later.
- Per-client fonts.
