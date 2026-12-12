# Redesign R9: auth screens (both panels, branded)

Plan: `docs/plans/task-r-redesign.md`, section "R9: Auth screens". Figma: page `26:2` (staff: `26:8`, `26:49`, `26:86`, `26:526`, `26:560`; client: `27:66`, `27:133`, `27:205`, `27:258`). No package, no change to sign-in, reset, MFA or invitation rules. Only what the screens say and how they look changed.

## Screens

| Screen | Address | What it shows | Who sees it | Branded? | How it is tested |
| --- | --- | --- | --- | --- | --- |
| Staff sign-in | `/admin` | One card under the Southern Uniforms brand, "Work email", next-step note | Anyone | No, never | `AuthScreensTest`, `SignInEndpointTest` |
| Staff code step | `/admin`, after the password | Shield, "Enter your 6-digit code", the email typed, six boxes, "Use a recovery code instead" | Someone whose password was right | No | `AuthScreensTest` (real `/livewire/update`) |
| Staff set-up authenticator | `/admin/multi-factor-authentication/set-up` | "Secure your account", Filament's own scan, code and recovery-code steps | Signed-in staff with no authenticator yet | No | `AuthScreensTest` |
| Staff reset request | `/admin/password-reset/request` | Link lifetime (60 minutes, one use), same-message note, "Back to sign in" | Anyone | No | `AuthScreensTest`, `PasswordResetTest` |
| Choose a new password | signed link from the email | "For <email>", the new-password fields | Holder of the signed link | No | `AuthScreensTest`, `PasswordResetTest` |
| Client sign-in | `/login` | Brand panel beside a 400 px form, "Work email", invite note | Anyone | Only after a valid signed address | `AuthScreensTest`, `BrandedSignInTest` |
| Client code step | `/login`, after the password | Same shield, "...enter the code for <contract>", help note | Someone whose password was right | Same as sign-in | `AuthScreensTest` (real `/livewire/update`) |
| Client reset request | `/password-reset/request` | As the staff one, beside the brand panel | Anyone | Same as sign-in | `AuthScreensTest` |
| Invitation: set password | signed invitation link | "You are invited", brand panel of the invitation's contract, expiry date (DD/MM/YYYY, Sydney time) | Holder of a good link | The contract of the signed link | `AuthScreensTest`, `StaffInvitationTest`, `HeldInvitesTest` |
| Invitation: expired | same link after 72 hours | Amber clock, "Send me a new link" | Holder of the link | Same | `AuthScreensTest`, `StaffInvitationTest` |
| Invitation: not valid | any bad, used, held or tampered link | "This link is not valid" | Anyone | Never: always Southern Uniforms | `AuthScreensTest` |

## Rules

- **Brand never leaks.** The brand panel reads `SignInBrand`, which needs the contract's signed address and its current key. A guessed, unsigned, swapped or unknown address gets the Southern Uniforms panel with no contract name, colour or help line. Invitation pages use the contract of a link whose signature passed; a bad link gets the plain page.
- **No enumeration.** The reset page says the same thing whether or not the email has an account (unchanged logic, `RequestPasswordReset`). The code step names only the email the visitor typed.
- **Escaped output.** Brand name, email and help line go through Blade escaping. Colours are strict `#RRGGBB` (`ContractBrand`) and the panel picks dark or light text from the colour (`ContractBrand::isLight`).
- Buttons: "Sign in", "Confirm sign in", "Send reset link", "Send me a new link", "Set password" each do what they did before. Reverse: none needed (no data changes from the screen itself).

## Not in this change (differences from Figma)

- Strength meter and rule checklist on "Choose a new password", and "link valid until <time>".
- The inline QR and recovery-code page of `26:86`: Filament's own set-up page and modal are kept (that flow holds the secret handling).
- "Keep me signed in" (remember-me is off by design), the tries-left line, the "Help / Privacy / Status" footer (no status source yet), the "signed out" page `27:175` (needs a flash from the session middleware), the inviter card, name field and terms tick on the invitation, and per-contract headline copy.
- The invitation headings keep "Set your password" and "This link has expired" because existing tests assert them.
