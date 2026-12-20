# Architecture

How SapphireIT Editorial Workflow is put together, and why. Read
[WORKFLOW.md](WORKFLOW.md) first if you want the editorial model rather than
the code.

## Contents

- [The layers](#the-layers)
- [Why workflow status is not WordPress post status](#why-workflow-status-is-not-wordpress-post-status)
- [Class-by-class](#class-by-class)
- [The dependency graph](#the-dependency-graph)
- [The `transition()` pipeline](#the-transition-pipeline)
- [Structure vs. authorization](#structure-vs-authorization)
- [Publishing](#publishing) *(publish gate and publication log)*
- [Notifications](#notifications)
- [Governance (1.2)](#governance-12) *(AI use, attestation, disclosure, report, export)*
- [Public API (frozen in 1.2.0)](#public-api-frozen-in-120)
- [Hooks](#hooks)
- [Extending (for add-ons)](#extending-for-add-ons)
- [Data model](#data-model)
- [Known trade-offs](#known-trade-offs)
- [Authorization](#authorization-sit_cwmworkflowpermissionmanager) *(detail)*
- [Orchestration](#orchestration-sit_cwmworkflowworkflowmanager) *(detail)*
- [Bulk actions](#bulk-actions-sit_cwmworkflowbulkprocessor) *(detail)*
- [Security review](#security-review-step-20) *(detail)*

---

## The layers

```
┌──────────────────────────────────────────────────────────────┐
│  React                                                       │
│  src/sidebar/   Gutenberg PluginSidebar                      │
│  src/classic/   classic editor meta box (same panel)         │
│  src/components/WorkflowPanel, shared by both editors        │
│  src/dashboard/ @wordpress/dataviews table + bulk actions    │
│  src/hooks/     useWorkflow, usePosts, useActivity, …        │
│  src/api/       the only apiFetch caller                     │
└───────────────────────────┬──────────────────────────────────┘
                            │  sit-cwm/v1  (REST, nonce/cookie or app password)
┌───────────────────────────▼──────────────────────────────────┐
│  REST controllers            includes/REST/                  │
│  Workflow · Activity · Posts · Batch · User                  │
│  Argument schemas, permission_callbacks, response shaping.   │
│  Zero business logic.                                        │
└───────────────────────────┬──────────────────────────────────┘
┌───────────────────────────▼──────────────────────────────────┐
│  WorkflowManager             includes/Workflow/              │
│  The only way workflow state ever changes.                   │
│    ├─ TransitionManager   is this edge in the graph?         │
│    ├─ PermissionManager   may this user do it?               │
│    ├─ StatusManager       what statuses exist?               │
│    └─ BulkProcessor       the same path, N times             │
└──────────┬────────────────────────────────┬──────────────────┘
┌──────────▼──────────────┐      ┌──────────▼──────────────────┐
│ PostRepository          │      │ ActivityLogger              │
│ includes/Content/       │      │ includes/Activity/          │
│ _sit_cwm_* post meta    │      │ wp_sit_cwm_activity table   │
└──────────┬──────────────┘      └──────────┬──────────────────┘
┌──────────▼─────────────────────────────────▼─────────────────┐
│  WordPress: postmeta, users, capabilities, $wpdb             │
└──────────────────────────────────────────────────────────────┘
```

**The UI never decides whether a transition is allowed.** This is the rule the
whole design hangs on:

- The sidebar renders buttons from `available_transitions` — a list the *server*
  computed for this user, on this post, from its *current* status.
- Clicking one sends `{ from, status }` back. The server does not trust either
  value: it re-reads the stored status, re-checks the graph, re-checks the
  capabilities, and only then writes.
- `capabilities` in a response is a display hint for hiding controls. Every
  mutating path re-derives the same answer before acting.

Consequence: a hostile client with a valid cookie and nonce can do exactly what
the UI lets an honest one do, and nothing more. Deleting the JavaScript would
not weaken a single rule.

**Editor layer: two thin clients over one panel.** The block editor sidebar
(`src/sidebar/`, loaded by `Editor\SidebarAssets`) and the classic editor meta
box (`src/classic/`, loaded by `Editor\ClassicMetaBox`) both render the same
`src/components/WorkflowPanel`. They only differ in how they are mounted: a
`PluginSidebar`, or a React root in an `Editorial Workflow` meta box. Only one
loads on a given screen, because `ClassicMetaBox` requires
`! use_block_editor_for_post()`. The meta box adds no PHP form, nonce field or
`save_post` handler. Every change goes through the same REST routes with the
`wp_rest` nonce and saves immediately. The post's **Update** button never
touches workflow state, which keeps the two status fields apart (see below).
This also works on `post-new.php`: the auto-draft core creates there already
has its final id, so workflow changes made before the first save survive it
(`tests/php/integration/REST/AutoDraftTest.php`).

---

## Why workflow status is not WordPress post status

The most consequential decision in the plugin (decision D3), and the one most
often gotten wrong by editorial plugins: **`_sit_cwm_status` never touches
`wp_posts.post_status`.** They are two independent fields that are allowed to
disagree.

It is tempting to collapse them. Register `cwm_review` and `cwm_approved` as
custom post statuses, and the workflow "just works" in the posts list. That
approach breaks in several places at once:

**1. Scheduled publishing.** A post scheduled for next Tuesday has
`post_status = future`. If the workflow owns that field, an editor approving the
post must write `approved` into it — destroying the schedule, and with it the
`_wp_cron` event WordPress created. Keeping them separate means a post can be
`future` *and* `approved`: WordPress publishes it on Tuesday, and the workflow
independently records that a human cleared it. Neither system has to know about
the other. The same argument applies to `private`, `pending`, and to whatever
the next core status turns out to be.

**2. Editing live content.** [Re-review flow](WORKFLOW.md#3-the-re-review-flow):
published article needs a correction, so it goes back to `writing`. If the two
fields were one, that would *unpublish* the article — a 404 for readers and,
briefly, for search engines. With separate fields the post stays `publish` while
the workflow cycles underneath it.

**3. Every other plugin's assumptions.** `post_status` is load-bearing core
infrastructure. Feeds, sitemaps, caches, REST `status` filters, `WP_Query`
defaults, SEO plugins and membership plugins all branch on it. A custom status
slug in that field means a post that is invisible to half of them, and the bug
reports arrive months later.

**4. Losing the audit trail.** One field can hold one fact. Two fields hold
"this is publicly published" *and* "this went through review twice and was
approved by Dana on the 12th" at the same time.

What this costs: the workflow status does not appear in the core posts-list
status filter, and **reaching `published` does not publish anything**. That
second point is stated plainly in the README, the sidebar and `readme.txt`,
because a plugin that silently publishes content would be worse than one that
does not. Turning `approved` into a scheduled publish is a Pro feature — it can
be built entirely on the `sit_cwm_status_changed` hook, without touching core.

The [publish gate](#publishing) (1.1) keeps this rule. It reads the workflow
status to decide whether WordPress may publish, but it never writes either
field into the other: a refused publish leaves the post a draft, and a publish
never moves the workflow.

---

## Class-by-class

### `includes/Core/`

| Class | Responsibility |
|---|---|
| `Plugin` | Wires every service into the `Container` and registers it in the right phase: `core` on `plugins_loaded`, `admin` only when `is_admin()`, `rest` on `rest_api_init` (priority 5) so controllers are never constructed on a front-end request. |
| `Container` | A minimal service locator: `set( $id, $factory )` / `get( $id )`, lazily instantiated, memoised. Not a DI framework — just enough to keep constructors explicit and classes testable. |
| `Interfaces\Bootable` | `register()`. The only thing `Plugin` needs to know about a service to boot it. |
| `Activator` / `Deactivator` | Create the activity table, grant capabilities, flush caches. `Activator::initialize_site()` also runs on `wp_initialize_site` for new multisite sites. |
| `Database` | Owns `{$wpdb->prefix}sit_cwm_activity`: `dbDelta()` schema, the `sit_cwm_db_version` option, and an upgrade check on `plugins_loaded` so a schema change does not need reactivation. |
| `Settings` | Reads `sit_cwm_settings`; `enabled_post_types()`, `available_post_types()` (offered: admin UI + REST + `editor` support) and `selectable_post_types()` (offered plus already-enabled types that are no longer offered, so saving never drops them). The `sit_cwm_enabled_post_types` and `sit_cwm_available_post_types` filters live here. |
| `Assets` | The single enqueue path. Reads each entry's generated `*.asset.php` for dependencies and version, uses the `sit-cwm-{entry}-{js,css}` handles, wires `wp_set_script_translations()`, and prints the `window.sitCwm` bootstrap with `wp_add_inline_script()`. |

### `includes/Workflow/`

| Class | Responsibility |
|---|---|
| `StatusManager` | The authoritative status registry. Nothing else hard-codes a slug. Filterable (`sit_cwm_statuses`) with the result validated, so a broken extension cannot corrupt core. Also the shared status sanitizer. |
| `TransitionManager` | Pure graph structure: `is_valid( $from, $to )`, `targets_for()`, `describe()`. No permissions, no database, no post state. |
| `PermissionManager` | Every authorization question in the plugin. The only class that answers "may this user…". Uses `user_can( $user_id, … )` throughout so it works for arbitrary users and inside bulk loops. |
| `Capabilities` | The seven capability constants and the **only** place role names appear. `add_caps()`/`remove_caps()` run from activation and uninstall only. `maybe_upgrade()` (on `plugins_loaded`, 20) applies only the grants of capability revisions newer than the stored `sit_cwm_caps_revision`, so 1.0 sites get the bypass capability without reactivating and caps a site owner removed are never restored. |
| `WorkflowManager` | The orchestrator, and the only writer. Combines the three above, persists through `PostRepository`, logs through `ActivityLogger`, fires the `sit_cwm_*` actions, and produces the REST-shaped read model (`get_workflow()`). |
| `BulkProcessor` | Loops up to 100 posts, calling the *same* `WorkflowManager` method a single request would. No bulk SQL, no hoisted permission check. |

### `includes/Content/`

| Class | Responsibility |
|---|---|
| `PostMeta` | `register_post_meta()` for the plugin's keys, with `type`, `sanitize_callback`, `auth_callback`, `show_in_rest` and `context: [ 'edit' ]`. Also locks `_sit_cwm_status`, `_sit_cwm_publish_bypass_by` and `_sit_cwm_ai_origin` (`LOCKED_META_KEYS`) against direct meta writes via `map_meta_cap`, so neither the state machine, the gate nor the logged AI-use declaration can be bypassed through core's meta endpoint. |
| `PostRepository` | All meta reads and writes, the due-date sanitizer, `is_managed()`, and the dashboard's `WP_Query`. The only place that knows the meta keys are strings. |

### `includes/Activity/`

| Class | Responsibility |
|---|---|
| `ActivityEntry` | An immutable value object for one row. |
| `ContentChangeLogger` | Logs an edit made after review started (`content_changed`) and fires `sit_cwm_content_changed`, on `post_updated`. Refuses nothing and never breaks a save. |
| `ActivityLogger` | Writes and reads the activity table. `get_for_posts()` batch-loads the last entry of many posts in one query (the dashboard's N+1 fix). Fires `sit_cwm_activity_logged`. |

### `includes/Governance/`

| Class | Responsibility |
|---|---|
| `AiOrigin` | The closed set of declared AI-origin values (`human`, `ai_assisted`, `ai_generated`), their labels and the strict sanitizer. Declared, never detected: nothing inspects content. |
| `AiOriginStamper` | Stamps a new post with its type's AI use default on `wp_after_insert_post`, only when nothing was declared yet. Logs `ai_origin_changed` with `via=default`. |
| `Attestation` | Whether approving a post needs an explicit review confirmation (setting, then `sit_cwm_require_attestation`), and the translated statement the approver confirms. |
| `GovernanceReport` | The read-only governance figures for 30, 90 or 365 days (F12): approved share and gate modes of publications, gate refusals and bypasses, declared AI use (current and at publication) and overdue reviews. Reads activity in keyset batches of 1,000 and runs one grouped SQL count for current AI use. Site-wide; callers check `can_audit()`. |

### `includes/Disclosure/`

| Class | Responsibility |
|---|---|
| `ReviewDisclosure` | The opt-in front-end disclosure: "Reviewed by X on date" from the latest approval row (`ActivityLogger::latest_for_post()`), plus the declared AI-use line. Says nothing unless the setting is on and the post is workflow-managed, published, still Approved or Published, and has an approval row. Late-escaped markup, no stylesheet. |
| `DisclosureShortcode` | `[sit_cwm_review_disclosure reviewer="1" ai="1"]`, always registered (prints `''` while off) and bound to the current post: there is no `post_id` attribute. |
| `DisclosureBlock` | The dynamic `sit-cwm/review-disclosure` block. Always registered so saved content stays valid; hidden from the inserter while the setting is off. Renders through `ReviewDisclosure::render()`. |

### `includes/Audit/`

| Class | Responsibility |
|---|---|
| `ActivityExporter` | Streams the activity log as CSV in keyset batches (`ActivityLogger::get_batch()`), priming posts and users once per batch, so memory follows the batch size. `export()` writes all of it; `export_with()` adds filters and columns for add-ons. |
| `CsvWriter` | Writes CSV rows, prefixing any cell that starts with `=`, `+`, `-`, `@`, tab or CR with `'` so spreadsheets never run it as a formula. |

### `includes/REST/`

| Class | Responsibility |
|---|---|
| `AbstractController` | Shared argument schemas (`post_id`, pagination, due date), `require_login()`, `resolve_post()` (the uniform 404), `forbidden()`, `error_to_response()` (code → HTTP status) and `collection_response()` (the `X-WP-Total` headers). |
| `WorkflowController` | `GET|POST /posts/{id}/workflow`, `GET /statuses`. |
| `ActivityController` | `GET /posts/{id}/activity`, `POST /posts/{id}/comments`. |
| `PostsController` | `GET /posts` — the dashboard collection, batch-loaded. |
| `BatchController` | `POST /posts/batch`, delegating to `BulkProcessor`. |
| `UserController` | `GET /users` — assignable reviewers, deliberately narrow. |
| `ReportsController` | `GET /reports/governance` — the governance report, auditors only (`can_audit()`), delegating to `GovernanceReport`. |
| `AiOriginField` | The `sit_cwm_ai_origin` field on `wp/v2` routes of workflow-enabled types (edit context only), writing through `WorkflowManager::set_ai_origin()` with via `post_api`. |
| `ActivityFormatter` | Turns an `ActivityEntry` into its REST shape, resolving slugs and user IDs to labels. |
| `UserSummaries` | Batch user loading. One `get_users()` field-list query for every author, reviewer and activity actor on a page. |

### `admin/`

| Class | Responsibility |
|---|---|
| `AdminShell` | The shared header on every plugin screen: logo, plugin name, version chip and one tab per Workflow page. Adds the `sit-cwm-admin` body class (the design tokens hang on it) and enqueues the `admin-shell` stylesheet on plugin screens only. |
| `Dashboard` | Registers the top-level menu and prints the shell header, the page heading and an empty React root (plus, for auditors, the activity export form above it). |
| `GovernanceReportPage` | `Workflow → Governance report`, the tab after Dashboard, for auditors only (`can_audit()`; 403 otherwise). Prints the shell header, the heading, the export form and an empty React root; the `report` bundle (period selector, five KPI tiles, two AI-use breakdowns) reads `GET /sit-cwm/v1/reports/governance` and only formats its numbers. |
| `ActivityExport` | The "Export activity log (CSV)" form and its `admin_post_sit_cwm_export_activity` handler: nonce, then `can_audit()`, then the stream. |
| `Settings` | The settings screen, via the Settings API only — `options.php` handles the nonce, and `option_page_capability_sit_cwm_settings_group` makes it require `sit_cwm_manage_workflows` instead of `manage_options`. |
| `GettingStartedPage` | `Workflow → Getting Started`, opened by the header's **Help** link (not a tab, so the tab row stays short with Pro's five tabs): setup steps (managers only, worked out from real settings and content on every render), video tour, tutorials, docs, help links, "How content moves" and "Who can do what, and what the settings do" (the reference that was the Settings screen's core Help pull-down before 1.2.0; Settings adds no help tab now, so there is one Help). Plain PHP; no React, no embed, no remote request. Freemius's `first-path` lands here. |
| `AdminFooter` | The review request and plugin version in the footer, on plugin screens only (asks `AdminShell`). |
| `Promotions` | The only promotion code (roadmap §4.5, phase 49). `stage()` is derived, never fetched: `owned` when Pro is loaded (`sit_cwm_pro_fs()` exists or `sit_cwm_pro_loaded` fired) or `sit_cwm_show_promotions` returns false; `none` when the SDK reports no add-ons or paid plans; otherwise `on_sale`. Only in `on_sale`, for `can_manage()` users, on core plugin screens: a plain "Pro" text link in `.sit-cwm-shell__aside`, the "Go Pro" plugin-row link (Plugins screen), and four one-line hints (`export` on the governance report, `overdue` on the dashboard above the tiles, `notifications` and `workflows` in Settings). Each hint is dismissed per user, for good, through `admin_post_sit_cwm_dismiss_hint` (nonce, then `can_manage()`), stored in user meta `sit_cwm_dismissed_hints`. While an offer from the shipped `OFFERS` table runs (1.3.0; dates copied from the author's site, nothing fetched, `ends` exclusive), the same screens and users also get one notice with the discount and its last day in GMT. It is dismissed per user and per offer id through `admin_post_sit_cwm_dismiss_offer` (nonce, then `can_manage()`), stored in user meta `sit_cwm_dismissed_offers`, and gives way to `ReviewNotice`. Nothing in the editors, no site-wide notices, no dashboard widgets, nothing on the front end. No founding-customer notice: the SDK does not expose the coupons left. Every link opens `PRO_URL` (the author's site) in a new tab, tagged by `tagged_url()` with fixed UTM values that name only the placement (1.3.0); the header, plugin-row and offer links open `#pricing`: Pro is bought there, never inside WordPress (guideline 8), and there is no Add-Ons tab; see `sit_cwm_fs()` for how the SDK's Add-Ons page, checkout and auto-install are closed. |
| `ReviewNotice` | `@internal`, 1.3.0. One notice asking for a WordPress.org review, on core plugin screens only, for `can_manage()` users, 14 days after the first visit to a plugin screen and once three different posts have been approved. The answer is site-wide and goes through `admin_post_sit_cwm_review_choice` (nonce, then `can_manage()`): "Maybe later" hides it for 14 days, "Leave a review" and "Never ask again" for good. Boots in the `core` phase, because approvals arrive over REST, where `is_admin()` is false. `is_showing()` lets another notice stand back, so a page never carries two. |

### The admin shell

- **Plugin screens are an allow-list.** `AdminShell::SCREEN_SLUGS` (Dashboard,
  Governance report, Settings, Getting Started) is compared with the global
  `$plugin_page`, which WordPress sets from `?page=` before `admin_menu`. The
  value is only compared, never printed. Pages others add under our menu
  (Freemius's Account) are not plugin screens: no header, no body class, no
  footer text. An add-on joins the list through `sit_cwm_admin_tabs`.
- **The shell does not depend on the pages.** Every page calls
  `render_header()`, so the shell takes only `Assets` and `Promotions`;
  depending on the pages would put a cycle in the container. `Promotions` takes
  only `PermissionManager` and compares `$plugin_page` with `SCREEN_SLUGS` itself,
  so it does not need the shell either. `admin.shell` boots first in the
  `admin` phase.
- **Tabs mirror the submenu.** Tabs are `TAB_SLUGS` (Dashboard, Governance
  report, Settings) then add-on tabs; Getting Started (`HELP_SLUG`) is the
  "Help" link in `.sit-cwm-shell__aside`, before the "Pro" link, under the same
  checks. A tab shows when its slug is in `TAB_SLUGS` or
  comes from `sit_cwm_admin_tabs`, is
  registered under `sit-cwm-dashboard` in `$submenu`, and `current_user_can()`
  passes for the capability that submenu item was registered with — the same
  check core uses to print the menu. Editors see Dashboard and Getting Started;
  managers see every tab. The tabs are a `<nav>` of links with
  `aria-current="page"` on the current one, not ARIA tabs, since each loads a
  page. The SDK's Add-Ons page is never a tab (see `sit_cwm_fs()`).
- **Tokens.** `src/admin-shell/tokens.scss` declares every colour and spacing
  value as `--sit-cwm-*` on `.sit-cwm-admin`; the shell, Getting Started and
  later screens use only those variables.
- **Getting Started access.** Anyone who can open the dashboard, plus managers
  (with no content type enabled nobody can open the dashboard, and the setup
  steps are what tells a manager so). A URL constant or list left empty hides
  its card or link rather than linking nowhere.

---

## The dependency graph

Every arrow is a constructor argument. There are no static calls between
services and no globals.

```
StatusManager  (no dependencies)
     ▲
     ├──────────────── TransitionManager ────┐
     │                                       │
     ├──────────────── PostRepository ───────┤
     │                        ▲              │
     │                        │              │
     ├──── PermissionManager ─┤              │
     │         ▲   ▲   ▲                     │
     │         │   │   └── Settings          │
     │         │   └────── Capabilities      │
     │         │                             │
     └─────────┴──────── WorkflowManager ◄───┘
                            ▲   │
                            │   └──► ActivityLogger ──► Database
                            │
          ┌─────────────────┼──────────────────┐
          │                 │                  │
     BulkProcessor    REST controllers    Assets / Dashboard / Sidebar
```

Two properties fall out of this shape:

- **`TransitionManager` and `PermissionManager` do not know about each other.**
  Neither can be tricked into standing in for the other.
- **Everything above `PostRepository` and `ActivityLogger` is testable without
  a database.** `tests/php/unit/` covers `StatusManager`, `TransitionManager`
  and `Container` with no WordPress at all.

---

## The `transition()` pipeline

`WorkflowManager::transition( $post_id, $from, $to, $user_id, $args )`, in order. Any
step failing returns a `WP_Error` and **writes nothing** — no meta, no activity
row, no action fired.

| # | Check | On failure |
|---|---|---|
| 1 | **Post gate.** The post exists, its type is workflow-enabled, and the user can read it. | `sit_cwm_not_managed` **404** |
| 2 | **Concurrency guard.** `$from` equals the status stored right now. | `sit_cwm_status_conflict` **409** |
| 3 | **Status exists.** `$to` is in the `StatusManager` registry. | `sit_cwm_invalid_status` **400** |
| 4 | **Edge exists.** `TransitionManager::is_valid( $from, $to )`. | `sit_cwm_invalid_transition` **400** |
| 5 | **Authorization.** `PermissionManager::can_change_status()` — user exists, `edit_post` on this post, the capability mapped to `$to`, `publish_post` for `published`, then the `sit_cwm_can_transition` filter's final word. | `sit_cwm_forbidden` **403** |
| 6 | **Attestation** (1.2). Approving a post that requires it (`Governance\Attestation::is_required()`) needs `$args['attested']` to be boolean `true`. After step 5, so a user who may not approve gets 403, not 422. | `sit_cwm_attestation_required` **422** |
| 7 | **Persist.** `PostRepository` writes `_sit_cwm_status`. | `sit_cwm_update_failed` **500** |
| 8 | **Log.** Exactly one `status_changed` row; an attested approval adds `attested` and the statement to its context. | |
| 9 | **Announce.** `do_action( 'sit_cwm_status_changed', $post_id, $from, $to, $user_id )`. | |

Notes on the ordering:

- **Step 1 before everything** and identical for missing / unmanaged /
  unreadable posts, so a `403` is only ever returned for a post the caller can
  already see. Otherwise the error codes would enumerate private post IDs.
- **Step 2 before step 5.** A stale client learns its view is out of date rather
  than being told it lacks a permission it may well have.
- **Step 5 last** among the authorization checks, because it is the expensive one — it
  consults roles, meta capabilities and a filter.
- `can_transition()` runs steps 1–6 *without* writing, and `transition()`
  re-runs all of them itself. There is deliberately no check-then-act gap
  between the two: the REST permission callback calling `check_transition()`
  first is an optimization for error reporting, never the authorization.

### The 409 concurrency guard

A status change is conditional on the status the client believed was current:

```
client GET  → status = "review"
             …meanwhile another editor moves it to "needs_changes"…
client POST → { from: "review", status: "approved" }   → 409, nothing written
```

This closes the read-modify-write window that any UI opens. It is
**application-level, not a database lock**: two PHP processes writing in the
same millisecond can still interleave. That is the accepted trade-off — see
[Known trade-offs](#known-trade-offs) — because the realistic failure is a human
with a stale browser tab, measured in minutes, not two concurrent writes
measured in microseconds.

`from` is required whenever `status` is sent, so a client cannot opt out of the
guard by omitting it.

---

## Structure vs. authorization

`TransitionManager` answers **"is `review → approved` an edge in the graph?"**
`PermissionManager` answers **"may user 7 put post 125 into `approved`?"**

They are separate classes, with separate filters, that never call each other.
`WorkflowManager` is the only place both answers are consulted. Why keep them
apart:

- **They fail differently, and callers care which.** A missing edge is a `400`
  (the request is nonsense from this state); a denied capability is a `403` (the
  request is sensible, you just may not). Merging them would flatten both into
  "no".
- **They vary independently.** Pro adds workflows with different graphs
  (`sit_cwm_transition_map`) and different role rules
  (`sit_cwm_status_capability_map`, `sit_cwm_can_transition`). Those are
  separate extension points precisely because a customer usually wants one
  without the other.
- **One of them is pure.** `TransitionManager` has no database, no current user
  and no WordPress state, so the state machine is exhaustively unit-testable
  with no fixtures.
- **Neither can substitute for the other.** A filter on the graph cannot grant a
  capability; a filter on permissions cannot invent an edge. Widening one leaves
  the other standing.

The same split shows up in the permission checks themselves: steps 1–2 of
`can_change_status()` are **hard gates** that no filter can override (the user
must exist; the post must exist and be workflow-enabled), while steps 3–5 pass
through `sit_cwm_can_transition`. A filter can therefore tighten or loosen
*policy*, but never make the plugin act on a post that has no workflow or a user
who is not logged in.

---

## Publishing

`includes/Publishing/` adds the publish gate and the publication log (1.1). It
sits **beside** the workflow engine and never changes it: no class in
`Workflow/` knows the gate exists, and publishing never writes
`_sit_cwm_status`. The editorial rules for the gate (modes, the rule, the
carve-out for live content, the uncovered paths) are in
[WORKFLOW.md](WORKFLOW.md#publishing-and-the-publish-gate). This section is the
mechanism.

```
            ┌─────────────── PublishGate ───────────────┐
            │ pure: mode + rule + bypass → GateDecision │
            └──▲──────────────▲──────────────────▲──────┘
               │ asks         │ asks             │ asks
       ┌───────┴─────┐ ┌──────┴──────┐  ┌────────┴────────┐
       │ RestLayer   │ │ SaveLayer   │  │ ScheduleLayer   │
       │ (Layer A)   │ │ (Layer B)   │  │ (C + backstop)  │
       └───────┬─────┘ └──────┬──────┘  └────────┬────────┘
               └──── GateLedger (per request) ───┘
                              │
                        GateRecorder ──► ActivityLogger, RefusalNotices
```

- `PublishGate` writes nothing and hooks nothing. It resolves the post type's
  mode, checks the stored workflow status against `approved`/`published`, and
  asks `PermissionManager::can_bypass_publish_gate()`. It computes on every call;
  there is deliberately no per-request cache that is not keyed by post id.
- The **layers** decide whether a write goes ahead. `GateRecorder` only records
  what they decided.
- `GateLedger` stops two layers judging (or recording) the same write twice: a
  `wp/v2` update passes Layer A and then Layer B inside `wp_insert_post()`.

### Enforcement layers

| Layer | Class | Hook (priority) | Covers |
|---|---|---|---|
| A-link | `Layers\RestLayer` | `rest_prepare_{post_type}` (10) | Removes `wp:action-publish` when the gate would refuse, so the block editor shows **Submit for Review** with no JavaScript from the plugin |
| A-rest | `Layers\RestLayer` | `rest_pre_insert_{post_type}` (10) | `wp/v2` create/update into `publish`/`future` → `WP_Error` `sit_cwm_publish_gated`, HTTP 403 |
| A-cap | `Layers\RestLayer` | `map_meta_cap` (10) | Any code that checks `current_user_can( 'publish_post', $id )` |
| B | `Layers\SaveLayer` | `wp_insert_post_data` (10) | Classic editor, Quick Edit, Bulk Edit, `wp_insert_post()` / `wp_update_post()` from anywhere, including WP-CLI `wp post create\|update` |
| C | `Layers\ScheduleLayer` | `publish_future_post` (5) | The scheduled-publish cron, **before** core's `check_and_publish_future_post()` (10), so a refused post never goes live |
| Backstop | `Layers\ScheduleLayer` | `transition_post_status` (20) | Anything else that makes a post `publish` without passing B or C, e.g. `wp_publish_post()` on a draft. It reverts after the fact |

> **Why not just filter the `publish_post` meta capability?** That was the
> original plan, and it would block almost nothing. Verified against WordPress
> 7.1.3 core: `WP_REST_Posts_Controller::handle_status_param()` and
> `get_available_actions()` (which builds the `wp:action-publish` link the block
> editor reads) check the **post-type primitive**
> `$post_type->cap->publish_posts`, with no post id. So does
> `_wp_translate_postdata()`, which the classic editor, Quick Edit and Bulk Edit
> use. With no post id, `map_meta_cap` for `publish_post` never runs on those
> paths. A-cap is therefore only the layer for *third-party* code that asks the
> meta capability. The block editor, REST and classic paths are covered by
> A-link, A-rest and B, and the layer never touches the post-type primitive.

A layer judges a write only when the post type is workflow-enabled with a mode
other than `off`, the write moves the post **into** `publish` (from anything
else) or `future` (from anything but `publish`/`future`), and it is not an
autosave or revision. This is what keeps a live post in re-review live.

### On refusal

| Layer | On refusal |
|---|---|
| A-link | Link removed. Not recorded: this is display, not an attempt. |
| A-rest | `WP_Error( 'sit_cwm_publish_gated', …, array( 'status' => 403 ) )`; refusal recorded if the post already exists. |
| A-cap | `do_not_allow` appended. Not recorded. |
| B | `post_status` set to the stored status if that is `draft` or `pending`, else `draft`; refusal recorded; admin notice queued for the actor. |
| C | `wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) )` while the ledger is marked as reverting; refusal recorded as user `0`; admin notice queued for the post author. |
| Backstop | Revert to `draft` while reverting; refusal recorded; admin notice queued for the actor, or the author when the actor is `0`. |

- **Bypass recording.** A bypass is recorded when the post actually goes live,
  never when it is only scheduled. A bypass-holder who schedules a failing post
  in `enforce` leaves their id in `_sit_cwm_publish_bypass_by`; Layer C honours
  it at go-live only if that user still holds `sit_cwm_bypass_publish_gate`.
  The marker is deleted whenever the post leaves `future`.
- **New posts.** A post being inserted has no id while `wp_insert_post_data`
  runs. Layer B holds its decision in the ledger, and
  `GateRecorder::release_pending()` records it on the post's first
  `transition_post_status`, under the id it ended up with.
- **Who is judged.** The current user everywhere except Layer C, which judges
  user `0` (no bypass) unless the scheduled-bypass marker applies. WP-CLI
  without `--user` and cron imports are user `0` too, so `enforce` refuses them.
- **Fail open.** Every layer callback runs inside `try { … } catch ( Throwable
  $e )`. On an exception the layer returns its input unchanged, so the publish
  proceeds, and calls `GateRecorder::failed_open()`. That writes a best-effort
  `publish_gate_bypassed` row with reason `error` (no `gate_mode`: resolving it
  may be what failed), fires `sit_cwm_publish_gate_failed`, and calls
  `error_log()` under `WP_DEBUG`. The recorder's own work is wrapped as well, so
  a failing recorder never blocks a publish.
- **Notices.** `RefusalNotices` keeps a per-user transient of refused post ids
  and prints them on that user's next admin screen outside the block editor, where
  core hides classic notices. The block editor shows the
  REST error itself, so A-rest queues none.

### Publication logging

`PublicationLogger` records, for workflow-enabled post types and **in every gate
mode including `off`**, `post_published` (into `publish` from anything else)
and `post_unpublished` (out of `publish`, including to the trash), with the
workflow status at that moment.

Several callbacks share `transition_post_status`, and their order is part of
the contract:

| Priority | Callback | Why |
|---|---|---|
| 5 | `GateRecorder::release_pending` | Records a held new-post decision before the publication row |
| 10 | `PublicationLogger::handle_transition` | |
| 20 | `ScheduleLayer::backstop` | Its revert nests a `publish → draft` transition, so it must run after the logger. The log then reads published → refused → unpublished, in that order |
| 30 | `ScheduleLayer::forget_schedule_bypass` | |

### Gate state for the UI

`PublishGate::describe( $post_id, $user_id )` gives the workflow REST response
its `publish_gate` object (`mode`, `outcome`). `outcome` is `not_applicable`
when the mode is `off` or the post is already `publish`/`future`. The sidebar's
`PublishGateNotice` renders one sentence from it. It is a display hint: every
layer re-decides on the actual write.

---

## Notifications

`includes/Notifications/` is a self-contained listener on the existing
`sit_cwm_status_changed`, `sit_cwm_reviewer_assigned` and
`sit_cwm_comment_added` actions (priority 20). Nothing in the workflow engine
calls it, and nothing it does can fail a workflow action: every handler
swallows its own errors.

| Class | Responsibility |
|---|---|
| `NotificationEvents` | The five event keys and their settings labels. Each key is also the toggle key under `notifications` in `sit_cwm_settings`. |
| `RecipientResolver` | Who gets mail for an event on a post. Applies every recipient safety rule; sends nothing. |
| `MessageBuilder` | Plain-text subject and body, built inside `switch_to_user_locale()` so each mail is in its recipient's language. |
| `Deduplicator` | One mail per recipient per event within a 120-second window. |
| `Notifier` | Checks the event is enabled, resolves recipients, claims the dedup slot, builds and sends with `wp_mail()`. |

### Events

Every event is **off** on fresh installs and on upgrade, until a site owner
turns it on.

| Event key | Trigger | Recipients (before filtering) |
|---|---|---|
| `reviewer_assigned` | `sit_cwm_reviewer_assigned` with a reviewer id above `0` | the new reviewer |
| `review_requested` | `sit_cwm_status_changed` into `review` | the assigned reviewer; **nobody** when none is assigned |
| `changes_requested` | `sit_cwm_status_changed` into `needs_changes` | the post author |
| `approved` | `sit_cwm_status_changed` into `approved` | the post author |
| `comment_added` | `sit_cwm_comment_added` | the post author and the assigned reviewer |

### Recipient and content rules

Recipients are filtered in this order:

1. `sit_cwm_notification_recipients`;
2. cast to positive ints and de-duplicated;
3. the actor is removed;
4. users that do not exist, or whose `user_email` is empty or invalid, are
   removed;
5. users failing `PermissionManager::can_read_post( $post_id, $recipient )` are
   removed.

So the filter can add people, but never someone who may not see the post. The
cleanup that runs when a user is deleted fires `sit_cwm_reviewer_assigned` with
reviewer `0`, which resolves to nobody.

- A comment body appears in a mail only when
  `PermissionManager::can_view_activity( $post_id, $recipient )` is true.
  Otherwise the mail says a comment was added and links to the post.
- Dedup claims a transient `sit_cwm_mail_` . `md5( "$event|$post_id|$recipient_id|$fingerprint" )`
  for 120 seconds. The fingerprint is the target status for status events, the
  reviewer id for `reviewer_assigned`, and `md5( $message )` for comments.
  Transients are not atomic, so two requests racing within milliseconds can both
  send; the window targets double saves, not parallel writers.
- Mail is sent synchronously; there is no queue. A bulk action sends one mail
  per affected post per recipient. Digests and per-user preferences are Pro.

---

## Governance (1.2)

Five features that turn the activity log into evidence. None adds a table, a
schema change or a capability: new activity actions fit the existing `action`
column, new facts live in the existing `context` JSON column, and access reuses
the 1.0 capabilities. Every new setting starts off, so upgrading from 1.1
changes no behaviour.

### AI origin (declared use of AI)

How a post was made, as **declared** by a person or a tool: `human`,
`ai_assisted` or `ai_generated` (`Governance\AiOrigin::VALUES`). Unset means
"Not declared"; existing posts are not migrated.

```
sidebar / classic box / agent ──► POST sit-cwm/v1/posts/{id}/workflow  (ai_origin)   via=workflow
agent                         ──► POST wp/v2/{type}   (sit_cwm_ai_origin field)      via=post_api
                                         │
                                         ▼
                 WorkflowManager::set_ai_origin( $post_id, $origin, $user_id, $via )
                   post gate (404) → value in VALUES (400) → can_declare_ai_origin (403)
                   → same as stored? return true, write nothing
                                         │
                                         ▼
          PostRepository::set_ai_origin()  → meta _sit_cwm_ai_origin
          ActivityLogger::log_ai_origin_changed()  → ai_origin_changed row, context.via
          do_action( 'sit_cwm_ai_origin_changed', … )

new post, nothing declared  ──► AiOriginStamper (wp_after_insert_post, $update false)
                                 → type's default from settings, via=default, no permission check

publish / unpublish ──► PublicationLogger adds context.ai_origin (stored value, or `none`)
```

- **One writer.** Every path ends in `WorkflowManager::set_ai_origin()`, except
  the creation stamp, which is a system action. The meta's own
  `auth_callback` is always false and the key is locked, so core's generic
  `meta` field cannot write it.
- **Change, never withdraw.** `''` is rejected: once declared, a post can
  switch between values but not go back to "Not declared".
- **An agent's declaration wins over the default.** Core's REST `create_item`
  runs field callbacks before it fires `wp_after_insert_post`, so the stamper
  sees a value already stored and does nothing.
- **Permission:** `PermissionManager::can_declare_ai_origin()`: `edit_post` on
  the post plus `sit_cwm_change_workflow`.

### Attestation

An optional confirmation that the approver reviewed the content. The setting
`require_attestation` (default off) feeds the `sit_cwm_require_attestation`
filter; only boolean `true` requires it. Only the target `approved` is
affected.

`transition()`, `check_transition()` and `can_transition()` take a trailing
`array $args`; `$args['attested']` counts only when it is boolean `true`.
The check order in `validate_transition()`:

1. post gate (404)
2. stale `from` (409)
3. status exists (400)
4. legal edge (400)
5. permission, including extension vetoes (403, or the veto's own 4xx)
6. **attestation** (`sit_cwm_attestation_required`, 422)

Attestation comes last, so a user who may not approve gets 403 and never learns
the attestation rule. An attested approval, required or volunteered, stores
`attested: '1'` and the statement text in the `status_changed` row's context;
REST activity items expose them as `attested` and `attestation`. The batch
route forwards `attested` to every post.

### Disclosure

An opt-in front-end line, "Reviewed by {name} on {date}", plus the declared AI
use, as a block (`sit-cwm/review-disclosure`) and a shortcode
(`[sit_cwm_review_disclosure]`). `ReviewDisclosure::data_for()` returns data
only when **all** of these hold:

- the `disclosure_enabled` setting is on, or `sit_cwm_disclosure_enabled`
  returns `true` for the post;
- the post type is in the workflow;
- the WordPress post status is `publish`;
- the workflow status is in `PublishGate::PUBLISHABLE_STATUSES`
  (`approved`, `published`);
- an approval row exists (`ActivityLogger::latest_for_post( $post_id,
  'status_changed', 'approved' )`), which supplies the approver and the date.

A line with nothing to say is omitted (for example the approver's account was
deleted); with both lines omitted the output is `''`. Markup is late-escaped
and ships no stylesheet; themes style it through block supports and the BEM
classes. Both the block and the shortcode stay registered while the setting is
off, so saved content stays valid and simply renders nothing.

The line describes the last approval. It does not check whether the content
changed since: a later edit is recorded as `content_changed`, and the line stays.

### Governance report

`GET /sit-cwm/v1/reports/governance?period=30|90|365` and the *Governance
report* screen, both gated by `PermissionManager::can_audit()`
(`sit_cwm_view_activity` **and** `sit_cwm_manage_workflows`, so administrators
by default). Definitions, all over rows with `created_at >= since` (midnight
UTC, `period` days ago):

| Figure | Definition |
|---|---|
| `publication.total` | `post_published` rows in the period |
| `publication.approved` | those whose `context.workflow_status` is in `PUBLISHABLE_STATUSES` |
| `publication.approved_share` | `approved / total`, 4 decimals, `null` when total is 0 |
| `publication.by_gate_mode` | by `context.gate_mode`; missing (pre-1.1 rows) counts as `unknown` |
| `gate.refused` | `publish_gate_refused` rows |
| `gate.bypassed` | `publish_gate_bypassed` rows, by `context.reason` (`log_only`, `capability`, `error`) |
| `ai_origin.current` | one grouped SQL count over managed posts of enabled types, excluding `trash`, `auto-draft` and `inherit` |
| `ai_origin.published` | from `post_published` rows' `context.ai_origin`: `none` → `not_declared`, missing (pre-1.2 rows) → `not_recorded` |
| `overdue.count` | the total of the dashboard's own overdue query, ignoring per-user visibility |

Activity is read in keyset batches of 1,000 through
`ActivityLogger::get_batch()` and the context JSON is decoded in PHP. There is
no JSON SQL, because the MySQL floor is below 5.7. Nothing is cached.

### CSV export

*Export activity log (CSV)* posts to `admin-post.php`
(`action=sit_cwm_export_activity`). `Admin\ActivityExport` checks, in order,
the nonce (`check_admin_referer`), then `can_audit()` (`wp_die` 403), then
streams. `Audit\ActivityExporter` writes the **whole** log in keyset batches of
500, priming users and posts once per batch and flushing after each, so memory
follows the batch size, not the log size. Columns, in order:

`id, created_at_utc, post_id, post_title, post_type, user_id, user_login,
user_name, action, action_label, old_value, new_value, message,
workflow_status, gate_mode, gate_layer, gate_reason, source, ai_origin, via,
attested, attestation, content_hash, revision_id`

`Audit\CsvWriter` prefixes any cell starting with `=`, `+`, `-`, `@`, tab or CR
with `'`, so spreadsheets never run it as a formula. Filtered, scheduled and
tamper-evident exports are not part of Free.

---

## Public API (frozen in 1.2.0)

What an add-on (Pro included) may call from PHP. Every class under
`includes/` and `admin/` carries exactly one of `@api` or `@internal` in its
class docblock. Inside an `@api` class, every public method and constant says
which it is; constructors are always `@internal`, because add-ons get
instances from the container rather than building them.
`tests/php/integration/ApiSurfaceTest.php` fails when code and this section
drift apart: an untagged class, an `@api` method missing below, or a method
listed below that no longer exists.

Get services from the booted plugin, either on the `sit_cwm_loaded` action
(`$plugin->container()`) or through `sit_cwm_container()` at any time after
`plugins_loaded` priority 10, when it stops returning `null`.

### Stability rule

- Breaking an `@api` signature or documented behaviour requires a **major** version (2.0.0).
- Adding an optional trailing parameter, a new method, or a new key in a returned array is a minor change.
- Every `sit_cwm_*` hook in the [Hooks](#hooks) table is covered by the same rule.
- `SIT_CWM_API_REVISION` goes up whenever this surface gains a seam, so an add-on can check for the seams it needs without comparing plugin versions.

Everything tagged `@internal` (every REST controller, enforcement layer, admin
screen and notification class among them) may change in any release. Reach
that behaviour through hooks and REST, not PHP calls.

### Classes and methods

Signatures are written as they appear in code; "Returns" is the docblock type
where the code cannot declare it (`true|WP_Error`). "Since" lists the version
that added the method, then each version that changed it.

Global constants:

- `SIT_CWM_API_REVISION` (1.2.0), the revision of this add-on API: `2` in this
  release. A build without the constant counts as `1`. It is defined before the
  PHP version check, so it is readable from the moment the main file has loaded.

Global functions:

- `sit_cwm_container(): ?\Sit_Cwm\Core\Container` (1.2.0), null before the
  plugin has booted.
- `sit_cwm_fs(): Freemius` (1.2.0), the Freemius SDK instance of Free. It is
  initialised when the main file loads, before `plugins_loaded`. The Pro add-on
  names this product as its `parent` (F18). `has_addons` is `true`, which
  Pro's licence activation needs; `has_paid_plans` is `false`. Its menu slug
  is Settings (`sit-cwm-settings`, under `Workflow`), because the SDK shows
  the opt-in in place of that page for anyone who can open it, and only
  managers can open Settings; the Dashboard is never replaced.

  Free never sells or installs Pro inside WordPress (guideline 8: no
  installing plugins from servers other than WordPress.org). Pro is sold on
  the author's site through `Promotions`' links; the buyer uploads the Pro
  zip and enters the licence key in Pro. Four internal hooks in the main file
  close the SDK's in-dashboard routes, without touching `freemius/`:
  - `sit_cwm_fs_pricing_url()` (filter `pricing_url`) always returns the
    Dashboard URL, so the SDK registers no pricing page, which is also where
    its checkout and "Automatically install the add-on" option run (R10).
  - `sit_cwm_fs_skip_addons_page()` (`admin_init`) redirects the SDK's
    Add-Ons page (`sit-cwm-settings-addons`, registered while `has_addons`
    is on; `menu.addons` is `false`, so it has no menu item) to the
    Dashboard. `sit_cwm_fs_addons_page_redirect()` holds the decision.
  - `sit_cwm_fs_drop_auto_install()` (`init`, priority 0) removes
    `auto_install` from requests for Free's SDK pages (page slug starting with
    the menu slug, or an `fs_action` with Free's affix) before the SDK reads
    it while building the admin menu. The purchase email's "Activate Account &
    Auto Install" button then activates the account and installs nothing.
    Other plugins' requests keep the flag.
  - `sit_cwm_fs_refuse_premium_install()` answers the SDK's
    `fs_install_premium_version_43919` AJAX action at priority 1, before the
    SDK's handler, with a 403 `sit_cwm_install_not_offered`. Every SDK route
    that installs an add-on ends in that call.

#### `Core\Plugin`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Core\Plugin::instance(` | `static instance(): ?Plugin` | `Plugin\|null` | 1.2.0 |
| `Core\Plugin::container(` | `container(): Container` | `Container` | 1.0.0 |

#### `Core\Container`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Core\Container::get(` | `get( string $id )` | `mixed` | 1.0.0 |
| `Core\Container::has(` | `has( string $id ): bool` | `bool` | 1.0.0 |

#### `Core\Settings`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Core\Settings::all(` | `all(): array` | `array{post_types:` | 1.0.0 |
| `Core\Settings::get(` | `get( string $key, $default_value = null )` | `mixed` | 1.0.0 |
| `Core\Settings::gate_modes(` | `gate_modes(): array` | `array<string,` | 1.1.0 |
| `Core\Settings::is_notification_enabled(` | `is_notification_enabled( string $event ): bool` | `bool` | 1.1.0 |
| `Core\Settings::prevents_self_approval(` | `prevents_self_approval(): bool` | `bool` | 1.1.0 |
| `Core\Settings::ai_origin_default(` | `ai_origin_default( string $post_type ): string` | `string` | 1.2.0 |
| `Core\Settings::requires_attestation(` | `requires_attestation(): bool` | `bool` | 1.2.0 |
| `Core\Settings::is_disclosure_enabled(` | `is_disclosure_enabled(): bool` | `bool` | 1.2.0 |
| `Core\Settings::enabled_post_types(` | `enabled_post_types(): array` | `string[]` | 1.0.0 |
| `Core\Settings::is_post_type_enabled(` | `is_post_type_enabled( string $post_type ): bool` | `bool` | 1.0.0 |

#### `Workflow\StatusManager`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Workflow\StatusManager::all(` | `all( int $post_id = 0 ): array` | `array<string,` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::slugs(` | `slugs( int $post_id = 0 ): array` | `string[]` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::get(` | `get( string $slug, int $post_id = 0 ): ?array` | `array\|null` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::exists(` | `exists( string $slug, int $post_id = 0 ): bool` | `bool` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::label(` | `label( string $slug, int $post_id = 0 ): string` | `string` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::default_status(` | `default_status(): string` | `string` | 1.0.0 |
| `Workflow\StatusManager::is_final(` | `is_final( string $slug, int $post_id = 0 ): bool` | `bool` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::sanitize(` | `sanitize( $value, $post_id = 0 ): string` | `string` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\StatusManager::flush(` | `flush(): void` | `void` | 1.0.0; 1.2.0: Empties every post's entry |

#### `Workflow\TransitionManager`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Workflow\TransitionManager::map(` | `map( int $post_id = 0 ): array` | `array<string,` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\TransitionManager::targets_for(` | `targets_for( string $from, int $post_id = 0 ): array` | `string[]` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\TransitionManager::is_valid(` | `is_valid( string $from, string $to, int $post_id = 0 ): bool` | `bool` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\TransitionManager::describe(` | `describe( string $from, string $to, int $post_id = 0 ): array` | `array{slug:` | 1.0.0; 1.2.0: Added $post_id |
| `Workflow\TransitionManager::flush(` | `flush(): void` | `void` | 1.0.0; 1.2.0: Empties every post's entry |

#### `Workflow\PermissionManager`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Workflow\PermissionManager::can_manage(` | `can_manage( ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_audit(` | `can_audit( ?int $user_id = null ): bool` | `bool` | 1.2.0 |
| `Workflow\PermissionManager::can_bypass_publish_gate(` | `can_bypass_publish_gate( ?int $user_id = null ): bool` | `bool` | 1.1.0 |
| `Workflow\PermissionManager::can_attempt_batch(` | `can_attempt_batch( ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_be_reviewer(` | `can_be_reviewer( int $reviewer_id ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::capability_flags(` | `capability_flags( ?int $user_id = null ): array` | `array<string,` | 1.0.0 |
| `Workflow\PermissionManager::can_view_statuses(` | `can_view_statuses( ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::dashboard_post_types(` | `dashboard_post_types( ?int $user_id = null ): array` | `string[]` | 1.0.0 |
| `Workflow\PermissionManager::can_view_dashboard(` | `can_view_dashboard( ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_access_dashboard(` | `can_access_dashboard( ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_see_all_posts(` | `can_see_all_posts( array $post_types, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_list_reviewers(` | `can_list_reviewers( int $post_id = 0, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::reviewer_capabilities(` | `reviewer_capabilities( int $post_id = 0 ): array` | `string[]` | 1.0.0 |
| `Workflow\PermissionManager::can_view_activity(` | `can_view_activity( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_read_post(` | `can_read_post( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_edit_post(` | `can_edit_post( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_assign_reviewer(` | `can_assign_reviewer( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_set_due_date(` | `can_set_due_date( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_comment(` | `can_comment( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.0.0 |
| `Workflow\PermissionManager::can_declare_ai_origin(` | `can_declare_ai_origin( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.2.0 |
| `Workflow\PermissionManager::can_change_status(` | `can_change_status( int $post_id, string $to, ?int $user_id = null ): bool` | `bool` | 1.0.0; 1.1.0: Refuses `approved` to the post's author when self-approval is prevented; 1.2.0: Delegates to `check_change_status()` |
| `Workflow\PermissionManager::check_change_status(` | `check_change_status( int $post_id, string $to, ?int $user_id = null )` | `true\|WP_Error` | 1.2.0 |
| `Workflow\PermissionManager::is_self_approval_blocked(` | `is_self_approval_blocked( int $post_id, ?int $user_id = null ): bool` | `bool` | 1.1.0 |
| `Workflow\PermissionManager::excluded_reviewers(` | `excluded_reviewers( int $post_id ): array` | `int[]` | 1.1.0 |
| `Workflow\PermissionManager::capability_for_status(` | `capability_for_status( string $to, int $post_id = 0 ): string` | `string` | 1.0.0; 1.2.0: Added $post_id |

#### `Workflow\WorkflowManager`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Workflow\WorkflowManager::get_status(` | `get_status( int $post_id ): string` | `string` | 1.0.0 |
| `Workflow\WorkflowManager::get_workflow(` | `get_workflow( int $post_id, ?int $user_id = null ): array` | `array` | 1.0.0; 1.2.0: Adds `blocked_transitions` |
| `Workflow\WorkflowManager::get_capability_hints(` | `get_capability_hints( int $post_id, array $transitions, ?int $user_id = null ): array` | `array{can_change_status:` | 1.0.0 |
| `Workflow\WorkflowManager::get_available_transitions(` | `get_available_transitions( int $post_id, ?int $user_id = null ): array` | `array<int,` | 1.0.0 |
| `Workflow\WorkflowManager::get_blocked_transitions(` | `get_blocked_transitions( int $post_id, ?int $user_id = null ): array` | `array<int,` | 1.2.0 |
| `Workflow\WorkflowManager::can_transition(` | `can_transition( int $post_id, string $from, string $to, ?int $user_id = null, array $args = array() ): bool` | `bool` | 1.0.0; 1.2.0: Added `$args` |
| `Workflow\WorkflowManager::check_transition(` | `check_transition( int $post_id, string $from, string $to, ?int $user_id = null, array $args = array() )` | `true\|WP_Error` | 1.0.0; 1.2.0: Added `$args` |
| `Workflow\WorkflowManager::transition(` | `transition( int $post_id, string $from, string $to, ?int $user_id = null, array $args = array() )` | `true\|WP_Error` | 1.0.0; 1.2.0: Added `$args` |
| `Workflow\WorkflowManager::assign_reviewer(` | `assign_reviewer( int $post_id, int $reviewer_id, ?int $user_id = null )` | `true\|WP_Error` | 1.0.0; 1.1.0: Refuses the post's author while self-approval is prevented |
| `Workflow\WorkflowManager::set_due_date(` | `set_due_date( int $post_id, string $date, ?int $user_id = null )` | `true\|WP_Error` | 1.0.0 |
| `Workflow\WorkflowManager::add_comment(` | `add_comment( int $post_id, string $message, ?int $user_id = null )` | `int\|WP_Error` | 1.0.0 |
| `Workflow\WorkflowManager::set_ai_origin(` | `set_ai_origin( int $post_id, string $origin, ?int $user_id = null, string $via = 'workflow' )` | `true\|WP_Error` | 1.2.0 |

#### `Workflow\Capabilities`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Workflow\Capabilities::all(` | `static all(): array` | `string[]` | 1.0.0 |

Constants (`@api`): `MANAGE_WORKFLOWS`, `CHANGE_WORKFLOW`, `ASSIGN_REVIEWER`, `REVIEW_CONTENT`, `APPROVE_CONTENT`, `VIEW_ACTIVITY`, `BYPASS_PUBLISH_GATE`, `REVISION`, `REVISION_OPTION`.

#### `Content\PostRepository`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Content\PostRepository::get_status(` | `get_status( int $post_id ): string` | `string` | 1.0.0 |
| `Content\PostRepository::has_unknown_status(` | `has_unknown_status( int $post_id ): bool` | `bool` | 1.0.0 |
| `Content\PostRepository::get_reviewer_id(` | `get_reviewer_id( int $post_id ): int` | `int` | 1.0.0 |
| `Content\PostRepository::get_due_date(` | `get_due_date( int $post_id ): string` | `string` | 1.0.0 |
| `Content\PostRepository::get_workflow(` | `get_workflow( int $post_id ): array` | `array{post_id:` | 1.0.0 |
| `Content\PostRepository::is_managed(` | `is_managed( int $post_id ): bool` | `bool` | 1.0.0 |
| `Content\PostRepository::get_ai_origin(` | `get_ai_origin( int $post_id ): string` | `string` | 1.2.0 |
| `Content\PostRepository::content_fingerprint(` | `content_fingerprint( int $post_id ): string`. SHA-256 hex of the title, content and excerpt; `''` for a missing post | `string` | 1.2.0 |
| `Content\PostRepository::fingerprint_of(` | `fingerprint_of( WP_Post $post ): string`. The same, for a post object | `string` | 1.2.0 |
| `Content\PostRepository::latest_revision_id(` | `latest_revision_id( int $post_id ): int`. `0` when there is none | `int` | 1.2.0 |

Constants (`@api`): `META_STATUS`, `META_REVIEWER`, `META_DUE_DATE`, `META_PUBLISH_BYPASS`, `META_AI_ORIGIN`.

#### `Activity\ActivityLogger`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Activity\ActivityLogger::get_actions(` | `get_actions(): array` | `string[]` | 1.0.0 |
| `Activity\ActivityLogger::is_valid_action(` | `is_valid_action( string $action ): bool` | `bool` | 1.0.0 |
| `Activity\ActivityLogger::log(` | `log( int $post_id, string $action, array $args = array() ): int` | `int` | 1.0.0 |
| `Activity\ActivityLogger::get(` | `get( int $id ): ?ActivityEntry` | `ActivityEntry\|null` | 1.0.0 |
| `Activity\ActivityLogger::get_for_post(` | `get_for_post( int $post_id, array $args = array() ): array` | `ActivityEntry[]` | 1.0.0 |
| `Activity\ActivityLogger::latest_for_post(` | `latest_for_post( int $post_id, string $action, ?string $new_value = null ): ?ActivityEntry` | `ActivityEntry\|null` | 1.2.0 |
| `Activity\ActivityLogger::count_for_post(` | `count_for_post( int $post_id, array $args = array() ): int` | `int` | 1.0.0 |
| `Activity\ActivityLogger::get_for_posts(` | `get_for_posts( array $post_ids, int $per_post = 1 ): array` | `array<int,` | 1.0.0 |
| `Activity\ActivityLogger::get_batch(` | `get_batch( array $args = array() ): array`. Args: `after_id`, `limit`, `actions`, `since`, `until` (exclusive), `user_id`, `post_id` | `ActivityEntry[]` | 1.2.0 |
| `Activity\ActivityLogger::purge_before(` | `purge_before( string $before_utc, int $limit = 1000 ): array`. Deletes up to `$limit` (at most 5000) of the oldest rows before the cutoff, records one `activity_pruned` row and fires `sit_cwm_activity_pruned`. Refuses a cutoff that is invalid or under 24 hours old. Free never calls it | `array{count, first_id, last_id}` | 1.2.0 |

Constants (`@api`): `ACTIONS`, `PUBLICATION_ACTIONS`.

#### `Activity\ActivityEntry`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Activity\ActivityEntry::get_id(` | `get_id(): int` | `int` | 1.0.0 |
| `Activity\ActivityEntry::get_post_id(` | `get_post_id(): int` | `int` | 1.0.0 |
| `Activity\ActivityEntry::get_user_id(` | `get_user_id(): int` | `int` | 1.0.0 |
| `Activity\ActivityEntry::get_action(` | `get_action(): string` | `string` | 1.0.0 |
| `Activity\ActivityEntry::get_old_value(` | `get_old_value(): ?string` | `string\|null` | 1.0.0 |
| `Activity\ActivityEntry::get_new_value(` | `get_new_value(): ?string` | `string\|null` | 1.0.0 |
| `Activity\ActivityEntry::get_message(` | `get_message(): ?string` | `string\|null` | 1.0.0 |
| `Activity\ActivityEntry::get_context(` | `get_context(): array` | `array` | 1.0.0 |
| `Activity\ActivityEntry::get_created_at(` | `get_created_at(): string` | `string` | 1.0.0 |

#### `Governance\AiOrigin`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Governance\AiOrigin::label(` | `static label( string $value ): string` | `string` | 1.2.0 |
| `Governance\AiOrigin::sanitize(` | `static sanitize( $value ): string` | `string` | 1.2.0 |
| `Governance\AiOrigin::options(` | `static options(): array` | `array<string,` | 1.2.0 |

Constants (`@api`): `HUMAN`, `AI_ASSISTED`, `AI_GENERATED`, `NOT_DECLARED`, `VALUES`.

#### `Governance\Attestation`

Service id `attestation`. Decides whether approving needs an explicit "I
reviewed this" (the `require_attestation` setting, then the
`sit_cwm_require_attestation` filter) and supplies the statement.

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Governance\Attestation::is_required(` | `is_required( int $post_id ): bool` | `bool` | 1.2.0 |
| `Governance\Attestation::statement(` | `statement(): string` | `string` | 1.2.0 |

#### `Governance\GovernanceReport`

Service id `governance_report`. Computes the site-wide governance figures for
a period (F12): approved share of publications, publications by gate mode,
gate refusals and bypasses, declared AI use and overdue reviews. Read-only;
callers must check `PermissionManager::can_audit()`. Activity is read in
keyset batches of `BATCH` through `ActivityLogger::get_batch()`; nothing is
cached. Served by `GET /sit-cwm/v1/reports/governance` (`rest.reports`).

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Governance\GovernanceReport::build(` | `build( int $period_days, ?DateTimeImmutable $now = null ): array` | `array` (F12 shape) | 1.2.0 |

Constants (`@api`): `PERIODS` (`30, 90, 365`), `BATCH` (`1000`).

#### `Publishing\PublishGate`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Publishing\PublishGate::mode_for(` | `mode_for( string $post_type, int $post_id = 0 ): string` | `string` | 1.1.0 |
| `Publishing\PublishGate::evaluate(` | `evaluate( int $post_id, string $post_type, int $user_id ): GateDecision` | `GateDecision` | 1.1.0 |
| `Publishing\PublishGate::describe(` | `describe( int $post_id, int $user_id ): array` | `array{mode:` | 1.1.0 |

Constants (`@api`): `MODE_OFF`, `MODE_LOG_ONLY`, `MODE_ENFORCE`, `MODES`, `PUBLISH_STATUSES`, `PUBLISHABLE_STATUSES`.

#### `Publishing\GateDecision`

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Publishing\GateDecision::not_applicable(` | `static not_applicable( string $mode ): self` | `self` | 1.1.0 |
| `Publishing\GateDecision::failed_open(` | `static failed_open( string $mode, string $workflow_status ): self` | `self` | 1.1.0 |
| `Publishing\GateDecision::outcome(` | `outcome(): string` | `string` | 1.1.0 |
| `Publishing\GateDecision::mode(` | `mode(): string` | `string` | 1.1.0 |
| `Publishing\GateDecision::workflow_status(` | `workflow_status(): string` | `string` | 1.1.0 |
| `Publishing\GateDecision::reason(` | `reason(): string` | `string` | 1.1.0 |
| `Publishing\GateDecision::is_refused(` | `is_refused(): bool` | `bool` | 1.1.0 |
| `Publishing\GateDecision::is_bypassed(` | `is_bypassed(): bool` | `bool` | 1.1.0 |
| `Publishing\GateDecision::applies(` | `applies(): bool` | `bool` | 1.1.0 |

Constants (`@api`): `OUTCOME_NOT_APPLICABLE`, `OUTCOME_ALLOWED`, `OUTCOME_BYPASSED`, `OUTCOME_REFUSED`, `OUTCOMES`, `REASON_NONE`, `REASON_APPROVED`, `REASON_LOG_ONLY`, `REASON_CAPABILITY`, `REASON_ERROR`.

#### `Audit\ActivityExporter`

Service id `activity_exporter`. Add-ons reuse it instead of writing their own
CSV, so they get the same columns and formula neutralising. It does no
authorization: check `PermissionManager::can_audit()` first.

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Audit\ActivityExporter::columns(` | `columns(): array` | `string[]` | 1.2.0 |
| `Audit\ActivityExporter::export_with(` | `export_with( $handle, array $options = array() ): array`. Options: `filters` (`since`, `until`, `actions`, `user_id`, `post_id`), `extra_columns` (`string[]`, after Free's), `row_filter` (`callable( array $row, ActivityEntry $entry ): ?array`; `$row` is keyed by column, and `null` skips the row, which still counts as read), `max_rows` (`0` = no limit), `after_batch` (`callable(): void`) | `array{read, written, last_id}` | 1.2.0 |

#### `Notifications\NotificationEvents`

The events a site can switch on in Settings. Hooks such as
`sit_cwm_notification_recipients` receive these keys.

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Notifications\NotificationEvents::all(` | `static all(): array` | `string[]` | 1.1.0 |
| `Notifications\NotificationEvents::labels(` | `static labels(): array` | `array<string, string>` | 1.1.0 |

Constants (`@api`): `REVIEWER_ASSIGNED`, `REVIEW_REQUESTED`, `CHANGES_REQUESTED`, `APPROVED`, `COMMENT_ADDED`.

#### `Admin\AdminShell`

The shared header, for add-on screens under the Workflow menu. Add the screen
through `sit_cwm_admin_tabs`, then print `render_header()` and `page_head()`.

| Method | Signature | Returns | Since |
|---|---|---|---|
| `Admin\AdminShell::render_header(` | `render_header(): void` | `void` | 1.2.0 |
| `Admin\AdminShell::page_head(` | `page_head( string $title, string $subtitle = '', string $actions = '' ): string` | `string` | 1.2.0 |
| `Admin\AdminShell::is_plugin_screen(` | `is_plugin_screen(): bool` | `bool` | 1.2.0 |
| `Admin\AdminShell::tabs(` | `tabs(): array` | `array<string, string>` | 1.2.0 |
| `Admin\AdminShell::help_link(` | `help_link(): string` | `string` | 1.2.0 |

### Service ids

`$container->get( $id )` returns the same shared instance every time. These
ids are frozen; every other id is `@internal`.

- `settings`: `Core\Settings`
- `status_manager`: `Workflow\StatusManager`
- `transition_manager`: `Workflow\TransitionManager`
- `permission_manager`: `Workflow\PermissionManager`
- `post_repository`: `Content\PostRepository`
- `activity_logger`: `Activity\ActivityLogger`
- `workflow_manager`: `Workflow\WorkflowManager`
- `publish_gate`: `Publishing\PublishGate`
- `admin_shell`: `Admin\AdminShell`, for wp-admin screens
- `activity_exporter`: `Audit\ActivityExporter`

### Site-wide context contract

Every registry read takes a trailing `int $post_id = 0`, and the four registry
filters receive it. Some callers ask without a post (`$post_id = 0`): the
dashboard status filter and its SQL ordering and "unfinished" clauses, the
editor bootstrap data, `GET /sit-cwm/v1/statuses` and the batch route's
`status` enum. An extension that varies statuses per post **must return, for
`$post_id = 0`, every status any post can have** (a superset). Free core does
not compute that union itself, because it would have to evaluate the filter
for every post.

---

## Hooks

Every `sit_cwm_*` hook, covered by the [stability rule](#stability-rule).
"Since" is the version of the current signature. The
[README](README.md#extensibility) explains the 1.0 hooks in prose.

| Kind | Name | Args | Since |
|---|---|---|---|
| action | `sit_cwm_fs_loaded` | none. Fires once, when the main file loads, right after `sit_cwm_fs()` initialised the Freemius SDK. The Pro add-on initialises its own SDK instance (parent: this product) here | 1.2.0 |
| action | `sit_cwm_loaded` | `Plugin $plugin`. Fires once per request, at the end of `boot()`, after the core (and, in wp-admin, admin) services are registered. REST controllers register later, on `rest_api_init` | 1.2.0 |
| action | `sit_cwm_status_changed` | `int $post_id, string $from, string $to, int $user_id` | 1.0.0 |
| action | `sit_cwm_reviewer_assigned` | `int $post_id, int $reviewer_id, int $previous_id, int $user_id` | 1.0.0 |
| action | `sit_cwm_due_date_changed` | `int $post_id, string $date, string $previous, int $user_id` | 1.0.0 |
| action | `sit_cwm_comment_added` | `int $post_id, int $activity_id, string $message, int $user_id` | 1.0.0 |
| action | `sit_cwm_ai_origin_changed` | `int $post_id, string $origin, string $previous, int $user_id, string $via`. `$previous` is `''` when nothing was declared; `$via` is `workflow`, `post_api` or `default` (the creation stamp, whose `$user_id` is `0` when nobody is logged in) | 1.2.0 |
| action | `sit_cwm_activity_logged` | `int $activity_id, ActivityEntry $entry`. Publication rows fire it too; there is no separate publication action | 1.0.0 |
| action | `sit_cwm_content_changed` | `int $post_id, string $old_hash, string $new_hash, int $user_id, string $workflow_status`. Fires on every edit to the title, content or excerpt outside `draft`, `writing` and `needs_changes`. Free refuses nothing because of an edit | 1.2.0 |
| action | `sit_cwm_activity_pruned` | `int $count, int $first_id, int $last_id, string $before_utc`. Fires once per `purge_before()` call that deleted something | 1.2.0 |
| action | `sit_cwm_db_upgraded` | `string $from_version, string $to_version` | 1.0.0 |
| filter | `sit_cwm_statuses` | `array $statuses, int $post_id`. **Signature changed in 1.2.0** (added `$post_id`; see the [site-wide context contract](#site-wide-context-contract)) | 1.2.0 |
| filter | `sit_cwm_transition_map` | `array $map, int $post_id`. **Signature changed in 1.2.0** | 1.2.0 |
| filter | `sit_cwm_rollback_transitions` | `array $rollbacks, int $post_id`. **Signature changed in 1.2.0** | 1.2.0 |
| filter | `sit_cwm_status_capability_map` | `array $map, int $post_id`. **Signature changed in 1.2.0** | 1.2.0 |
| filter | `sit_cwm_can_transition` | `bool $allowed, int $post_id, string $from, string $to, int $user_id`; return `bool\|WP_Error`. **Signature changed in 1.2.0**: a `WP_Error` denies with its own code and message, but only when the capability checks passed (see [the contract](#the-sit_cwm_can_transition-contract)) | 1.2.0 |
| filter | `sit_cwm_available_transitions` | `array $transitions, int $post_id, string $from, int $user_id` | 1.0.0 |
| filter | `sit_cwm_require_attestation` | `bool $required, int $post_id`. Whether approving the post needs the approver to confirm they reviewed it; only boolean `true` requires | 1.2.0 |
| filter | `sit_cwm_disclosure_enabled` | `bool $enabled, int $post_id`. Whether the review disclosure may show for the post, starting from the setting; only boolean `true` enables. The other conditions (published, approved, an approval row exists) still apply | 1.2.0 |
| filter | `sit_cwm_enabled_post_types` | `string[] $post_types` | 1.0.0 |
| filter | `sit_cwm_available_post_types` | `array $post_types` | 1.0.0 |
| filter | `sit_cwm_activity_actions` | `string[] $actions` | 1.0.0 |
| filter | `sit_cwm_activity_action_labels` | `array $labels` | 1.0.0 |
| filter | `sit_cwm_assignable_reviewers` | `array $query, int $post_id, int $user_id` | 1.0.0 |
| filter | `sit_cwm_publish_gate_mode` | `string $mode, string $post_type, int $post_id` (`0` when not about one post). A value outside `PublishGate::MODES` resolves to `off` | 1.1.0 |
| filter | `sit_cwm_publish_gate_passes` | `bool $passes, int $post_id, string $workflow_status, string $mode`; return `bool\|WP_Error`. Only `true` passes; a `WP_Error` is treated as `false` and its message is not shown yet | 1.1.0 |
| action | `sit_cwm_publish_gate_refused` | `int $post_id, GateDecision $decision, int $user_id, string $layer` | 1.1.0 |
| action | `sit_cwm_publish_gate_bypassed` | `int $post_id, GateDecision $decision, int $user_id, string $layer` (reason `log_only` or `capability`) | 1.1.0 |
| action | `sit_cwm_publish_gate_failed` | `string $layer, Throwable $error, int $post_id` | 1.1.0 |
| filter | `sit_cwm_notification_recipients` | `int[] $user_ids, string $event, int $post_id, int $actor_id` | 1.1.0 |
| filter | `sit_cwm_notification_message` | `array{subject: string, body: string} $message, string $event, int $post_id, int $recipient_id` | 1.1.0 |
| action | `sit_cwm_notification_sent` | `string $event, int $post_id, int $recipient_id, bool $sent` | 1.1.0 |
| filter | `sit_cwm_prevent_self_approval` | `bool $prevent, int $post_id`. Defaults to the "Prevent people from approving their own content" setting; only `true` prevents (E16) | 1.1.0 |
| filter | `sit_cwm_posts_query_args` | `array $args, WP_REST_Request $request, int $user_id`. May add `meta_query`, `tax_query`, `date_query` and `post__in`; `post_types` can only narrow, and `visible_to` is always reset | 1.2.0 |
| filter | `sit_cwm_admin_menu_position` | `int\|float $position`. Default `Dashboard::MENU_POSITION` (26, after Comments); a non-numeric value falls back to it | 1.2.0 |
| filter | `sit_cwm_posts_item` | `array $item, WP_Post $post, int $user_id`. Adds keys to a `GET /posts` row; core keys are restored afterwards. Runs once per row, so prime anything it reads | 1.2.0 |
| filter | `sit_cwm_posts_item_schema` | `array $properties`, starting empty. Adds properties to the row schema; core names are skipped | 1.2.0 |
| filter | `sit_cwm_review_statuses` | `string[] $statuses`, default `[ 'review' ]`. The statuses counted by `in_review` and `in_review_mine` in `GET /posts/summary`, returned as `review_statuses`. `review` is always kept, and unknown slugs are dropped | 1.2.0 |
| filter | `sit_cwm_script_dependencies` | `string[] $deps, string $entry`, starting empty. Handles to load before a build entry (`sidebar`, `classic`, `dashboard` …). Register the handle first: an unregistered one is left out, because WordPress would drop Free's script. The entry's own dependencies cannot be removed | 1.2.0 |
| filter | `sit_cwm_admin_tabs` | `array<string, string> $tabs`, page slug ⇒ label, starting empty. Adds tabs between Settings and Getting Started. A slug must match `^sit-cwm-[a-z0-9-]+$`; it shows only when the page is registered under the Workflow menu and the user has its capability, and it makes the page a plugin screen (body class, tokens). Core tabs cannot be removed or relabelled | 1.2.0 |
| filter | `sit_cwm_show_promotions` | `bool $show`, default `true`. Return `false` and Free shows no promotion of Pro anywhere (`Promotions::stage()` is `owned`); Pro does this. Returning `true` cannot turn promotion on before the SDK reports add-ons for sale | 1.2.0 |

`$layer` is one of `rest`, `save`, `schedule`, `backstop`.

### JavaScript extension points

`@wordpress/hooks` names, covered by the [stability rule](#stability-rule). They
fire in the block editor sidebar and the classic editor meta box.

| Kind | Name | Args | Since |
|---|---|---|---|
| filter | `sitCwm.workflowPanel.sections` | `sections: Array<{ name: string, order: number, render: Component }>, context: { postId, isClassic, workflow }`. Returns the sections to show after the core controls and before the activity timeline, sorted by `order`, then `name`. `render` receives the context as props. Malformed entries are dropped, and a section that throws is hidden on its own | 1.2.0 |
| action | `sitCwm.workflow.changed` | `{ postId, workflow }`. Fires whenever the panel stores a new server response: the first load, every refetch and every workflow change. Never dispatch `sitCwm.workflow.refresh` from it, or the two loop | 1.2.0 |
| action | `sitCwm.workflow.refresh` | `{ postId }`. Free listens to this one: an add-on fires it after changing something on the server, and the panel showing that post refetches | 1.2.0 |

The dashboard has one filter of its own:

| Kind | Name | Args | Since |
|---|---|---|---|
| filter | `sitCwm.dashboard.fields` | `fields: Field[]`, the core fields. New entries with a string `id` are appended after them; core fields cannot be removed or replaced. Added fields can always be hidden and never sort. A field with `elements` and `filterBy: { operators: [ 'is' ] }` is filterable: Free sends its value as `<field.id>=<value>` on `GET /posts`, for `sit_cwm_posts_query_args` to read through `$request->get_param()`, and keeps it in the page URL. An id that is a core query argument or URL key cannot be filtered. `defaultVisible: true` starts the column visible in the table and grid | 1.2.0 |

Load the add-on's script before Free's with `sit_cwm_script_dependencies`, so its
filters exist at Free's first render.

Keep a section's `render` the same function between renders (define it once,
outside the filter callback), or React remounts it and it loses its state.
Sections render only in these editor contexts. Promotion must never use them
(roadmap §4.5).

An activity row whose action Free does not know reads "{user} — {action_label}",
with the label from `sit_cwm_activity_action_labels`, so an add-on's rows need no
JavaScript.

---

## Extending (for add-ons)

An add-on (Pro included) extends Free through three things only: the
[hooks](#hooks), the [`@api` PHP surface](#public-api-frozen-in-120) and the
[REST API](REST-API.md). It never edits Free's files and never calls an
`@internal` class.

The worked example is the **probe add-on**,
`tests/fixtures/sit-cwm-probe/sit-cwm-probe.php`: a single-file plugin, never
shipped, that adds a *Legal Review* step. It touches nothing under
`includes/` or `admin/`, and `tests/php/integration/ProbeAddonTest.php` asserts
each of its seven behaviours, so if a seam breaks, that test fails. Copy its
patterns:

1. **Add a status.** `sit_cwm_statuses` adds `legal_review` (label, colour,
   `order` 35, which sorts it between Review and Needs Changes). It is added for
   every `$post_id`, including `0`; see the
   [site-wide context contract](#site-wide-context-contract).
2. **Rewire the graph.** `sit_cwm_transition_map` sets `review → [legal_review,
   needs_changes]` and `legal_review → [approved, needs_changes]`, so
   `review → approved` disappears. The engine, the sidebar and the dashboard
   follow the filtered map; nothing else changes.
3. **Guard a status with a capability.** `sit_cwm_status_capability_map` maps
   `legal_review` to `sit_cwm_probe_legal_review`, which the probe's activation
   hook grants to editors and administrators. Use a capability, never a role
   check.
4. **Veto a step with a reason.** `sit_cwm_can_transition` returns
   `new WP_Error( 'sit_cwm_probe_checklist', 'The legal checklist is not
   complete.', array( 'status' => 422 ) )` for `approved` while a post meta
   checklist is incomplete. The REST route returns that error as is, and
   `blocked_transitions` lists it in advance. A user without the capability
   for the step sees `sit_cwm_forbidden` instead (see
   [the contract](#the-sit_cwm_can_transition-contract)). Return `$allowed`
   unchanged when you have no opinion.
5. **React to changes.** `sit_cwm_status_changed` records each move. This is
   where notifications, Slack messages or a rules engine attach.
6. **Add a dashboard view.** `sit_cwm_posts_query_args` adds a `meta_query`
   clause when the request carries `view=legal_checklist_open`. Add clauses;
   do not replace `visible_to` or widen `post_types` (both are enforced).
7. **Call the engine.** On `sit_cwm_loaded` the probe keeps
   `$plugin->container()`. Later, `sit_cwm_probe_send_to_legal()` calls
   `$container->get( 'workflow_manager' )->transition( $post_id, 'review',
   'legal_review', $user_id )`, which runs every check a REST request would.
   Outside that action, `sit_cwm_container()` returns the same container (or
   `null` before boot).

Two habits the probe also shows:

- **Register and unregister symmetrically.** One list of hooks drives
  `sit_cwm_probe_register()` and `sit_cwm_probe_unregister()`, so tests add
  and remove the add-on cleanly.
- **Guard your constants** with `defined()` so the file can be loaded twice.

Rules that keep an add-on safe across releases:

- Depend only on `@api` methods and the frozen [service ids](#service-ids);
  both follow the [stability rule](#stability-rule).
- Never write workflow meta directly. Go through `WorkflowManager` so the
  checks, the activity row and the actions all happen.
- Add new activity actions through `sit_cwm_activity_actions` and their labels
  through `sit_cwm_activity_action_labels`; put extra facts in the row's
  `context`, not in new tables, unless volume demands it.
- Load after Free: hook into `sit_cwm_loaded` rather than `plugins_loaded`.

**A real add-on.** SapphireIT Editorial Workflow Pro is built only on this public
surface: the hooks, the `@api` classes, the service ids and REST. It adds stages,
workflow templates, reviewer groups and approval rules without editing a file here
or calling an `@internal` class. Its own `ARCHITECTURE.md` lists each seam it uses
and why, so it is the place to look for these patterns at full scale.

---

## Data model

### Post meta (decision D6)

| Key | Type | Default | Sanitizer |
|---|---|---|---|
| `_sit_cwm_status` | string | `draft` | `StatusManager::sanitize()` — `sanitize_key` plus an allow-list against the registry |
| `_sit_cwm_reviewer_id` | integer | `0` | `absint`, existing user, must hold `sit_cwm_review_content`. Negative IDs are rejected, not flipped |
| `_sit_cwm_due_date` | string | `''` | Round-trip `Y-m-d` parse; `''` clears |
| `_sit_cwm_publish_bypass_by` | integer | — | `absint`. User id that scheduled a failing post under the bypass capability (1.1). `show_in_rest => false`, `auth_callback` always false, locked like `_sit_cwm_status` |
| `_sit_cwm_ai_origin` | string | `''` | `AiOrigin::sanitize()`: exactly `human`, `ai_assisted` or `ai_generated`, else `''`. Declared AI use (1.2); unset reads as "Not declared" and existing posts are not migrated. REST schema `enum [ '', …VALUES ]`, `context: [ 'edit' ]`, `auth_callback` always false, locked like `_sit_cwm_status`. `PostRepository::set_ai_origin()` refuses `''`, so a declaration can change but not be withdrawn |

The first three are registered with `register_post_meta()`, `single => true`,
`show_in_rest => true` with `context: [ 'edit' ]` — so a reviewer ID or due date
never leaks into the public `view` context of a published post — and an
`auth_callback` that delegates to `PermissionManager`.

`_sit_cwm_status` is additionally locked against direct writes: its
`auth_callback` returns false, **and** `map_meta_cap` maps
`add_/edit_/delete_post_meta` on that key to `do_not_allow`. The belt and braces
are deliberate — multisite super admins bypass `auth_callback`. The result is
that the status can only change by going through the state machine.

### Activity table (decision D8)

`{$wpdb->prefix}sit_cwm_activity`:

| Column | Type | Notes |
|---|---|---|
| `id` | `bigint(20) unsigned` | `AUTO_INCREMENT`, primary key |
| `post_id` | `bigint(20) unsigned` | |
| `user_id` | `bigint(20) unsigned` | `0` = system |
| `action` | `varchar(50)` | Closed set: `status_changed`, `reviewer_assigned`, `reviewer_cleared`, `due_date_set`, `due_date_cleared`, `comment_added`, since 1.1 `post_published`, `post_unpublished`, `publish_gate_refused`, `publish_gate_bypassed` (`ActivityLogger::PUBLICATION_ACTIONS`), and since 1.2 `ai_origin_changed` (old value `null` when nothing was declared, `context.via` one of `workflow`, `post_api`, `default`), `activity_pruned` (post id `0`, `context` `{before, count, first_id, last_id}`; no per-post query lists it) and `content_changed` (old and new value are the fingerprints, `context` `{workflow_status, source}`; at most one row per post and user in five minutes). An approval's `status_changed` row carries `context.content_hash` and `context.revision_id`, and `post_published` and `post_unpublished` carry `context.content_hash`. No schema change |
| `old_value` | `varchar(191)` NULL | Status slug or user ID, as text |
| `new_value` | `varchar(191)` NULL | |
| `message` | `text` NULL | Comment body, `wp_kses_post()` |
| `context` | `longtext` NULL | JSON extras. **Never** serialized PHP — nothing here is ever `unserialize()`d |
| `created_at` | `datetime` | UTC |

Indexes:

| Key | Columns | Serves |
|---|---|---|
| `PRIMARY` | `id` | |
| `post_created` | `(post_id, created_at)` | The timeline query and the dashboard's last-activity batch. `EXPLAIN` must show `type: ref, key: post_created` |
| `user_id` | `(user_id)` | "What has this person done" (Pro) |
| `action` | `(action)` | The `action` filter on the timeline |

Why a table and not post meta: an activity log is append-only, needs ordering
and pagination, and grows without bound. A serialized array in meta would be
read and rewritten in full on every append, would break under concurrent writes,
and could not be indexed or paginated.

Schema version lives in the `sit_cwm_db_version` option (not autoloaded) and is
compared on `plugins_loaded`, so an upgrade runs without reactivation.

### Options

| Option | Autoloaded | Contents |
|---|---|---|
| `sit_cwm_settings` | yes | `{ post_types, delete_data_on_uninstall, publish_gate: { post_type: mode }, notifications: { event: bool }, prevent_self_approval, ai_origin_defaults: { post_type: ai_origin }, require_attestation }` — small on purpose. Missing keys are filled from `Settings::defaults()`, so 1.0 sites need no migration |
| `sit_cwm_db_version` | no | Schema version (still `1.0.0`: 1.1 changes no schema) |
| `sit_cwm_caps_revision` | no | Capability revision applied (`2` since 1.1) |
| `sit_cwm_review_notice` | no | `{ first_seen, approved_posts, snooze_until, done }` (`ReviewNotice`, 1.3.0). Holds at most three post ids |

### Uninstall

`Core\Uninstaller::run()` (`@internal`, 1.2.0) is hooked to the Freemius SDK's
`after_uninstall` action. It replaced `uninstall.php`, which Freemius requires
gone: a present `uninstall.php` stops the SDK's uninstall event, and WordPress
prefers that file over a registered hook. WordPress includes the main file
before firing the hook, so the autoloader exists, but `plugins_loaded` has not
fired and the class never touches the container.

Only when `delete_data_on_uninstall` is on, it drops the activity table,
deletes the options, removes all `_sit_cwm_*` post meta with a prepared `LIKE`
delete, and strips the plugin's capabilities from **every** role — not just the four
in `role_map()`, so grants a site owner added to custom roles are cleaned up
too. It also deletes every user's `sit_cwm_dismissed_hints` (1.2.0) and
`sit_cwm_dismissed_offers` (1.3.0) user meta, both from `Promotions`. On a network it runs for every site. Otherwise
behaviour is unchanged from 1.1.

---

## Known trade-offs

These are real limitations, chosen deliberately. Each names its Pro follow-up.

### 1. Multi-field updates are not transactional

`POST /posts/{id}/workflow` can change the reviewer, the due date and the status
in one call. All three are authorized and validated *before* anything is
written, then applied in a fixed order (reviewer → due date → status). But the
writes are separate `update_post_meta()` calls with no transaction around them:
if the status write fails after the reviewer write succeeded — realistically
only a concurrent edit landing between the check and the write — the reviewer
change stays applied and the response reports the status error.

*Why accepted:* WordPress' options and meta APIs are not transactional, and
wrapping `$wpdb` in explicit transactions across core API calls is fragile (and
a no-op on MyISAM). The window is a few hundred microseconds after every check
has already passed.

*Pro follow-up:* a compensating write — replay the pre-change snapshot the
permission check already loaded — plus an `activity` row recording the partial
application.

### 2. No object caching

Every request re-reads the status registry, the transition map and the post's
meta. The registry and map are memoised **per request** (and only once `init`
has fired, so untranslated labels are never cached), but nothing is written to
`wp_cache_*` or a transient.

*Why accepted:* the data is small, `get_post_meta()` is already served by
WordPress' own post-meta cache, and a cache is a correctness liability in a
plugin whose whole job is answering "what is the status *right now*". The
concurrency guard depends on reading fresh state.

*Pro follow-up:* cache the *derived* per-user permission matrix (the expensive
part) under a key that includes the user, the post and the post's
`modified_gmt`, invalidated on `sit_cwm_status_changed`.

### 3. `meta_query` does not scale indefinitely

The dashboard filters on `_sit_cwm_status`, `_sit_cwm_reviewer_id` and
`_sit_cwm_due_date` through `WP_Query`'s `meta_query`. Each clause is a join
against `wp_postmeta`, a table that grows with every plugin on the site. The
query keeps the most selective clause first and combines at most a few clauses,
and the collection is capped at 100 rows per page with `fields => ids`, so a
page costs a fixed number of queries regardless of its size — but the *join*
itself gets slower as `wp_postmeta` grows.

*Why accepted:* it is correct, it uses core APIs, and it is comfortably fast at
the scale Free targets (measured against 500 posts / 5 000 activity rows; see
[DEVELOPMENT.md](DEVELOPMENT.md#budgets)).

*Pro follow-up:* a dedicated `{$wpdb->prefix}sit_cwm_index` table holding
status, reviewer and due date per post, with a composite index, kept in sync
from `sit_cwm_status_changed` and friends. The `PostRepository` query method is
the single seam it would replace.

### 4. The 409 guard is not a lock

Covered [above](#the-409-concurrency-guard): it closes the human-scale
read-modify-write window, not a microsecond-scale write race. A genuine
simultaneous double-write can still produce a lost update.

*Pro follow-up:* `SELECT … FOR UPDATE` on a row in the index table from (3),
which gives a real lock to take — something the meta table cannot offer.

### 5. Bulk actions are bounded, not queued

A batch is capped at 100 posts and runs synchronously inside the request.
Batches over 50 raise the memory limit to the admin limit; the **time** limit is
never lifted, because `MAX_ITEMS` is what bounds the runtime.

*Why accepted:* a queue needs `wp_cron` (unreliable on low-traffic sites) or a
real worker, and partial-progress reporting. 100 posts covers a full dashboard
page.

*Pro follow-up:* an Action Scheduler-backed queue with progress reporting.

### 6. Free never prunes the activity log

Rows accumulate forever and are only removed at uninstall. A busy site
accumulates a few rows per post per cycle.

*Why accepted:* an audit log that deletes itself is not an audit log, and the
table is narrow and indexed.

*Pro follow-up:* pruning is available to add-ons through `purge_before()`; Free
never calls it. Pro's retention policy archives rows before pruning them.

### 7. `@wordpress/dataviews` is bundled, not a core script

It is not registered by every supported WordPress version, so it ships inside
`dashboard.js`. Since 1.3.0 it is the library's `/wp` build, which brings its
own components instead of unlocking private ones from core, where WordPress 7.2
removed several. `11.3.0` is pinned exactly and works on 6.8+
([details](DEVELOPMENT.md#bundle-size-and-wordpressdataviews)).

*Pro follow-up:* none needed — newer DataViews become usable as the minimum
supported version rises.

### 8. The publish gate only sees writes that pass WordPress hooks

A direct `$wpdb` update of `wp_posts.post_status`, or code that removes the
plugin's hooks, is invisible to every layer and to the publication log. Paths
that skip `wp_insert_post_data` (such as `wp_publish_post()`) are caught by the
backstop *after* the post reached `publish`, so other plugins' hooks on that
transition may already have run. The full list is in
[WORKFLOW.md](WORKFLOW.md#what-the-gate-does-not-cover).

*Why accepted:* a plugin cannot intercept SQL it does not issue, and hooking
earlier than WordPress offers would mean patching core.

*Pro follow-up:* none possible in PHP; a database trigger is outside what a
WordPress plugin should install.

### 9. AI use is declared, not detected

The AI origin of a post (`human`, `ai_assisted`, `ai_generated`) is whatever a
person or an agent declared. Nothing in the plugin inspects content, and a
wrong declaration is not caught. What the plugin guarantees is accountability
for the declaration: each change is an `ai_origin_changed` row naming the user
and how it arrived (`via`), and each publication records the value at that
moment.

*Why accepted:* AI-text detectors are unreliable, give false positives on
human writing (above all non-native English), and are trivially defeated by
light editing. A governance record built on a guess would be worse than one
built on an attributable statement. Inspecting content would also mean
sending it to an external service, which the plugin does not do. The docs,
the settings help and the readme say "declared, not detected" so nobody reads
the label as a verdict.

*Pro follow-up:* stricter declaration rules (for example requiring a
declaration before review) are possible through existing hooks. Detection is
not planned.

---

# Reference detail

The sections above are the design. The ones below are the exact contracts —
check order, error codes, filter semantics — written as the classes were built,
and the security review that audited them.

## Authorization (`Sit_Cwm\Workflow\PermissionManager`)

Every workflow authorization question is answered by `PermissionManager`.
Nothing else calls `current_user_can()` for workflow decisions; all checks use
`user_can( $user_id, … )` so they work for arbitrary users and in bulk loops.

`PermissionManager` decides *who may reach a status*. It does **not** decide
whether `from → to` is a legal edge — that is `TransitionManager`.
`WorkflowManager` is the only class that combines the two, so neither can be
bypassed by the other.

### `can_change_status( $post_id, $to, $user_id )` — order of checks

1. The user exists (`0` / logged-out / unknown → deny). **Hard gate.**
2. The post exists and its type is workflow-enabled. **Hard gate.**
3. `edit_post` on this specific post (WordPress's own object-level check).
4. The capability mapped to `$to` (`sit_cwm_status_capability_map`; unknown
   statuses require `sit_cwm_manage_workflows`).
5. For `published`: also `publish_post` on this post.
6. The result of 3–5 passes through
   `sit_cwm_can_transition( $allowed, $post_id, $from, $to, $user_id )`.

### The `sit_cwm_can_transition` contract

- The filter runs **last**, so its return value is final for checks 3–5:
  returning `false` vetoes an allowed move (Pro can tighten rules), and
  returning `true` grants a move capabilities would deny (Pro can widen —
  deliberately; a filter that blindly returns `true` opens every status to every
  user who reaches it).
- It never runs for the hard gates 1–2: no filter can grant a logged-out user,
  a missing post, or a post whose type has no workflow. The filter is therefore
  never the *only* gate.
- Only boolean `true` allows; any other value denies.
- Structural validity (`TransitionManager`) is checked separately by
  `WorkflowManager` and cannot be widened through this filter.

### Other permission checks

All require an existing user, a managed post and `edit_post` on it, plus:

| Method | Capability |
|---|---|
| `can_read_post` | WP `read_post` instead of `edit_post` (visibility gate) |
| `can_edit_post` | — |
| `can_view_activity` | `sit_cwm_view_activity` |
| `can_comment` | `sit_cwm_view_activity` |
| `can_declare_ai_origin` | `sit_cwm_change_workflow` (1.2). Asked by `WorkflowManager::set_ai_origin()` |
| `can_assign_reviewer` | `sit_cwm_assign_reviewer` |
| `can_set_due_date` | `sit_cwm_assign_reviewer` |
| `can_manage` (no post) | `sit_cwm_manage_workflows` |
| `can_bypass_publish_gate` (no post) | `sit_cwm_bypass_publish_gate` (1.1). Asked only by `PublishGate`; multisite super admins pass implicitly |
| `is_self_approval_blocked` | — (1.1). True when the user is the post's `post_author` and `sit_cwm_prevent_self_approval` returns `true`. `can_change_status()` refuses `approved` when it is; `WorkflowManager` then returns `sit_cwm_self_approval` (403) |
| `excluded_reviewers` | — (1.1). The post's author while self-approval is prevented, else `[]`. `UserController` excludes them from `GET /users?post_id=`; `assign_reviewer()` refuses them |

Role grants live only in `Capabilities::role_map()` and are applied at
activation (`Capabilities::add_caps()`, idempotent) and removed on uninstall
(`Capabilities::remove_caps()`, every role).

## Orchestration (`Sit_Cwm\Workflow\WorkflowManager`)

The single entry point for every workflow mutation and for the REST-shaped
read model (`get_workflow()`). REST controllers, the sidebar, bulk actions and
Pro code call it; they never write meta or activity rows themselves.

### Post gate (every method)

A post that is missing, not workflow-enabled, **or not readable by the acting
user** (`PermissionManager::can_read_post`) yields the identical
`sit_cwm_not_managed` 404. A 403 is therefore only ever returned for a post the
user can already see. Read methods return `[]` / `false` in the same cases.

### `transition( $post_id, $from, $to, $user_id )` — order of checks

| # | Check | Error |
|---|---|---|
| 1 | Post gate | `sit_cwm_not_managed` 404 |
| 2 | `$from` equals the stored status (optimistic concurrency) | `sit_cwm_status_conflict` 409 |
| 3 | `$to` is a registered status | `sit_cwm_invalid_status` 400 |
| 4 | `$from → $to` is in the transition map | `sit_cwm_invalid_transition` 400 |
| 5 | `PermissionManager::can_change_status` | `sit_cwm_forbidden` 403 |
| 6 | Attestation: `$to` is `approved`, `Attestation::is_required()`, and `$args['attested']` is not boolean `true` (1.2) | `sit_cwm_attestation_required` 422 |

Then: persist → log one `status_changed` row → `sit_cwm_status_changed`. An
attested approval stores `attested: '1'` and the statement in the row's context,
whether or not attestation was required.
`can_transition()` runs the same private validator without writing, and
`transition()` always re-validates, so there is no check-then-act gap between
the two. The 409 guard is application-level, not a database lock.

### Reviewer, due date, comment

Post gate (404) → capability (403) → input validation (400:
`sit_cwm_invalid_user`, `sit_cwm_invalid_date`, `sit_cwm_empty_comment`) →
persist → one activity row → D10 action. Authorization runs *before* input
validation so a user without the capability cannot use 400-vs-403 to probe
which user ids exist. Re-assigning the same reviewer or date is a no-op that
returns `true` and logs nothing. A persistence failure after all checks is
`sit_cwm_update_failed` 500.

Failing calls write no meta, no activity rows and fire no actions.

### `available_transitions` and `capabilities`

Courtesy data for the UI to hide controls; never trusted on the way back in.
`sit_cwm_available_transitions` may remove, reorder or relabel entries but
cannot add a slug the user was not already allowed.

### Reviewer eligibility

`assign_reviewer()` accepts only an existing user who holds
`sit_cwm_review_content` (`PermissionManager::can_be_reviewer()`); anyone else
is `sit_cwm_invalid_user` 400. The check runs after authorization, like the
existence check, and applies to single and bulk requests alike.

## Bulk actions (`Sit_Cwm\Workflow\BulkProcessor`)

`POST /sit-cwm/v1/posts/batch` takes `{ post_ids, action, payload }` with
`action` one of `change_status` (`{ status }`), `assign_reviewer`
(`{ reviewer_id }`) or `set_due_date` (`{ due_date }`).

- **The permission check only gates the attempt.**
  `PermissionManager::can_attempt_batch()` requires a logged-in user with
  `sit_cwm_manage_workflows` or `edit_posts`. It grants nothing on any post.
- **Every post re-runs the single-item path.** `BulkProcessor` loops over the
  unique ids and calls the same `WorkflowManager` method a single request
  uses. There is no bulk SQL and no permission check hoisted out of the loop,
  so a batch can never do more than the same requests sent one by one.
- `change_status` starts from each post's **own** current status; the client
  cannot supply one `from` for many posts. Posts whose status makes the move
  illegal fail with `sit_cwm_invalid_transition` instead of being forced.
- Missing, trashed, not workflow-enabled and unreadable posts all fail with the
  identical `sit_cwm_invalid_post` entry.
- The answer is HTTP 200 with `succeeded` (ids), `failed`
  (`{ post_id, code, message, status }`) and `items` (fresh workflow state of
  each success). Only a malformed request as a whole is a 400: 0 or more than
  100 ids, an unknown action, a payload that lacks the action's key or carries
  unknown keys, an invalid date.
- Each success logs its own activity row and fires its own D10 action. No
  aggregate event exists.
- Runtime is bounded by the 100-id cap. Batches over 50 ids raise the memory
  limit to the admin limit; the time limit is never lifted.

## Security review (step 20)

### Information-disclosure rules

1. A post that is missing, not workflow-enabled, or not readable by the user
   gets the **identical 404** (code, message, status): `sit_cwm_not_managed` on
   per-post routes, `sit_cwm_invalid_post` per batch item. A 403 is only
   returned when the user can read the post but may not perform the action.
   *(Fixed in step 20: `AbstractController::resolve_post()` used to answer
   missing ids with `sit_cwm_invalid_post` and hidden posts with
   `sit_cwm_not_managed`, which let anyone enumerate hidden post ids.)*
2. `/users` is gated by `can_list_reviewers()`, returns id, display name and
   avatar only, and searches display name and nicename, never login or email.
3. Activity and comments require `sit_cwm_view_activity` and `edit_post` on
   that post, behind the readable-post gate.
4. Error messages are generic and never include post titles or content.

### Checklist

| Area | Rule | Result |
|---|---|---|
| Authorization | No `permission_callback => '__return_true'` | ✅ grep empty; `NegativeSuiteTest` asserts every route |
| | Checks run login → capability → post access → transition validity | ✅ in every permission callback. WordPress validates the argument schema before calling `permission_callback`, so malformed input can answer 400 before 401/403 (core behaviour) |
| | No `current_user_can()` outside `PermissionManager` | ✅ exception E1 |
| | No role names outside `Capabilities::role_map()` | ✅ grep empty (settings help text names roles in translated prose only) |
| | Per-post decisions use `edit_post`/`publish_post`/`read_post` with the id | ✅ exception E3 for non-per-post gates |
| | Bulk paths re-check per post | ✅ `BulkProcessor` |
| Input | Every REST arg has `type` + `sanitize_callback` (+ `enum`/`validate_callback` for closed domains) | ✅ after adding `sanitize_key` to `orderby`/`order` on `GET /posts` (step 20 fix) |
| | `wp_unslash()` before sanitizing superglobals | ✅ n/a: plugin code never reads `$_GET`/`$_POST`/`$_REQUEST` (grep empty); the settings form goes through `options.php` |
| | `absint()` for ids, no `intval()` | ✅ grep empty; negative reviewer ids are rejected, not flipped |
| | Dates validated by round-trip parse | ✅ `PostRepository::sanitize_due_date()` |
| | Comments `wp_kses_post` + length cap | ✅ 5000 characters |
| | Unknown request fields ignored, never persisted | ✅ workflow route ignores them; batch payload rejects unknown keys; settings sanitize drops them |
| Output | Every echo in `admin/` escaped at output | ✅ `Dashboard`, `Settings` |
| | JSON to JS via `wp_json_encode()` | ✅ `Assets::add_bootstrap()` |
| | No `dangerouslySetInnerHTML` in `src/` | ✅ grep empty |
| | Errors never leak titles/content | ✅ |
| Database | `$wpdb->prepare()` everywhere; `IN ()` lists from `array_fill()` placeholders | ✅ |
| | `ORDER BY`/`LIMIT` from whitelists and `%d` | ✅ |
| | Table name only from `Database::table_name()` | ✅ |
| | Every DB `phpcs:ignore` has a why-comment | ✅ all reviewed |
| General | No `eval()`, variable `include`, `unserialize()` of stored data | ✅ exception E4 |
| | ABSPATH guard on every PHP file | ✅ every file in `includes/`, `admin/` and the main file (generated `assets/build/*.asset.php` excluded as build output; the vendored `freemius/` SDK is third-party code, excluded and never edited) |
| | Uninstall cleanup only on the SDK's `after_uninstall`, only with the opt-in set | ✅ `Core\Uninstaller` (1.2.0; was `uninstall.php` guarded by `WP_UNINSTALL_PLUGIN`) |
| | Nonces on non-REST forms/AJAX | ✅ the settings form (Settings API nonce, `option_page_capability_sit_cwm_settings_group` → `sit_cwm_manage_workflows`) and four `admin_post_` handlers (`ActivityExport`, two in `Promotions`, `ReviewNotice`), each nonce first, then capability; no AJAX handlers |
| | No secrets in the bootstrap JS object | ✅ `restNamespace`, `statuses`, capability flags, `postTypes`, `adminUrl` |

### Exceptions (allowed deliberately)

- **E1** `current_user_can( 'activate_plugins' )` in
  `sapphireit-editorial-workflow.php`: decides only whether to show the
  "PHP too old" notice, runs before the autoloader, not a workflow decision.
- **E2** `$wpdb->query()` in `Database::drop()` (`DROP TABLE` on the name from
  `table_name()`) and `Core\Uninstaller` (prepared `LIKE` delete of `_sit_cwm_*`
  meta; `uninstall.php` before 1.2.0). Neither takes user input.
- **E3** The bare `edit_posts` primitive in
  `PermissionManager::can_view_statuses()` and `can_attempt_batch()`: neither
  is a per-post decision, and every post in a batch is authorized again.
- **E4** Computed `require` paths: the fallback autoloader maps a class name to
  a file under the plugin directory (checked with `is_readable()`), and
  `Assets` requires `*.asset.php` only for the hard-coded `ENTRIES`.

### Verification (re-run 2026-09-27; first pass 2026-09-15)

- `composer lint` (WordPress, WordPress-Extra, WordPress-Docs,
  PHPCompatibilityWP): **0 errors, 0 warnings**.
- Grep suite over `includes/`, `admin/`, `src/`, the main file and
  `uninstall.php`:
  - `__return_true`, `dangerouslySetInnerHTML`, `intval(`,
    `$_(GET|POST|REQUEST)`, `unserialize(`, `eval(`: no matches.
  - `current_user_can(`: E1 only, plus two docblock mentions.
  - `$wpdb->query(`: E2 only.
  - Role names (`'editor'`, `'administrator'`, …) outside
    `Capabilities::role_map()`: none; the only `'author'` matches are the
    post-author field.
  - ABSPATH guard: present in all 29 files under `includes/` and `admin/` and
    in the main file; `uninstall.php` checks `WP_UNINSTALL_PLUGIN`.
- Test suites, all green: PHPUnit unit (104) and integration (199, including
  the 19.4 negative suite in `tests/php/integration/NegativeSuiteTest.php` and
  the route/schema contract in `REST/SchemaContractTest.php`), Jest (164) and
  Playwright. Coverage is recorded in DEVELOPMENT.md → Coverage.
- **Subscriber probe:** `tests/e2e/subscriber-probe.spec.js`, run over HTTP
  against a WordPress 7.1.2 site with a real login cookie and `wp_rest` nonce.
  Every body was also checked for the probed post titles and the author's
  login and email; none appeared. The draft is unreadable for a subscriber,
  the published post is readable. Measured:

  | Route | Method | Logged out | Subscriber, draft post | Subscriber, published post |
  |---|---|---|---|---|
  | `/posts/{id}/workflow` | GET | 401 `rest_forbidden` | 404 `sit_cwm_not_managed` | 403 `sit_cwm_forbidden` |
  | `/posts/{id}/workflow` | POST | 401 `rest_forbidden` | 404 `sit_cwm_not_managed` | 403 `sit_cwm_forbidden` |
  | `/posts/{id}/activity` | GET | 401 `rest_forbidden` | 404 `sit_cwm_not_managed` | 403 `sit_cwm_forbidden` |
  | `/posts/{id}/comments` | POST | 401 `rest_forbidden` | 404 `sit_cwm_not_managed` | 403 `sit_cwm_forbidden` |
  | `/posts` | GET | 401 `rest_forbidden` | 403 `sit_cwm_forbidden` | — |
  | `/posts/batch` | POST | 401 `rest_forbidden` | 403 `sit_cwm_forbidden` | — |
  | `/statuses` | GET | 401 `rest_forbidden` | 403 `sit_cwm_forbidden` | — |
  | `/users` | GET | 401 `rest_forbidden` | 403 `sit_cwm_forbidden` | — |

  A logged-in cookie sent without the nonce is treated as logged out
  (401 `rest_forbidden`), so a cross-site request cannot act as the user.
