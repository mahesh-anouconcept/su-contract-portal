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

## Revision 1 (Codex plan review: 6 points, all accepted)
1. **No guessable addresses.**
   - The sign-in address is `/c/{entry_key}/login`. The `entry_key` is a random 24-character key per contract, not a readable name, and the super admin can **rotate** it (audited). That is simpler than a signed link, and it can be reset per contract.
   - An unknown or old key shows the same plain Southern Uniforms sign-in page. The readable slug is dropped.
2. **Logos are served only:**
   - on the branded sign-in page, for that entry key, with the image's address carrying the key, or
   - after sign-in, through a route that checks the person's membership of the active contract.

   No route serves a logo by contract ID or name alone.
3. **The guest brand lookup is separate from contract context.**
   - The branded sign-in page only reads the brand. It never sets `ContractContext`.
   - After the password and MFA are checked, membership of *that* contract is verified before any context is set.
   - Test: a member of contract A who signs in through B's address gets no session for B.
4. **Image size limits.**
   - Before decoding, the image header must show a maximum of 2000×2000 pixels and 4 million pixels in total.
   - The 1 MB limit applies at the upload endpoint, including Livewire's temporary upload.
5. **No script injection.** Both colours must match exactly `^#[0-9A-Fa-f]{6}$` on the server. Display names are escaped everywhere, and there is no raw output anywhere in branding.
6. **PDF branding** moves to the task that creates order PDFs. Task 7 brands the panel and emails.

## Revision 2 (Codex round 2)
- **Signed and keyed.** The branded sign-in link is a Laravel signed URL (`URL::signedRoute`) that also carries the rotatable entry key. A request is branded only when the signature is valid **and** the key is current. Rotating the key revokes every old link.
- **Emails embed the logo** as an inline attachment, read from private storage with Laravel's `$message->embed()`. No logo URL or entry key appears in any email, so mail proxies never see the key.
- **The guest logo address is also signed and keyed.** The branded sign-in page links the logo with its own `URL::signedRoute`, carrying the current entry key. The logo route checks its own signature and the current key.
  - Refusal tests: an unsigned logo URL with the current key, and a signed logo URL with a rotated key.
