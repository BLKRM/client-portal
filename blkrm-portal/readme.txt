=== BLKRM Client Portal ===
Contributors: blkrm
Tags: client portal, project management, file sharing, approvals
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 0.8.3
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Password-protected client workspace for Black Room Creative: projects, encrypted file exchange, approvals and requests.

== Description ==

A private, BLKRM-branded portal at /portal/ where clients sign in to follow their projects and exchange files securely.

* Client organizations with seat limits; BLKRM staff role (no admin rights needed)
* Co-branded login per client (/portal/login/client-name/)
* Chunked, resumable uploads up to 2 GB, encrypted at rest
* Signed, short-lived download links with access checks
* Projects Board (by stage) and Grid, with a Scope + Brief approval gate
* Project Timeline with phases, milestones and a today line
* File versions and an audit log
* Light and dark mode

Forked from WP Agency Hub by Seth Shoultes (GPL-2.0-or-later).

== Installation ==

1. Upload and activate.
2. Recommended: define BLKRM_PORTAL_ENCRYPTION_KEY in wp-config.php before uploading files (see README.md).
3. BLKRM Portal → Settings + Storage: run the storage check.
4. Add clients, people and projects.

== Changelog ==

= 0.8.3 =
* To-dos: a daily snapshot at the top (due today, open to-dos, past due, due in 2 days). For staff, each tile is a shortcut to that list.
* To-dos (staff): filter by assignee (anyone on the team, Assigned to clients, Unassigned) and by due date (past due, today, next 2 days, next 7 days, no date), and sort by due date, assignee or client. Sorting by assignee or client groups the list under headings with each person's open and past-due counts.
* To-dos due today or in the next 2 days show in dark yellow; past due stays red.
* Host system accounts (WordPress.com's "manage-system-user") no longer appear in the portal's team lists, assignee pickers, @mentions or emails. They still show in WP-admin → Users.
* Projects: a long project type now wraps on board cards instead of running off the edge.
* Project pages: the Overview / Timeline / To-dos / Files / Feedback / Messages / Activity navigation is now a row of rounded buttons that turn yellow on hover; the open one is filled in.

= 0.8.2 =
* Fix: team members and clients could lose portal access ("Your account doesn't have portal access yet") after the plugin was deleted and uploaded again, because deleting it removed the BLKRM Staff and Portal Client roles and they were never added back. The roles now repair themselves on the next page load, so affected people get their access back without being re-invited. Deleting the plugin no longer removes the roles (unless BLKRM_PORTAL_DELETE_DATA is on).

= 0.8.1 =
* Email settings: the "Email me about" bar is black, like Scope + Brief approvals.
* Portal emails now come from "BLKRM" instead of "WordPress", replies go to help@blkrm.com, and every email includes a plain-text version. These make them less likely to land in spam.
* Invite and "you've been added" emails ask people to mark the email "Not spam" if it landed there. After adding someone or resending an invite, the confirmation in WP-admin reminds you to tell them to check their spam or junk folder.

= 0.8.0 =
* Messages tab on every project: one conversation between the client's team and BLKRM. Enter sends, Shift+Enter adds a line. Type @ to mention someone on the project. Attach files (they upload the usual way, resumable and encrypted, and also appear in the project's Files under "Messages"). Delete your own messages (BLKRM can delete any); a deleted message's files stay in the project. The tab shows how many messages are new, with a "New messages" line where you left off, and refreshes on its own while it's open.
* Notification bell at the top of every page: approvals and proofs waiting or decided, new comments and replies on proofs, messages and @mentions, to-dos assigned to you, project requests, and files a client uploads. Click one to go straight there; opening a page also clears the notifications that point to it. Mark all read in one click.
* Email: unread notifications are emailed a few minutes after they happen, grouped into one BLKRM-branded email, and skipped if you've already seen them in the portal. Choose which kinds you get on the new Email settings page (the link under the bell, or click your initials). Project request emails are sent as before.
* Who hears about what: the client's team about approvals and proofs sent to them; the project lead (or all of BLKRM when there's no lead) about decisions, client comments and client uploads; everyone already in a comment thread about replies; everyone on the project about messages. You're never notified about your own actions, and nothing is sent while staff preview a client's view.

