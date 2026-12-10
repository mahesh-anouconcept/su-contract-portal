# Branded sign-in page (Task 7B)

A contract's people can sign in on a page that shows their own logo, name and colours from the first screen.

| Button, screen or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Branded sign-in link (shown on Contract branding) | A signed link `/c/{key}/login` for the contract. Opening it remembers the contract for this browser and goes to the normal sign-in page, which then shows that contract's brand. The link is shown only to staff who may change branding | The client feels they are in their own portal before they sign in | Staff with "Change a contract’s logo, colours, name and help contact" give the link to the client | Reset the link | `BrandedSignInTest`: shows A's brand and never B's; never sets the contract context |
| Create or reset sign-in link | Makes a new random 24-character key. Every earlier sign-in and logo link stops working at once. Audited with the old and new key | A leaked or old link can be cancelled | Same staff | Reset again (new links must be sent) | `BrandedSignInTest`: old links, old logo links and the new link; audit row with the actor; view-only staff refused |
| Wrong address | An unsigned, tampered, old, unknown or closed-contract address goes to the plain Southern Uniforms sign-in page, the same as any wrong address | Nothing reveals which keys exist | Automatic | n/a | `BrandedSignInTest` (five kinds of bad address) |
| Signing in through an address | After the password, again at the one-time code and at the final sign-in, the person must be a member of that contract. Otherwise they get the same "these details are wrong" failure as a bad password and no session. A refusal like this counts as a failed attempt towards the account lock (10 in 15 minutes), so a member who keeps using the wrong contract's address can be locked out for 15 minutes | A member of one client can never sign in through another client's address | Automatic | Sign in at the plain address or their own contract's address | `BrandedSignInTest`: A's member through B's address and the reverse get no session, at the password, the code and the final sign-in; the same error as a wrong password; own address works |
| Sign-in logo (`/c/{key}/logo`) | Serves the logo as an image only when the address is signed and the key is current | Logos are private to the sign-in page | Guests | Reset the key | `BrandedSignInTest`: unsigned, tampered, swapped key, rotated key and contract-id addresses refused |

**Rules:**

- **Guests only read the brand.** The sign-in pages never set the contract context; the context is set only after sign-in, from the person's own membership.
- **The link is signed and keyed.** A request is branded only when the signature is valid and the key is the contract's current one.
- **Temporary uploads:** Livewire accepts only PNG, JPG or WebP files of at most 1 MB for any upload, and SVG is not previewable.
