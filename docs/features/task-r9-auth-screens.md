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

## Figma fidelity round

| Screen or part | What changed | Who | How it is tested |
| --- | --- | --- | --- |
| Signed out (`27:175`), `/admin/signed-out` and `/signed-out` | Both panels end sign-out here: "You were signed out", the idle limit (from `SESSION_LIFETIME`) and "Sign in again". No person, contract or time on it. | Anyone | `AuthScreensTest` |
| Inviter card (client invitation) | "<name> invited you as <role> for <account>." from the invitation's own record, escaped. A staff invite reads "Southern Uniforms invited you". Only on a valid, released, unexpired link. The person's own email shows read-only. | Holder of a good link | `AuthScreensTest` |
| Terms tick (client invitation) | "I agree to the portal terms and privacy notice" is required by `AcceptClientInvitationRequest` (server). The page shows the terms and the privacy notice in two expandable sections (the same text partials as the signed-in pages) and carries the terms version it showed; the server refuses a missing or different version. Accepting records the existing `TermsAcceptance` (version and time, audited), so the first sign-in goes straight to the authenticator. Reverse: none needed (the terms page asks again when `TermsAcceptance::VERSION` changes). | Invited client person | `AuthScreensTest`, `ClientInvitationTest`, `OnboardingJourneyTest` |
| Strength meter (client set-up, staff and client "Choose a new password") | Four bars and a word, from the browser only. The server rules are unchanged. | Anyone with the page | `AuthScreensTest` (markup) |
| Authenticator set-up | Filament's modal is kept and styled to frame `26:86` (framed QR, key box, six boxes, recovery chips). | Signed-in staff or client person | Visual check |
| Code step | "Use a recovery code instead" sits under the button. Buttons: "Verify and continue" (staff), "Verify" (client). | Someone whose password was right | `AuthScreensTest` |
| Copy | Client invitation: "You're invited", "Set up your account", "Create account". Expired: "This invite link has expired", "Send me a new invite". A custom brand's panel says "Uniforms for the <name> team". Reset: "Save and sign in", "New password", "Confirm new password". | Anyone | `AuthScreensTest` |

## Differences from Figma (on purpose or not possible)

- **"Keep me signed in" is not built.** Sessions end after 30 minutes idle and 12 hours in all. That is a security control.
- **Help / Privacy / Status footer is left out.** The privacy notice needs a signed-in person, there is no help page for staff, and there is no status source. The brand panel still shows the contract's help line.
- **Inline QR on set-up** is not possible without changing Filament's set-up logic (a modal action holds the secret), so the modal is styled instead.
- "Draft was kept" and "Signed out at <time>" on the signed-out page: nothing stores drafts or the time, and the page shows no data.
- Tries-left line, "link valid until <time>", rule checklist (the "last 5 passwords" rule does not exist), "Back to sign in" beside the recovery link, and the full-name field on the invitation.
- Expired invite: "Invites last 7 days" in Figma, 72 hours in the app. The "we have told <admin>" line is left out because no message is sent.
- The headline "Uniforms for the <name> team" is built from the contract's display name. There is no field for a custom tagline or body line.
