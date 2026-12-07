# End-to-end smoke test

`e2e.php` drives a running WordPress site over HTTP (34 checks, or 68 with the Projects board checks):

- login and the generic error message
- project isolation between clients, and staff access
- chunked upload: out of order, checksum rejection, resume status, double-complete guard
- download: byte-exact full file, Range across a chunk boundary, suffix Range
- link binding: other user, signed out, tampered link
- new versions
- type checks (HTML-as-PDF, `.php`)
- cross-client upload, missing nonce
- logout, and the logout CSRF guard
- with a third project ID: the Projects board (client read-only, staff drag), the Scope + Brief
  gate (owner and team members can approve, other client gets 404, change requests need a note, staff
  on-behalf), milestones, phase dates and the Board/Grid preference

## Setup used for Phase 0

1. Install WordPress (any recent version; SQLite via the official `sqlite-database-integration` drop-in works).
2. Activate the plugin.
3. Seed the data:
   - org A with client user `maya` / `pass-maya` (org **owner**) and member `jordan` / `pass-jordan`
   - org B with client user `sam` / `pass-sam`
   - staff user `alex` / `pass-alex`
   - one project in each org, plus (for the board checks) a second org A project with a scope of
     work and a brief written, in Discovery or Scope + Brief
4. Set `post_max_size` to at least 9 MB (8 MB chunks plus overhead).

```bash
php tests/smoke/e2e.php http://127.0.0.1:8899 <project_in_org_A> <project_in_org_B> [<scope_project_in_org_A>]
```

Run it against staging, never production: it creates files and test sessions.

## Same tests against R2 storage

Any S3-compatible server works as a stand-in for Cloudflare R2. For 0.2.0 we used
`moto` with signature checking on (`INITIAL_NO_AUTH_ACTION_COUNT`), an IAM key,
and `BLKRM_PORTAL_R2_ENDPOINT` pointing at it. Then:

1. *Settings + Storage → Test R2 connection* (all five steps pass).
2. *Move files to R2*: every version moved, then re-downloaded byte-identical.
3. Switch new uploads to R2 and run `e2e.php` again: all checks pass.

## Email checks (0.5.1)

The forgot-password and invite checks read each outgoing email from a log
file. On the local test site, a must-use plugin records mail instead of
sending it (one JSON line per email: `to`, `subject`, `message`) and raises
the reset-request limit, which is 5 per 15 minutes per IP:

```php
add_filter( 'pre_wp_mail', function ( $r, $atts ) {
	file_put_contents( '/path/to/mail.log', json_encode( $atts ) . "\n", FILE_APPEND );
	return true;
}, 10, 2 );
add_filter( 'blkrm_portal_forgot_limit', function () { return 1000; } );
```

Then run with `BLKRM_MAIL_LOG=/path/to/mail.log`. Without it, those checks are skipped.

The Team screen is for site admins only. To run its admin checks, also set `BLKRM_ADMIN_USER` and `BLKRM_ADMIN_PASS` for a test administrator; without them, only the "staff are refused" checks run.
