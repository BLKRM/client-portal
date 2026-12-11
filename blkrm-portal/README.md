# BLKRM Client Portal (WordPress plugin)

Password-protected client workspace for Black Room Creative. Forked from
[WP Agency Hub](https://github.com/sethshoultes/wp-agency-hub) (GPL-2.0-or-later)
and reworked. See [`../docs/PLAN.md`](../docs/PLAN.md) for the roadmap.

**Status: Phase 3 (Requests + Resources).** Secure storage (site disk or Cloudflare R2),
roles, client organizations, app shell, login, the Projects Board / Grid, project
Timeline, the Scope + Brief approval gate, the Home calendar, to-dos, project
requests and the Resources library are done. Proof feedback comes in Phase 4.

## What Phase 0 includes

| Area | What it does |
|---|---|
| **App shell** | `/portal/` renders as its own full-screen app: BLKRM sidebar, workspace header, light/dark toggle. It skips the theme entirely, so Elementor can't clash with it. |
| **Login** | `/portal/login/` (BLKRM) and `/portal/login/<client>/` (client logo × BLKRM). Lockout after 5 failed tries for 15 minutes. "Remember me" is the user's choice. |
| **Roles** | `blkrm_client` (portal only, blocked from wp-admin), `blkrm_staff` (manages clients/projects/files without being a WP admin), admin (plus settings). |
| **Client organizations** | Each client is an org with **seats** (default 4), an optional storage limit and an optional logo. Staff add or invite people; new accounts get a set-password email. |
| **Projects** | The six BLKRM stages: Discovery → Scope + Brief → Design → Proofing → Production / Print → Delivered. |
| **Board / Grid** (0.3.0) | *Projects* shows a Board (one column per stage) or a Grid (sortable table); each person's choice is remembered. Filter by type, client (staff), stage (grid) and lead. Cards show the client logo, type, progress, next milestone, due date and an **Approval** flag. Staff drag cards between columns (or use *Move to*, which works by keyboard and on phones); clients see the board read-only. |
| **Scope + Brief gate** (0.3.0) | A project can't move from Discovery or Scope + Brief to Design or later until the client has approved **both** the scope of work and the creative brief. Staff send each one for approval from the project's Overview; anyone on the client's team (owner or member) approves or requests changes (with a note), and the history shows who. Staff can record a decision on the client's behalf, which the history marks as such. Every send and decision is kept, with a copy of the text that was approved. Moving back is always allowed. A project *created* at a later stage (work already in progress) isn't gated. |
| **Project detail** (0.3.0) | Tabs: Overview (stage, approvals, coming up) · Timeline · To-dos · Files · Feedback · Messages · Activity. Feedback lists proofs (0.7.1); Messages is the project conversation (0.8.0). |
| **Home** (0.4.0) | Greeting and stats (active projects, awaiting you, due in 14 days). Month calendar of milestones, phase starts, approvals waiting and to-do due dates, colored by project; click a day for a date box with *Open project* / *View timeline*. Side panels: Awaiting your approval, My to-dos, Recent activity. Clients see only their projects; staff see everything and can filter by client. |
| **To-dos** (0.4.0) | Title, notes, project, assignee (BLKRM staff or someone on the client's team), due date, done. Staff manage them on the To-dos page and each project's To-dos tab. **Visible to client** is off by default for staff to-dos, so internal work never leaks (not in lists, the calendar or the activity feed); switched on, a to-do shows in the client's read-only "BLKRM is on it" list. To-dos assigned to a client are always visible and anyone on that team can tick them off. |
| **Requests** (0.5.0) | Anyone on a client's team starts a project with a 3-step form (the project · goals + deliverables · timing, budget + direction), saved as a draft as they go, with file attachments (same encrypted, resumable uploads). Staff see a queue (opening a New request marks it Reviewing) with the full brief and files, and can **accept** (optionally editing the name, types, due date and scope; creates the project in Discovery, moves the files into a "From the request" folder and turns key dates into milestones), **request changes** (message required; the client gets *Update my request* and resending sets it to Reviewing) or **decline** (reason required). Every message is emailed to the requester and kept in the request's history; new and updated requests email `blkrm_portal_request_notify` (default: the site admin email). |
| **Resources** (0.5.0) | Trainings, workshops, worksheets, templates and guides, each an uploaded file, a video (uploaded, or a YouTube / Vimeo link played in the portal) or an external link. Two shelves: *Picked for you* (shared with one client) and *For Clients* (every client). Kind filter chips, a NEW badge for 14 days. Staff add, edit, set the audience, publish / unpublish and see how often each was opened (every open is recorded). |
| **Sign-in help + invites** (0.5.1) | *Forgot password?* opens the portal's own reset page (`/portal/forgot/`), which emails a link to `/portal/reset/` (24 hours; the same answer whether or not the email has an account; 5 requests per 15 minutes per IP, `blkrm_portal_forgot_limit`). New people get a branded invite with a 7-day *Create your password* link; people who already had a login get a "you've been added" email. Staff can resend from the client's People list, which tags anyone who hasn't set a password yet. *Settings + Storage → Send a test email* checks the site can send mail. Admin screens have *Go to Portal*; portal links into WP-admin open a new tab. |
| **Staff tools** (0.6.0) | *Choose your view* (top bar, staff only): **Client** previews the portal exactly as a client sees it (`POST /me/view {org_id}`; `-1` = last client previewed, `0` = BLKRM view). Every other portal write is refused with `409 blkrm_preview` while previewing, nothing is audit-logged, and WP-admin always shows the staff view. **New project / Edit project** live at `/portal/project/new/` and `/portal/project/{id}/edit/`, saving through `POST /projects` and `POST /projects/{id}` (same `Projects::save_logged` as WP-admin). **WP-admin → Team** (site admins only, `blkrm_manage_settings`) invites, resends and removes BLKRM team members (`blkrm_staff` role). |
| **PDF exports** (0.6.1) | `/portal/project/{id}/pdf/?part=scope|timeline|both` returns a branded PDF (cover + Scope + Brief and/or Gantt + milestones/to-dos table) for anyone who can view the project. Built by `src/Pdf/` (a small, dependency-free PDF writer: embedded, subset Proxima Nova with kerning and searchable text; the BLKRM mark as vectors). |
| **Files** (0.7.0) | Brand Library per client (org files with no project), folders (typed, or kept from a dropped folder), search, thumbnails, an in-portal viewer for images / PDF / video / audio, version history with notes, new versions, and restore (staff). |
| **Feedback** (0.7.1) | `/portal/review/{file_id}/` (`?v=` for an older version): pinned comments on images and every PDF page (pdf.js, bundled in `assets/vendor/pdfjs/`), general comments, one-level replies, resolve / reopen, soft delete. Each version has its own comments. Proof rounds are rows in the approvals table (`kind = proof`, `file_id`, `version_id`, `round`); a round needs a version different from the one before. Changes requested on a proof may skip the note while pinned comments are open. |
| **Messages + notifications** (0.8.0) | One conversation per project (`messages` table, soft delete). @mentions are stored as user IDs and kept only when the person is on the project and named in the text. Attachments are uploaded with the normal API into the project's `Messages` folder, then linked by `files.message_id` when the message is sent (same project, same uploader, within a day, not already linked). Unread counts use a per-project last-read message ID in user meta. Every audited event fires `blkrm_portal_event`; `Data\Notifier` turns it into rows in `notifications` for the right people (never the actor, only people who can see the project). The bell reads them; a 5-minute cron (`blkrm_portal_notify_digest`) emails unread ones older than 3 minutes as one digest per person, honouring their email choices (`/portal/settings/`, user meta `blkrm_portal_email_prefs`). Notifications older than 90 days are pruned. |
| **Timeline** (0.3.0) | Gantt bars per stage with milestone diamonds and a "today" line; weekly ticks, monthly for long projects. Staff add, complete and remove milestones and edit phase dates. Moving a project forward fills in empty dates (the stage it leaves ends today, the next starts today). Progress = milestones done ÷ milestones, or the stage's place in the pipeline when there are none; Delivered = 100%. |
| **Activity** (0.3.0) | Per-project feed from the audit log: stage moves, approvals, milestones, uploads. Downloads show to staff only. |
| **Uploads** | Chunked (8 MB), resumable, SHA-256-checked per chunk, any order, retries with backoff. Files up to 2 GB by default. Extension allow-list for print formats; content sniffing blocks HTML/SVG/PHP/executables. |
| **Storage** | Every file is **encrypted at rest** (XChaCha20-Poly1305, per-file keys, chunked format allowing fast byte-range reads) and stored under a **random name** in a private folder, outside the web root when the host allows. |
| **Downloads** | Signed links (24 h by default; 1 / 24 / 48 h in Settings) bound to the signed-in user, streamed through a permission check, with Range support for large files. |
| **Versions** | Uploading again to the same file creates v2, v3… with history. |
| **Audit log** | Uploads, downloads, deletions and membership changes, viewable in Settings. |
| **Storage self-check** | *BLKRM Portal → Settings + Storage* checks the encryption key, storage location and limits. It also runs a test of whether the storage folder can be fetched from the web; run it on WordPress.com staging. |

## Install

1. Build the zip: `bin/build-zip.sh` creates `build/blkrm-portal-<version>.zip`.
2. In WordPress: *Plugins → Add New → Upload Plugin*, then activate it.
   (WordPress.com: Business plan or higher; try it on a staging site first.)
3. **Recommended:** add the encryption key to `wp-config.php` so a database leak
   alone can't decrypt files. Generate a key:
   ```bash
   php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
   ```
   then add:
   ```php
   define( 'BLKRM_PORTAL_ENCRYPTION_KEY', 'base64:...' );
   ```
   Do this **before uploading any files**, and keep a backup of the key. Without
   it, stored files cannot be decrypted. (If files were already uploaded with the
   database key, copy that exact value into the constant; changing it would lock
   those files.)
4. Optional: `define( 'BLKRM_PORTAL_STORAGE_DIR', '/path/outside/webroot' );`
5. Open *BLKRM Portal → Settings + Storage* and click **Run web-access test**.
6. **Recommended: Cloudflare R2.** Keeps files in a private bucket instead of the
   site's disk. See *Cloudflare R2* below.
7. *BLKRM Portal → Clients*: add a client, then add their people.
   *Projects*: add a project. Visit `/portal/`.

### Cloudflare R2

1. In Cloudflare, create a private bucket and an **Account API token** with
   *Object Read & Write* on that bucket only. Save the Access Key ID and Secret
   Access Key in your password manager (Cloudflare shows the secret once).
2. Add to `wp-config.php` (on WordPress.com, over SSH with `wp config set`; see
   below so keys never land in shell history):
   ```php
   define( 'BLKRM_PORTAL_R2_ACCOUNT_ID', '<cloudflare account id>' );
   define( 'BLKRM_PORTAL_R2_BUCKET', '<bucket>' );
   define( 'BLKRM_PORTAL_R2_ACCESS_KEY_ID', '<access key id>' );
   define( 'BLKRM_PORTAL_R2_SECRET_ACCESS_KEY', '<secret access key>' );
   ```
   ```bash
   read -rsp "Secret: " V && wp config set BLKRM_PORTAL_R2_SECRET_ACCESS_KEY "$V" --type=constant --quiet; unset V; echo
   ```
3. *Settings + Storage → Test R2 connection*. It writes, reads back, deletes a
   test file, checks multipart uploads, and confirms the bucket refuses requests
   without valid keys.
4. Switch **New uploads go to → Cloudflare R2**.
5. Click **Move files to R2** to copy older files across (verified, then the
   site copy is removed).

R2 holds the same encrypted bytes as local storage: the encryption key never
leaves the site, so R2 (and anyone with the R2 keys alone) can't read files.
Each file version remembers where it lives, so local and R2 files work side by side.

### Fonts
The portal loads Proxima Nova from the BLKRM Adobe Fonts kit (`agr6dga`). Make sure the
site's domain is listed in that kit's settings. Until it is, the portal falls back to the system UI font.

PDF exports embed their own copy of Proxima Nova (Light, Regular, Bold, Extrabold), subset to Latin
characters, in `pdf-assets/font-*.php`, plus the condensed mark in `pdf-assets/logo.php`. The files are PHP
so the web server never serves them as downloadable fonts. To rebuild them from the design-system OTFs
(needs `pip install fonttools`):

```bash
python3 bin/build-pdf-assets.py <folder with ProximaNova-*.otf> <blkrm-condensed-mark.svg>
```

## Settings and filters

| Constant / filter | Default | Purpose |
|---|---|---|
| `BLKRM_PORTAL_ENCRYPTION_KEY` | (DB option) | Master key (`base64:` + 32 bytes) |
| `BLKRM_PORTAL_STORAGE_DIR` | auto | Private storage folder |
| `BLKRM_PORTAL_R2_ACCOUNT_ID` | — | Cloudflare account ID |
| `BLKRM_PORTAL_R2_BUCKET` | — | R2 bucket name |
| `BLKRM_PORTAL_R2_ACCESS_KEY_ID` | — | R2 API token access key ID |
| `BLKRM_PORTAL_R2_SECRET_ACCESS_KEY` | — | R2 API token secret |
| `BLKRM_PORTAL_R2_ENDPOINT` | `https://<account>.r2.cloudflarestorage.com` | Override (EU jurisdiction, testing) |
| `BLKRM_PORTAL_DELETE_DATA` | false | When `true`, uninstall deletes tables and local files (never R2) |
| `blkrm_portal_max_upload_bytes` | 2 GB | Largest file |
| `blkrm_portal_chunk_bytes` | 8 MB | Upload chunk size (auto-reduced to fit `post_max_size`) |
| `blkrm_portal_download_ttl` | Settings (24 h) | Download link lifetime in seconds |
| `blkrm_portal_allowed_file_types` | see `FileTypes` | Extension → MIME allow-list |
| `blkrm_portal_storage_adapter` | per file | Force one adapter for all files (tests) |
| `blkrm_portal_font_css` | Adobe kit URL | Font stylesheet ('' to disable) |
| `BLKRM_PORTAL_MAIL_FROM` | WordPress default | Sender address for portal emails (use an address on the site's own domain) |
| `blkrm_portal_mail_from_name` | `BLKRM` | Sender name for portal emails |
| `blkrm_portal_mail_reply_to` | `help@blkrm.com` | Where replies to portal emails go |
| `blkrm_portal_is_system_user` | `true` for `manage-system-user…` logins | Hide a service account from portal team lists (`$hidden, $user`) |
| `blkrm_portal_request_notify` | admin email | Who is emailed about new and updated requests |
| `blkrm_portal_forgot_limit` | 5 | Reset-link requests allowed per IP per 15 minutes |
| `blkrm_portal_event` (action) | — | Fired for every audited event (`$action, $context`); notifications listen here |
| `blkrm_portal_pdf_footer` | `HELLO@BLKRM.COM  \|  713-204-4334  \|  BLKRM.COM` | Contact line at the foot of PDF pages |

## REST API (`/wp-json/blkrm/v1/`)

Cookie auth plus the `wp_rest` nonce. Every route re-checks access to the specific project or file.

- `POST /uploads` · `GET /uploads/<id>` · `PUT /uploads/<id>/chunks/<n>` · `POST /uploads/<id>/complete` · `DELETE /uploads/<id>`
- `GET /projects/<id>/files` · `GET /orgs/<id>/library` (Brand Library) · `GET /files/<id>` (with versions) · `GET /files/<id>/versions`
- `POST /files/<id>/download-link` (`version_id`, `inline`: a viewer link for images, PDF, video and audio, served `inline`; everything else, SVG included, stays a download)
- `POST /files/<id>` (`name`, `folder`; staff) · `POST /files/<id>/restore` (`version_id`; staff) · `DELETE /files/<id>` (staff)
- `GET /files/<id>/comments?version_id=` · `POST /files/<id>/comments` (`version_id`, `body`, `page`, `x`, `y` as % of the page, `parent_id`) · `POST /comments/<id>` (`resolved`; staff or the thread's author) · `DELETE /comments/<id>` (staff or the author)
- `POST /files/<id>/proofs` (`version_id`; staff: send as the next round). Decide with `POST /approvals/<id>`.
- `POST /projects/<id>/stage` (`stage`; staff; 409 `blkrm_gate` with `data.missing` when the gate is closed)
- `POST /projects/<id>/milestones` · `POST /milestones/<id>` (`name`, `due_date`, `status`) · `DELETE /milestones/<id>` (staff)
- `POST /projects/<id>/phases` (`phases: {stage: {start, end}}`; staff)
- `POST /projects/<id>/approvals` (`kind`: `scope`|`brief`; staff) · `POST /approvals/<id>` (`decision`: `approved`|`changes_requested`, `note`; anyone on the client's team, or staff on behalf)
- `POST /requests` · `POST /requests/<id>` (form fields; client, while Draft or Changes requested) · `POST /requests/<id>/submit` (400 `blkrm_request_missing` with `data.missing`) · `DELETE /requests/<id>` (drafts) · `DELETE /requests/<id>/files/<file_id>`
- `POST /requests/<id>/decide` (`action`: `accept`|`changes`|`decline`, `message`; accept also takes `name`, `types`, `due_date`, `scope`; staff)
- `POST /resources` · `POST /resources/<id>` · `DELETE /resources/<id>` (`kind`, `title`, `description`, `format`, `url`, `meta`, `org_id` (0 = every client), `published`; staff)
- `POST /uploads` takes one target: `project_id`, `library_org_id` (that client's Brand Library: their team or staff), `request_id` (client, while the request is editable) or `resource_id` (staff); plus `folder` (cleaned to at most 4 levels) and `file_id` for a new version
- `POST /me/preferences` (`theme`, `projects_view`: `board`|`grid`)
- `GET /projects/<id>/messages?before_id=` (newest 50, oldest first, with `people` who can be mentioned; marks read) · `POST /projects/<id>/messages` (`body`, `mentions[]`, `file_ids[]`) · `DELETE /messages/<id>` (the author or staff)
- `GET /notifications?before_id=` (newest 20 + `unread`) · `POST /notifications/<id>/read` · `POST /notifications/read` (all)
- `GET /me/notifications` · `POST /me/notifications` (`{category: bool}` for `mentions`, `messages`, `approvals`, `comments`, `todos`, `files`, `requests`)

## Development

```bash
composer install
vendor/bin/phpunit
```

`vendor/bin/phpunit` runs the unit tests: crypto, storage, ranges, tokens, file types, R2 signing,
the Scope + Brief gate, progress, the Timeline layout, the PDF writer (fonts, wrapping, text blocks),
feedback threads, and message + notification helpers (mentions, email choices).
`tests/smoke/` holds the end-to-end test against a real WordPress site; see its README.

Code layout: `src/` (namespaced `BLKRM\Portal\`, PSR-4, no Composer needed at
runtime), `templates/` (portal + login), `assets/` (CSS/JS, no build step).
