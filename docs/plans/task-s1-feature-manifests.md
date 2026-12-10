# Task S1: each feature registers itself (plan)

**Owner:** Claude (lead). **Reviewer:** Codex, with Fable standing in while Codex is out. **Date:** 11/12/2026.

## Why

During the merge chain of 10/12/2026, every feature PR edited the same central lists, so every parallel PR conflicted. Some of these lists control security. For example, a missing route in `StaffPanelAccess::WITH_MFA` refuses every staff member. Merging main into the follow-on PRs caused three real bugs, all caught by review.

## What

Each feature declares its pages, its routes after MFA, its permissions and its port bindings in its own manifest file, `app/Features/<feature>.php`. The application reads these manifests instead of the central lists. Two feature PRs then never edit the same lines.

## Who uses it

Developers and AI agents only. Nothing changes for end users. Behaviour stays identical.

## Approach for each list

| List | Approach |
| --- | --- |
| Lunar panel `->pages` and `->resources`, and `StaffPanelAccess::WITH_MFA` | Manifest key `staff`: page or resource class mapped to its explicit route names. |
| `StaffPermissions` areas and `ACTION_ONLY` | Manifest keys `permissions` (area, `sort`, description, labels) and `action_only`. |
| filament-shield `resources.manage` and `pages.exclude` | Built from the manifests. Lunar and dashboard entries stay in the config file. |
| Client panel pages and resources | Manifest key `client`. Render hooks stay where they are. |
| AppServiceProvider port bindings | Manifest key `bindings`. Infrastructure services stay in the provider. |
| `Outcome` catch list | A marker interface, `App\Exceptions\Refusal`, on every refusal exception. `Outcome` catches the interface. |
| raw-SQL allowlist | One file per feature in `tests/Arch/raw-sql-allowlist/`. A duplicate path fails the test. |
| Pest helpers | `tests/Helpers/<Area>.php`, loaded by a glob. |
| `docs/feature-reference.md` | `docs/features/<task>.md`. The old file becomes a short index. |
| Others (Lunar permission map, routes, TASKS.md, composer files, providers) | Left as they are: rarely changed, or owned by the lead. |

**Rejected:** Filament `discoverPages` and `discoverResources`. `Page::canAccess()` returns true by default, so a file dropped into a folder would be reachable with no check. Every registration stays explicit.

**New folder:** `app/Features`. AGENTS.md requires approval for a new base folder. Fable approves it, acting for the owner.

## What could go wrong, and how tests prove refusal

| Risk | Control |
| --- | --- |
| A page is declared but has no access check | An arch test: every declared staff or client page defines its own `canAccess()`, not Filament's default. A feature test: a staff member with no permissions gets 403 on every declared page. |
| An undeclared staff route is reachable | A feature test lists every `filament.lunar.*` route. A super admin with MFA gets 403 on every undeclared route, including Lunar's own resources, and passes on every declared route. |
| A route name in a manifest is wrong | It fails closed (403). A test checks every declared name exists and every page or resource route is declared. |
| A manifest key has a typo | The loader throws on unknown keys. |
| Two features bind the same port, or one permission gets two labels | The loader throws. |
| The order changes | Manifests load in file-name order, and areas sort by `sort`. A pinning test compares the result with today's exact lists. |
| Config cache on cPanel | The Shield config is computed during `config:cache` in the release script. The release check runs `config:cache` and `route:cache`. |

## Tests

1. A pinning test, written first. It compares today's exact lists with what the code builds: panel pages and resources, the effective after-MFA list, permission names in order, action-only permissions, Shield exclusions, bound classes and client pages. It must pass before and after the change.
2. The new arch and feature tests listed above.
3. All existing tests pass unchanged. The exceptions are tests that read a constant that has moved; those change their reference only, never their assertion.
4. Also run `config:cache` and `route:cache`, Pint, Larastan and `composer audit`.

## Order of work

1. Pinning test.
2. Loader, manifests and the manifest arch test. Nothing reads them yet.
3. Lunar panel and the after-MFA list, plus the route allow-list test.
4. Permissions.
5. Shield.
6. Client panel.
7. Bindings.
8. Refusal interface.
9. raw-SQL allowlist split. This removes the two duplicate keys there today.
10. Pest helpers split.
11. Docs split. This removes the duplicated "Addresses (Task 12D)" heading. Then the AGENTS.md section "How to add a feature".

The pinning test stays as a permanent guard on access lists.

## Checklist

- [ ] Plan reviewed (Fable)
- [ ] Steps 1–11
- [ ] Interim review (Claude subagent)
- [ ] Final review (Fable for Codex), CI green, merge