= 0.7.1 =
* Feedback tab on every project: lists the project's images and PDFs with their latest round (R1, R2…), its status and the number of open comments. Clients see the files that were sent for review or have comments.
* Review page (Open on the Feedback tab, or Comment in the file viewer): the proof on the left (an image, or every page of a PDF), comments on the right. Click anywhere on the proof to drop a numbered pin and write what should change; comments can also be general. Reply in a thread, resolve and reopen threads (BLKRM or whoever started the thread), delete your own comments. Click a pin to jump to its thread and back.
* Each version keeps its own comments; switch versions from the menu at the top.
* Proof rounds: staff send a version for review as the next round. The client approves it or requests changes; open pinned comments count as the change request, so a note is optional. Staff can record a decision on the client's behalf. The next round needs a new version, and every round stays in the history with who sent and decided it.
* Proofs waiting on the client show on Home (Awaiting your approval, calendar) with a link to the review page. Comments, rounds and decisions appear in the project activity.
* PDF pages are drawn by pdf.js 4.10 (Apache 2.0), bundled with the plugin and loaded only on the review page.

= 0.7.0 =
* Brand Library: each client has a shared shelf for logos, brand guidelines, fonts and photos, under Files. The client's team and BLKRM can both add to it, and it's linked from every project's Files tab. Staff pick a client on the Files page to see theirs.
* Folders: choose "Into folder" when uploading, or drop a whole folder and its structure is kept. Files are grouped by folder, with folder filters and a search box. Staff can rename files and move them between folders.
* File viewer: click any file to open it in the portal. Images, PDFs, video and audio show right there; other types (AI, PSD, INDD, TIFF, ZIP…) show a download button. Image files get a thumbnail in the list.
* Versions: the viewer lists every version with who uploaded it, when, and an optional "What changed?" note. View or download any version, upload a new version, and (staff) make an earlier version current again. The history is always kept.
* The Files page lists project files by project, next to the Brand Library.
* Staff activity shows file views, renames, moves and version restores.

= 0.6.1 =
* Download PDF on every project (top right) and on the Timeline tab. Choose Scope + Brief, Timeline, or Both. The PDF follows the BLKRM proposal style, set in Proxima Nova with the BLKRM mark: a dark project overview cover (client, project, short description, type, lead, start, stage, due), the scope of work and creative brief with their approval status, a Gantt timeline (done, current and upcoming stages, milestones, today and due lines), and a milestones + to-dos table with the next item highlighted.
* PDFs only show what the client can see (client-visible to-dos; the version sent for approval while one is waiting). Clients can only download their own projects. Downloads appear in the staff activity feed.
* Request form budget ranges: Not sure yet, Under $500, $500 – $2,500, $2,500 – $5,000, $5,000 – $10,000, $10,000+. Older requests keep the range they were sent with.

= 0.6.0 =
* Choose your view: BLKRM staff switch between "Client" and "BLKRM" at the top of every portal page. Client view shows exactly what that client sees, with a bar to switch clients or go back. Nothing is saved while in Client view, and it isn't recorded in the client's activity.
* New project and Edit project now open inside the portal (name, client, types, stage, lead, dates, scope of work, creative brief). WP-admin → Projects still works as a fallback; both save the same way and keep the Scope + Brief approval gate.
* Team screen (WP-admin → BLKRM Portal → Team): see the BLKRM team and the projects each person leads, invite someone with a "Create your password" email, resend invites, and remove someone (signs them out and clears them as lead on active projects). Only site admins can manage the team. Client logins can't be added to the team. Roles with their own permissions (such as Project Manager) come in a later version.

= 0.5.1 =
* Forgot password now works inside the portal: enter your email, get a link, choose a new password. No more WordPress login page (which showed a 404 on some hosts).
* "Contact your BLKRM Lead" link on the sign-in page (emails help@blkrm.com, subject "Client Portal Access").
* Invites: new people get a branded email with a 7-day "Create your password" link; people who already had a login get a "you've been added" email. Resend invite / Send password link on every person. A clear "successfully invited" banner, the new person highlighted, and an "Invite sent" tag until they set a password.
* Settings + Storage: "Send a test email" to check the site can send email.
* Every BLKRM admin screen has "Go to Portal" at the top and bottom. Links from the portal to WP-admin open in a new tab.
* Look: Scope + Brief approvals has a black header with a twinkle icon on Scope of work and Creative brief. Buttons are rounded to match BLKRM.com. Resources shelf renamed "For Clients".

