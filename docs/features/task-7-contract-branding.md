# Contract branding (Task 7)

Each contract can set how its client portal looks: a display name, a logo, colours and a help contact. A contract with nothing set uses the Southern Uniforms brand (`docs/brand.md`). The staff panel always uses the Southern Uniforms brand.

| Button, screen or rule | What it does | Why | Who | How to reverse | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Contract branding (staff panel, `/admin/contract-branding?contract=…`) | Shows a contract's brand: name, colours, help contact and logo. "Choose contract" switches contract | Staff can see exactly what a client's people see | Staff with "See each contract’s brand" (MFA required) | n/a | `ContractBrandingTest`: both directions of the permission, guests, no MFA |
| Edit branding | Sets the display name, primary colour, accent colour, logo, "Remove the current logo" and the help contact (name, email, phone). Empty fields go back to the Southern Uniforms defaults | Each client's people feel they are in their own portal | Staff with "Change a contract’s logo, colours, name and help contact" | Edit again. Every change is audited before and after. A replaced logo file is kept, so the old one can be put back | `ContractBrandingTest`: saved only with the permission (view-only, no MFA and other roles refused), the chosen contract only, audit rows with the actor |
| Colours | Both colours must be exactly `#RRGGBB`. The primary colour is refused if white text on it is below 4.5:1 contrast (WCAG AA) | Buttons stay readable, and a colour can never carry CSS | Automatic | Choose another colour | `ContractBrandingTest`: names, short codes, trailing newline, `;`, `}`, `</style>`, lists and too-light colours refused; the database refuses a bad colour too |
| Logo | PNG, JPG or WebP, up to 1 MB and 2000 by 2000 pixels. The server checks the file's real content, decodes it and saves a fresh PNG under a random name on private storage. **SVG is refused.** | An image file can hide scripts or code | Same as Edit branding | Upload another, or remove it | `ContractBrandingTest`: SVG, HTML, PHP, text and renamed files refused; code appended to a real PNG does not survive; oversize and too-large images refused |
| Client panel brand | After sign-in the header name and logo, the primary colour and the page title follow the person's own contract. The footer shows the help contact and "Supplied by Southern Uniforms" (only when the contract has a brand) | Clients see their own brand | Automatic for everyone signed in to a contract | Staff change the brand | `ContractBrandingTest`: A sees A's brand and never B's; plain Southern Uniforms when nothing is set; display name and help contact shown escaped |
| Logo address (`/brand/logo`) | Returns the signed-in person's own contract logo as an image (`nosniff`, no scripts). There is no contract in the address, so another contract's logo can't be asked for | Logos are private | Anyone signed in to a contract | n/a | `ContractBrandingTest`: other contract's person gets 404 even with `?contract=`; guests are sent to sign in |

**Rules:**

- **Colours reach CSS only through `ContractBrand`,** which checks `#RRGGBB` again every time it reads, so a bad database value falls back to the default. The database also refuses it.
- **Plain text only.** Names and the help contact have control characters removed and are always shown escaped.
- **Permission before logo (Task F1):** `save()` checks the permission before it decodes or stores a logo, so a person who may not save never writes a file (it still checks again under the row lock). Tested in `ContractBrandingTest`.
- **Help email link (Task F1):** the `mailto:` address is URL-encoded (`rawurlencode`) in both footers, and the visible text stays as typed and escaped.
- **Not built yet:** emails that embed the logo, and order PDFs (later tasks).
