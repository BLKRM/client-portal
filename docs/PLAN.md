# BLKRM Client Portal — Plan

A password-protected client hub for **Black Room Creative (BLKRM)**: project management + tracking,
asset management, feedback + revisions, and secure file exchange. It runs as a WordPress plugin
on blkrm.com, and the whole experience is BLKRM-branded: clients work *inside BLKRM's tool*.

_Last updated: 2026-12-10 · Status: Phases 0–2 done; Phase 3 built (0.5.0) + first feedback round (0.5.1: password reset, invites, admin ↔ portal links, look); 0.6.0 staff tools built (Choose your view, projects in the portal, Team; Team is admin-only); 0.6.1 PDF exports built; 0.7.0 Files built (Brand Library, folders, viewer, versions); 0.7.1 Feedback built (pinned comments, proof rounds); 0.8.0 Messages + notifications built (project messages, bell, email digest, email settings); R2 live on staging + production; next: PDF export feedback, then the rest of Phase 5 (2FA, session timeout, audit viewer, org export/delete, Elementor widget)_

---

## 1. Starting point and approach

**Base:** fork [`sethshoultes/wp-agency-hub`](https://github.com/sethshoultes/wp-agency-hub) (GPL-2.0+) into this repo
and rework it. Do not build directly on top of it as-is.

**Why fork instead of starting fresh**

- About half of that plugin is groundwork every portal needs, and it is written cleanly:
  - portal page addresses (rewrite routing)
  - the client role
  - a REST API with permission callbacks
  - checks that keep each client's data separate
  - database setup on activation
  - admin screens with nonce checks
  - email notifications
- It is small (~6k lines). After Phase 0 it is fully ours, and we won't track upstream updates.
- The GPL allows forking and modifying. We keep the license notice and credit.
- The weak parts get rebuilt regardless: data model, file storage and portal UI.

**Problems in the base plugin** (all fixed in Phase 0 except #6, which comes back in Phase 4, and #7's 2FA, which is Phase 5; the login lockout is already done)

| # | Problem | Fix |
|---|---|---|
| 1 | Download links hit the REST API without a nonce, so they fail with 401 | Signed, expiring download URLs served by a dedicated handler |
| 2 | Files sit at predictable public paths under `uploads/`. The only protection is `.htaccess`, which Nginx (incl. WordPress.com) ignores | Private storage layer (see §4) |
| 3 | No staff role: staff must be full WordPress administrators | `blkrm_staff` role with scoped capabilities |
| 4 | One login per client company | Client organizations with multiple users |
| 5 | Upload `version` field is always 1 | Real file versions with revision history |
| 6 | Approvals overwrite notes; admins can approve on a client's behalf without a record | Approval history table, recorded "on behalf of" flag |
| 7 | No login rate limiting or 2FA; "remember me" forced on | Lockout, optional 2FA, normal session handling |
| 8 | Requires `vendor/` from Composer, which isn't committed | Ship a built release zip; add a fallback PSR-4 autoloader |
| 9 | No tests | PHPUnit and REST integration tests for permissions + storage |

---

## 2. Environment

| Item | Value |
|---|---|
| Host | **WordPress.com, Business plan**: custom plugins allowed; Nginx-based hosting, so `.htaccess` has no effect |
| Site builder | Elementor (theme + marketing pages) |
| Storage | 200 GB plan allowance, ~473 MB used. Start self-hosted; move to Cloudflare R2 / S3 if needed |
| Scale | ~10 client orgs at launch, up to 4 users each, plus BLKRM staff |
| File sizes | 20 MB–1 GB typical (large-format print files) |
| Testing | Use a WordPress.com staging site for every release before production |

**Implications**

- **Portal shell.** The portal renders as its own full-screen app shell and bypasses the theme, so
  Elementor can't clash with it. A small shortcode and Elementor widget provide a "Client Login" button for marketing pages.
- **Interactive UI.** Board drag-and-drop, the calendar and the timeline are built with React, using
  WordPress's bundled `wp-element` and `@wordpress/scripts`, talking to the plugin's REST API.
- **Large files.** 1 GB uploads cannot go through a single PHP request. Uploads are **chunked and
  resumable** (~8 MB chunks), so each request stays under host limits.

---

## 3. Branding + experience

- **BLKRM everywhere.** Logo, palette, type and app chrome come from the BLKRM Design System, using its
  digital/web tokens. The UI should be clean, contemporary and square-cornered with the yellow accent used sparingly.
- **Light and dark mode.** A toggle sits in the top-right corner. Initial value follows the OS
  preference; the choice is remembered per user.
- **Client brand on login only.** Each client org gets its own login URL (`/portal/login/{client-slug}`)
  showing the client's logo beside BLKRM's ("Acme Co. × BLKRM"). If a client has no brand assets, the BLKRM
  login shows. The generic login is at `/portal`.
- **Workspace feel.** After login, the header shows a "{Client} workspace" label inside the BLKRM
  app. Staff get a client switcher.
- **Voice.** Follows the BLKRM content fundamentals: headlines in caps that end with a period, "+" in place of "and",
  plain-spoken copy, no emoji.

---

## 4. File storage + security (self-hosted first)

- **Storage interface.** Code talks to a `StorageAdapter` interface. `LocalPrivateAdapter` ships first;
  `R2Adapter` (Cloudflare R2, S3-compatible) is built **at the start of Phase 1** and needs no UI changes.
- **Why R2 moved up:** the staging spike showed WordPress.com keeps all writable storage inside the web
  root and serves files there (deny rules are ignored). Encryption and random names keep local files
  unreadable, but files should not sit on a public path long term. R2 keeps them in a private bucket:
  - Files stay encrypted on our side before they reach R2 (same format as local), so R2 never sees plaintext.
  - Uploads still go through the portal in 8 MB chunks, then out to R2 with multipart upload; downloads stream
    back through the permission-checked handler.
  - The R2 keys live in wp-config (`BLKRM_PORTAL_R2_*`), never in the database.
  - A one-time **migrate local → R2** tool in Settings + Storage, then local storage stays as the fallback.
  - R2 has no egress fees; at 200 GB it costs about $3/month.
- **Local storage rules**
  - Phase 0 spike: on WordPress.com staging, find a writable directory that is **not web-served**. If one exists, store files there.
  - Regardless of the spike result, files are stored under **random, unguessable names** (no original filename or project ID in the path).
  - **Encryption at rest:** libsodium `secretstream`, streamed in chunks so 1 GB files never load into memory.
    This keeps files safe even if a storage path were ever exposed.
- **Downloads.** Every download goes through a permission-checked handler and a **signed, expiring
  link** (default 24 hours, 48 available; bound to one signed-in user), streamed with range support for large files.
- **Uploads**
  - Chunked and resumable, with a client-side SHA-256 checksum verified after assembly.
  - Type checked by file contents, against an allow-list that adds print formats (PDF/X, AI, EPS, PSD, INDD/IDML, TIFF).
  - Per-org storage quota.
- **Audit log.** Every upload, download, view, delete and permission change is recorded.
- **Admin storage meter.** Shows usage against the 200 GB plan (or the R2 bucket), with a warning at 75%.
- **Backups.** Large files inflate site backups. Document how files are excluded or included, and
  revisit when moving to R2.

---

## 5. Roles + permissions

| Role | Can |
|---|---|
| **BLKRM Admin** (WP admin) | Everything, including settings, branding, storage and staff |
| **BLKRM Staff** (`blkrm_staff`) | Manage assigned or all orgs and projects; files, to-dos, approvals, requests |
| **Client Owner** | View org projects; manage org users (up to the seat limit); submit requests; approve |
| **Client Member** | View org projects; upload; comment; complete own to-dos; submit requests; approve (often the client's project lead) |

All data access is scoped by **organization**, checked in a single permission service used by every
REST route and portal page.

---

## 6. Features

### 6.1 Projects: Board view + Grid view
- **Toggle** between Board and Grid views; the choice is remembered per user.
- **Board** (Kanban) columns are the BLKRM process:
  1. **Discovery**
  2. **Scope + Brief**: define scope of work and draft the creative brief; *both require client approval
     before the project can move to Design* (enforced as an approval gate)
  3. **Design**
  4. **Proofing**
  5. **Production / Print**
  6. **Delivered**
- **Card contents:** client logo, project title, type, progress bar, next milestone,
  due date, open to-do count, and an approval-needed flag.
- **Permissions:** staff drag cards between columns; clients see the board read-only.
- **Grid:** sortable, filterable table (client, status, type, due date, progress, owner).

### 6.2 Project detail + timeline
- **Tabs:** Overview · Timeline · To-dos · Files · Feedback · Messages · Activity.
- **Timeline:** Gantt-style bars per phase (status columns) with milestone diamonds and a "today" line.

### 6.3 Home dashboard
- **Greeting + summary:** active projects, items awaiting the client, upcoming dates.
- **Calendar:** month view of milestones, phase dates and to-do due dates, color-coded by project.
  - Clicking a date opens a box listing that day's items, each with **Open project** and **View timeline**.
  - Clients see only their org's projects; staff see all, filterable by client.
- **Other panels:** "My to-dos" and a recent activity feed.

### 6.4 To-dos
- **Fields:** title, project, assignee (staff or client user), due date, status, notes.
- **Visible to client** toggle on staff to-dos, **off by default** so internal work never leaks. To-dos
  assigned to a client are always visible to that client.
- **Client view:** a "My to-dos" list, plus BLKRM to-dos marked visible (read-only), so they can see
  what we're working on.
- **Calendar:** due dates appear on the calendar.

### 6.5 Requests (new project intake)
- **Who can submit:** any client user.
- **Workflow:** *New → Reviewing → Changes requested ↺ → Accepted / Declined*. Clients see the status and
  every staff note on their requests.
- **Staff feedback before deciding.** From the queue, staff choose one of three:
  - **Accept:** can edit the brief first (project name, types, deliverables, dates) and add an optional note to the
    client explaining what changed. Creates the project: moves the attached files in and starts it in **Discovery**.
  - **Request changes:** a required message; status becomes *Changes requested*, and the client gets an
    **Update my request** button that reopens the form pre-filled. Resubmitting returns it to *Reviewing*.
  - **Decline:** a required reason, shown to the client.
  - Every note is emailed to the requester and kept in the request's history.

**Form (consolidated from 12 fields to 7 sections, 3 short steps):**

| Step | Field | Replaces | Required |
|---|---|---|---|
| 1. The Project | **Project title** | Title | Yes |
| | **Project type** (choose one or more; see list below) | Project type | Yes |
| | **Overview**: "What's the idea or problem, and what would you like BLKRM to do?" | Description + Project assignment | Yes |
| 2. Goals + Deliverables | **Goal + audience**: "What should people do after seeing this?" + optional "Who is it for?" | Goal / intended outcome + Target audience | Goal yes, audience optional |
| | **Deliverables + specs**: repeatable rows: *Deliverable · Size / format · Material · Qty* | Final deliverables + Specs + dimensions | At least 1 row |
| 3. Timing, Budget + Direction | **Timeline**: target date + optional milestone rows (*label · date*) | Target date (incl. milestones) | Target date yes |
| | **Budget**: range select: Not sure yet, Under $500, $500 – $2,500, $2,500 – $5,000, $5,000 – $10,000, $10,000+ | Budget | No |
| | **Creative direction + files**: style notes, links, and upload of references and working files (chunked uploads) | Creative direction + Reference + Working files | No |

**Project types (multi-select; "Not sure yet" only on its own):**

| Type | Covers |
|---|---|
| Brand + Strategy | Brand audit, refresh / rebrand, identity, messaging, guidelines |
| Strategic Design | Graphics, print, packaging, merch, textiles, signage, mockups |
| Digital | Web, UI \| UX, social, digital ads |
| Digital Illustration + Art | Commissioned art (digital or physical), murals, branded illustrations, iconography |
| Creative Development + Consulting | Art direction, creative / strategic workshops, campaign planning |
| Not sure yet | We help you scope it |

### 6.6 Files + assets
- **Organization:** project folders and an org-level **Brand Library** (logos, guidelines, fonts).
- **Versions:** v1, v2… under one file, with full history and restore.
- **Previews:** images, PDF and video; thumbnails generated for print PDFs/TIFFs where possible.
- **Uploads:** chunked and resumable with a progress UI; drag-and-drop folders.

### 6.6a Resources (nav item under Files)
- **Two shelves:**
  - **Picked for you:** resources shared with one client only (their brand guidelines, workshop recordings,
    checklists).
  - **Free for every client:** BLKRM value-add library (free trainings, recorded workshops, self-guided
    brand-audit worksheets, templates, guides).
- **Kinds + filter:** Training · Workshop · Worksheet · Template · Guide; a "New" badge for 14 days.
- **Formats:** an uploaded file (stored and served like any portal file), a video (uploaded or an embed link),
  or an external link.
- **Staff:** add / edit, set the audience (*All clients* or one client) and publish / unpublish.
- Opening or downloading a resource is recorded, so BLKRM can see what clients use.

### 6.7 Feedback, revisions + approvals
- **Pinned comments** on a point of an image or PDF page; threaded, resolvable.
- **Revision rounds** (R1, R2…), each tied to a file version.
- **Approvals:**
  - flow: Draft → In review → Approved / Changes requested
  - full history kept, with "on behalf of" recorded for staff
  - the **Scope + Brief gate** uses this flow.

### 6.8 Messages + notifications (0.8.0, built)
- Project message threads with @mentions and attachments.
- In-app notification bell, plus email (BLKRM-branded templates) with per-user preferences.
- Built as: one conversation per project; attachments are project files in a "Messages" folder; every audited event feeds a notifier that picks recipients (never the actor); unread notifications are emailed as a digest every 5 minutes (3-minute grace, so things already seen aren't emailed); per-category email choices on `/portal/settings/`. Request emails keep their own immediate email, so they are bell-only in the digest.

### 6.9 Security hardening
- Login rate limiting and lockout; optional TOTP 2FA (required for staff).
- Session timeout setting; "remember me" left to the user.
- Audit log viewer for admins; data export and delete per org (privacy).

---

## 7. Phases

| Phase | Scope | Outcome |
|---|---|---|
| **Mockup** ✅ approved | Clickable mockup of Login, Home (calendar + date box), Projects (Board/Grid), Project detail (Timeline), To-dos, Requests form, Files, Resources; light/dark | User edits and approves the look and flow before feature code |
| **0. Foundation** ✅ built | Fork; fix downloads; storage adapter + encryption + chunked uploads; staff role; orgs + multi-user; schema migrations; app shell + BLKRM theme + light/dark; WP.com staging spike | Secure base on WordPress.com |
| **1. R2 + Projects** ✅ built (0.2.0 + 0.3.0) | **First: R2 storage adapter + local → R2 migration.** Then Board/Grid toggle, 6-stage pipeline, project detail, milestones, Timeline. The Scope + Brief approval gate came forward from Phase 4 (the board needs it) | Day-to-day project tracking |
| **2. Home + To-dos** ✅ built (0.4.0) | Dashboard, calendar + date box, to-dos with visibility toggle, activity feed | At-a-glance view for both sides |
| **3. Requests + Resources** ✅ built (0.5.0) | 3-step intake form (multi-type), request queue with accept-with-edits / request changes / decline, accept → project; Resources library | Clients start projects themselves and get value between projects |
| **3a. Staff tools** (0.6.0, built) | Create + edit projects inside the portal (shared save code with WP-admin, which stays as a fallback); Team screen in WP-admin to invite BLKRM team members (site admins only; more roles later); "Choose your view: Client / BLKRM" read-only preview for staff | Staff run projects without leaving the portal |
| **3b. PDF exports** (0.6.1, done) | Download Scope + Brief, Timeline or both as a branded PDF in the proposal style: project overview cover, scope + brief with approval status, Gantt timeline, milestones + to-dos table. Proxima Nova embedded from the design system's OTFs | Clients share project docs with their stakeholders |
| **4a. Files** (0.7.0, built) | Folders, Brand Library, versions (notes, restore), in-portal previews for images / PDF / video / audio. Server-made thumbnails for print PDFs and TIFFs wait on the host's image tools (Imagick) | Clients and BLKRM share assets in one place |
| **4b. Feedback** (0.7.1, built) | Pinned comments on images and PDF pages (pdf.js), threads with replies + resolve, revision rounds (R1, R2… tied to file versions), proof approvals (same approvals table + history as the Scope + Brief gate). Later: timestamp comments on video (comment and proof notifications came in 0.8.0) | Full revision workflow |
| **5a. Messages + notifications** (0.8.0, built) | Project messages with @mentions and attachments; notification bell; email digest with per-category settings | Clients and BLKRM talk in the portal, and nobody misses an update |
| **5. Hardening + Polish** | 2FA, session timeout, audit viewer, org export/delete, Elementor widget | Production-ready |

Each phase ships to WordPress.com staging for review before production.

---

## 8. Phase 0 — what was built

Plugin: [`blkrm-portal/`](../blkrm-portal/) (see its README for install + settings).

- **Fork:** wp-agency-hub is imported unchanged in its own commit, then reworked. Upstream approvals/messages were
  removed for now; they return, rebuilt, in Phase 4 (feedback + approvals) on the new org/permission model.
- **Storage:** encrypted at rest (XChaCha20-Poly1305, per-file keys, 8 MB chunks sealed independently so uploads
  resume in any order and downloads support byte ranges). Files get random names in a private folder, outside the
  web root when the host allows it.
- **Uploads:** chunked + resumable with per-chunk SHA-256 and retries; type allow-list + content sniffing.
- **Downloads:** signed links (24 h default, 48 h option) bound to the signed-in user; Range support; attachment + nosniff.
- **People:** client organizations with seat limits, the `blkrm_staff` role, invites, one-click access removal
  (ends that person's sessions).
- **Shell:** standalone BLKRM app at `/portal/` (no theme/Elementor), light/dark, approved login design.
- **Hardening done early:** login lockout (5 tries / 15 min), nonce-protected logout, clients kept out of wp-admin,
  member adds can't demote editors/admins, audit log.
- **Tests:** 21 unit tests (crypto, storage, ranges, tokens, file types) + a 34-check end-to-end suite run against
  WordPress 7.1.4 with a real 20 MB upload/download. All passing.

## 9. Open items

- [x] Approve the mockup (layout, branding, light/dark treatment).
      Mockup v1 (private canvas): https://claude.ai/artifact/E7WuRPK1n29XEkKPgSHvS5
- [x] Confirm the Project type list (multi-select; see 6.5). Shipped in plugin 0.1.3.
- [x] Download links last 24 h by default, 48 h option (was 15 min). Shipped in plugin 0.1.3.
- [x] Budget ranges for the request form: Not sure yet · Under $500 · $500 – $2,500 · $2,500 – $5,000 · $5,000 – $10,000 · $10,000+ (0.6.1; older requests keep their original label).
- [x] Phase 0 spike result: **no**. WordPress.com storage is inside the web root and served. → R2 moved to the start of Phase 1.
- [x] Create the R2 buckets (`blkrm-portal-staging`, `blkrm-portal-production`, private, Eastern North America) and one bucket-scoped API token each; keys saved in Bitwarden.
- [x] R2 storage built (plugin 0.2.0): adapter, connection test, per-file backend, Move files to R2.
- [x] Projects built (plugin 0.3.0): Board / Grid, Scope + Brief gate, project tabs, Timeline, milestones, activity.
- [x] Review 0.3.0 on staging: set a Lead and a Scope of work on a test project, send scope + brief for approval, approve as a client user, drag the card to Design.
- [x] Decided: client **members** can approve scope / brief too, not only the owner (0.3.1).
- [x] Add the staging R2 keys to staging wp-config, test, switch, move; then production.
- [x] Client login URL: `/portal/login/{client-slug}` (keeps `/portal/projects` etc. free for app routes).
- [ ] Add the portal domain to the Adobe Fonts kit (`agr6dga`) so Proxima Nova loads.
- [x] Put `BLKRM_PORTAL_ENCRYPTION_KEY` in wp-config.php on production before the first upload.
- [ ] Later: staff roles with their own permissions. A **Project Manager** role can manage team accounts (today only site admins can), plus access by client.