= 0.5.0 =
* Requests: clients start a project with a 3-step form (the project, goals + deliverables, timing, budget + direction). It saves as a draft as they go and takes file attachments.
* Request queue for staff: the full brief and files; accept (edit the name, types, due date and scope first if needed), request changes (message required) or decline (reason required). Every message is emailed to the requester and kept in the request's history.
* Accepting creates the project in Discovery, moves the attached files into it and turns key dates into milestones. Clients see the status of each request and can update one when changes are asked for.
* Resources: a library of trainings, workshops, worksheets, templates and guides, as a file, a video (upload or YouTube / Vimeo) or a link. "Picked for you" (one client) and "For Clients" (everyone), kind filters and a NEW badge. Staff add, edit, publish and see how often each was opened.
* Database update 8 (requests, request history, resources; files can belong to a request or a resource). Runs automatically.

= 0.4.0 =
* Home: greeting with active projects, items awaiting you and what's due in the next 14 days.
* Calendar: month view of milestones, phase starts, approvals waiting and to-do due dates, colored by project. Click a day for its date box with Open project and View timeline. Staff can narrow Home to one client.
* Home side panels: Awaiting your approval, My to-dos (tick them off in place) and Recent activity across your projects.
* To-dos: staff add, edit, assign (BLKRM staff or someone on the client's team), date and delete to-dos, on the To-dos page or a project's To-dos tab.
* Visible to client: BLKRM to-dos are hidden from clients by default; switch one on to show it in the client's "BLKRM is on it" list (read-only). To-dos assigned to a client are always visible, and anyone on that client's team can tick them off.
* Hidden to-dos never appear in a client's calendar or activity feed. Project cards show an open to-do count.
* Database update 7 (to-dos). Runs automatically.

= 0.3.1 =
* Anyone on the client's team can approve the scope of work and the creative brief, not only the account owner. The history shows who approved.

= 0.3.0 =
* Projects: Board view (one column per stage) and Grid view (sortable); the choice is remembered per person. Filters for type, client, stage and lead.
* Staff drag cards between stages, or use Move to. Clients see the board read-only.
* Scope + Brief gate: a project moves to Design only after the client approves the scope of work and the creative brief. Approve / request changes, with full history.
* Project page tabs: Overview, Timeline, To-dos, Files, Feedback, Messages, Activity.
* Timeline: phase bars, milestone diamonds and a today line. Staff manage milestones and phase dates in the portal.
* Projects in WP Admin gain a Lead and a Scope of work field.
* Database update 6 (phase dates, approvals, scope of work). Runs automatically.

= 0.2.1 =
* Fix: uploads to Cloudflare R2 failed with "This part couldn't be saved". R2's upload IDs are longer than the database column allowed; the column is widened and the upload now stops with a clear error if the ID can't be saved.

= 0.2.0 =
* Cloudflare R2 storage: private bucket, keys in wp-config.php, files stay encrypted by the portal before they leave the site.
* Settings + Storage: Test R2 connection, choose where new uploads go, and Move files to R2 (verified copy, then the site copy is removed).
* Each file version remembers where it is stored, so site and R2 files work side by side.
* Storage check shows R2 status.

= 0.1.3 =
* Projects can have several types; new list (Brand + Strategy, Strategic Design, Digital, Digital Illustration + Art, Creative Development + Consulting).
* Download links last 24 hours by default (1, 24 or 48 in Settings).
* Resources tab added to the portal menu (content arrives in Phase 3).

= 0.1.2 =
* Storage check now detects folders inside wp-content as public (correct on WordPress.com, where WordPress core lives outside the site folder).
* Empty storage folders inside the public site are moved outside it automatically when the host allows.

= 0.1.1 =
* Site administrators always get portal access (fixes missing admin menu on some hosts).

= 0.1.0 =
* Phase 0 foundation: orgs + seats, staff role, encrypted chunked storage, signed downloads, app shell, login.
