<?php
/**
 * End-to-end smoke test against a running WordPress site with the plugin
 * active and seeded (see tests/smoke/README.md). Exercises the real HTTP
 * surface: login, chunked + resumed upload, downloads with Range, and
 * isolation between client organizations.
 *
 * Usage: php tests/smoke/e2e.php http://127.0.0.1:8899 <project_id_org_a> <project_id_org_b> [<scope_project_org_a>]
 *
 * The optional third project (org A, with a scope of work and a brief
 * written) runs the Projects board checks: stage moves, the Scope + Brief
 * approval gate, milestones, phase dates and the Board/Grid preference.
 *
 * @package BLKRM\Portal
 */

$base   = rtrim( $argv[1] ?? 'http://127.0.0.1:8899', '/' );
$p_mine = (int) ( $argv[2] ?? 1 );
$p_other = (int) ( $argv[3] ?? 2 );
$p_scope = (int) ( $argv[4] ?? 0 );
$fails  = 0;
$tmp    = sys_get_temp_dir() . '/blkrm-e2e-' . getmypid();
@mkdir( $tmp );

function check( $cond, $label ) {
	global $fails;
	echo ( $cond ? "  PASS  " : "  FAIL  " ) . $label . "\n";
	if ( ! $cond ) {
		$fails++;
	}
}

function http( $jar, $method, $url, $body = null, array $headers = array(), $follow = false ) {
	$ch = curl_init( $url );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_HEADER         => true,
			CURLOPT_COOKIEJAR      => $jar,
			CURLOPT_COOKIEFILE     => $jar,
			CURLOPT_FOLLOWLOCATION => $follow,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 120,
		)
	);
	if ( null !== $body ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $body );
	}
	$raw  = curl_exec( $ch );
	$code = curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$hlen = curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	curl_close( $ch );
	return array( 'code' => $code, 'headers' => substr( $raw, 0, $hlen ), 'body' => substr( $raw, $hlen ) );
}

function login( $base, $user, $pass, $jar_name = null ) {
	global $tmp;
	$jar  = $tmp . '/' . ( $jar_name ? $jar_name : $user ) . '.cookies';
	$page = http( $jar, 'GET', "$base/portal/login/" );
	preg_match( '/name="_blkrm_login" value="([^"]+)"/', $page['body'], $m );
	$r = http( $jar, 'POST', "$base/portal/login/", http_build_query( array( 'log' => $user, 'pwd' => $pass, '_blkrm_login' => $m[1] ?? '' ) ) );
	return array( $jar, $r );
}

function rest_nonce( $base, $jar, $project ) {
	$page = http( $jar, 'GET', "$base/portal/project/$project/" );
	preg_match( '/"nonce":"([a-f0-9]+)"/', $page['body'], $m );
	return array( $m[1] ?? '', $page );
}

function api( $base, $jar, $nonce, $method, $path, $body = null, $extra = array() ) {
	$headers = array_merge( array( 'X-WP-Nonce: ' . $nonce ), $extra );
	if ( is_array( $body ) ) {
		$body      = json_encode( $body );
		$headers[] = 'Content-Type: application/json';
	}
	$r         = http( $jar, $method, "$base/wp-json/blkrm/v1/$path", $body, $headers );
	$r['json'] = json_decode( $r['body'], true );
	return $r;
}

echo "== Login\n";
list( $maya, $r ) = login( $base, 'maya', 'pass-maya' );
check( 302 === $r['code'] && false !== strpos( $r['headers'], '/portal/' ), 'client signs in and is redirected to the portal' );
list( $bad, $r ) = login( $base, 'maya', 'wrong', 'maya-wrong' );
check( 200 === $r['code'] && false !== strpos( $r['body'], 'isn&#039;t right' ), 'wrong password shows a generic error' );
list( $sam ) = login( $base, 'sam', 'pass-sam' );
list( $alex ) = login( $base, 'alex', 'pass-alex' );

echo "== Pages + isolation\n";
list( $nonce, $page ) = rest_nonce( $base, $maya, $p_mine );
check( 200 === $page['code'] && false !== stripos( $page['body'], 'Patient Welcome Kit' ), 'client sees own project' );
check( false === strpos( $page['body'], 'wp-content/themes' ), 'portal page loads no theme assets' );
$other = http( $maya, 'GET', "$base/portal/project/$p_other/" );
check( 404 === $other['code'], 'client gets 404 for another client\'s project' );
$staff_page = http( $alex, 'GET', "$base/portal/project/$p_other/" );
check( 200 === $staff_page['code'], 'staff can open any project' );

echo "== Chunked upload (out of order + resume)\n";
$size  = 20 * 1024 * 1024 + 12345;
$data  = "%PDF-1.7\n" . random_bytes( $size - 9 );
$start = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'Welcome Kit PRINT.pdf', 'size' => $size ) );
check( 201 === $start['code'], 'upload session starts' );
$id    = $start['json']['upload_id'];
$cs    = $start['json']['chunk_size'];
$total = $start['json']['total_chunks'];
check( $total === (int) ceil( $size / $cs ), "server picked $total chunks of " . round( $cs / 1048576, 1 ) . ' MB' );

$send = function ( $i, $hash = null ) use ( $base, $maya, $nonce, $id, $cs, $data ) {
	$chunk = substr( $data, $i * $cs, $cs );
	return api( $base, $maya, $nonce, 'PUT', "uploads/$id/chunks/$i", $chunk, array( 'Content-Type: application/octet-stream', 'X-Chunk-SHA256: ' . ( $hash ?? hash( 'sha256', $chunk ) ) ) );
};
$r = $send( $total - 1 );
check( 200 === $r['code'], 'last chunk accepted first (any order)' );
$r = $send( 0, str_repeat( '0', 64 ) );
check( 400 === $r['code'] && 'blkrm_chunk_checksum' === $r['json']['code'], 'corrupted chunk (bad checksum) rejected' );
$r = $send( 0 );
check( 200 === $r['code'], 'chunk 0 accepted' );
$early = api( $base, $maya, $nonce, 'POST', "uploads/$id/complete", array() );
check( 409 === $early['code'], 'complete refused while chunks are missing' );
$status = api( $base, $maya, $nonce, 'GET', "uploads/$id" );
check( isset( $status['json']['received'] ) && count( $status['json']['received'] ) === 2, 'status reports received chunks (resume point)' );
$sam_nonce = rest_nonce( $base, $sam, $p_other )[0];
$hijack    = api( $base, $sam, $sam_nonce, 'GET', "uploads/$id" );
check( 404 === $hijack['code'], 'another user cannot see this upload session' );
for ( $i = 1; $i < $total - 1; $i++ ) {
	$send( $i );
}
$done = api( $base, $maya, $nonce, 'POST', "uploads/$id/complete", array() );
check( 200 === $done['code'] && 1 === $done['json']['version'], 'upload completes as v1' );
$file_id = $done['json']['file_id'];
$again   = api( $base, $maya, $nonce, 'POST', "uploads/$id/complete", array() );
check( 409 === $again['code'], 'double complete is refused' );

echo "== Downloads\n";
$link = api( $base, $maya, $nonce, 'POST', "files/$file_id/download-link", array() );
check( 200 === $link['code'] && false !== strpos( $link['json']['url'], '/portal/download/' ), 'signed link issued' );
$url  = $link['json']['url'];
$full = http( $maya, 'GET', $url );
check( 200 === $full['code'] && hash( 'sha256', $full['body'] ) === hash( 'sha256', $data ), 'full download matches original byte-for-byte (' . strlen( $full['body'] ) . ' bytes)' );
check( false !== stripos( $full['headers'], 'Content-Disposition: attachment' ) && false !== stripos( $full['headers'], 'nosniff' ), 'served as attachment with nosniff' );
$from  = 8 * 1024 * 1024 - 100;
$range = http( $maya, 'GET', $url, null, array( 'Range: bytes=' . $from . '-' . ( $from + 299 ) ) );
check( 206 === $range['code'] && substr( $data, $from, 300 ) === $range['body'], 'Range request across a chunk boundary returns exact bytes' );
$tail = http( $maya, 'GET', $url, null, array( 'Range: bytes=-500' ) );
check( 206 === $tail['code'] && substr( $data, -500 ) === $tail['body'], 'suffix Range returns the last bytes' );
$stolen = http( $sam, 'GET', $url );
check( 403 === $stolen['code'], 'a link used by a different signed-in user is refused' );
$anon = http( "$tmp/anon.cookies", 'GET', $url );
check( 403 === $anon['code'], 'a link opened without signing in is refused' );
$tampered = http( $maya, 'GET', preg_replace( '/\.([A-Za-z0-9_-]{4})/', '.AAAA', $url, 1 ) );
check( 403 === $tampered['code'], 'a tampered link is refused' );
$sam_link = api( $base, $sam, $sam_nonce, 'POST', "files/$file_id/download-link", array() );
check( 404 === $sam_link['code'], 'another client cannot get a link to this file' );
$staff_nonce = rest_nonce( $base, $alex, $p_mine )[0];
$staff_link  = api( $base, $alex, $staff_nonce, 'POST', "files/$file_id/download-link", array() );
check( 200 === $staff_link['code'], 'staff can get a link' );

echo "== New version + type checks\n";
$small = "%PDF-1.4\nsecond version";
$v2    = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'Welcome Kit PRINT.pdf', 'size' => strlen( $small ), 'file_id' => $file_id ) );
api( $base, $maya, $nonce, 'PUT', 'uploads/' . $v2['json']['upload_id'] . '/chunks/0', $small, array( 'Content-Type: application/octet-stream' ) );
$v2d = api( $base, $maya, $nonce, 'POST', 'uploads/' . $v2['json']['upload_id'] . '/complete', array() );
check( 200 === $v2d['code'] && 2 === $v2d['json']['version'] && $file_id === $v2d['json']['file_id'], 'second upload to the same file becomes v2' );
$vers = api( $base, $maya, $nonce, 'GET', "files/$file_id/versions" );
check( 2 === count( $vers['json'] ?? array() ), 'version history lists v1 + v2' );

$evil = '<html><script>alert(1)</script></html>';
$e    = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'invoice.pdf', 'size' => strlen( $evil ) ) );
$er   = api( $base, $maya, $nonce, 'PUT', 'uploads/' . $e['json']['upload_id'] . '/chunks/0', $evil, array( 'Content-Type: application/octet-stream' ) );
check( 400 === $er['code'], 'HTML disguised as .pdf is rejected on content' );
$php = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'shell.php', 'size' => 10 ) );
check( 400 === $php['code'], '.php upload refused by name' );
$cross = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_other, 'name' => 'x.pdf', 'size' => 10 ) );
check( 403 === $cross['code'], 'client cannot upload into another client\'s project' );
$nononce = api( $base, $maya, 'bad', 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'x.pdf', 'size' => 10 ) );
check( in_array( $nononce['code'], array( 401, 403 ), true ), 'REST calls without a valid nonce are refused' );

if ( $p_scope ) {
	echo "== Projects board + Scope/Brief gate\n";
	list( $jordan ) = login( $base, 'jordan', 'pass-jordan' );
	list( $anonce ) = rest_nonce( $base, $alex, $p_scope );
	list( $snonce ) = rest_nonce( $base, $sam, $p_other );
	list( $jnonce ) = rest_nonce( $base, $jordan, $p_scope );

	$board = http( $maya, 'GET', "$base/portal/projects/" );
	check( 200 === $board['code'] && false !== strpos( $board['body'], 'data-blkrm-board' ), 'client sees the Projects board' );
	check( false !== strpos( $board['body'], "/portal/project/$p_mine/" ) && false === strpos( $board['body'], "/portal/project/$p_other/" ), 'board shows only the client\'s own projects' );
	check( false === strpos( $board['body'], 'draggable="true"' ) && false === strpos( $board['body'], 'data-blkrm-move' ), 'client board is read-only (no drag, no Move to)' );
	$sboard = http( $alex, 'GET', "$base/portal/projects/" );
	check( false !== strpos( $sboard['body'], 'draggable="true"' ) && false !== strpos( $sboard['body'], "/portal/project/$p_other/" ), 'staff board shows every client and can drag' );

	// Start from Scope + Brief with both sent (again) for approval.
	api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'scope' ) );
	$rq1 = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/approvals", array( 'kind' => 'scope' ) );
	$rq2 = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/approvals", array( 'kind' => 'brief' ) );
	check( in_array( $rq1['code'], array( 201, 409 ), true ) && in_array( $rq2['code'], array( 201, 409 ), true ), 'staff sends the scope and brief for approval' );
	$dup = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/approvals", array( 'kind' => 'scope' ) );
	check( 409 === $dup['code'], 'cannot send the same thing twice while it is waiting' );

	$cmove = api( $base, $maya, $nonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'design' ) );
	check( 403 === $cmove['code'], 'client cannot move a project' );
	$gate = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'design' ) );
	check( 409 === $gate['code'] && 'blkrm_gate' === ( $gate['json']['code'] ?? '' ), 'gate: no move to Design before both approvals' );
	$skip = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'delivered' ) );
	check( 409 === $skip['code'], 'gate: no skipping ahead either' );

	$ppage = http( $maya, 'GET', "$base/portal/project/$p_scope/" );
	preg_match_all( '/data-blkrm-decide="(\d+)"/', $ppage['body'], $m );
	$ids = $m[1];
	check( 2 === count( $ids ) && false !== strpos( $ppage['body'], 'class="banner"' ), 'client sees the approval banner and two approve forms' );
	$scope_id = (int) ( $ids[0] ?? 0 );
	$brief_id = (int) ( $ids[1] ?? 0 );
	$jpage = http( $jordan, 'GET', "$base/portal/project/$p_scope/" );
	check( false !== strpos( $jpage['body'], 'data-blkrm-decide' ), 'team member (not owner) sees approve buttons too' );
	$sdec = api( $base, $sam, $snonce, 'POST', "approvals/$scope_id", array( 'decision' => 'approved' ) );
	check( 404 === $sdec['code'], 'another client cannot approve (404)' );
	$nonote = api( $base, $maya, $nonce, 'POST', "approvals/$brief_id", array( 'decision' => 'changes_requested' ) );
	check( 400 === $nonote['code'], 'requesting changes needs a note' );

	$ok1 = api( $base, $jordan, $jnonce, 'POST', "approvals/$scope_id", array( 'decision' => 'approved' ) );
	check( 200 === $ok1['code'], 'team member (not owner) approves the scope' );
	$again = api( $base, $maya, $nonce, 'POST', "approvals/$scope_id", array( 'decision' => 'approved' ) );
	check( 409 === $again['code'], 'a decided approval cannot be decided again' );
	$half = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'design' ) );
	check( 409 === $half['code'] && array( 'brief' ) === ( $half['json']['data']['missing'] ?? null ), 'gate still closed with only the scope approved' );
	$chg = api( $base, $maya, $nonce, 'POST', "approvals/$brief_id", array( 'decision' => 'changes_requested', 'note' => 'Add the spring launch date.' ) );
	check( 200 === $chg['code'], 'owner requests changes to the brief' );
	$rq3 = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/approvals", array( 'kind' => 'brief' ) );
	check( 201 === $rq3['code'], 'staff sends the revised brief' );
	$ok2 = api( $base, $alex, $anonce, 'POST', 'approvals/' . (int) ( $rq3['json']['id'] ?? 0 ), array( 'decision' => 'approved' ) );
	check( 200 === $ok2['code'], 'staff records the brief approval on the client\'s behalf' );
	$go = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'design' ) );
	check( 200 === $go['code'] && 'design' === ( $go['json']['stage'] ?? '' ), 'gate opens once both are approved' );
	$act = http( $maya, 'GET', "$base/portal/project/$p_scope/" );
	check( false !== strpos( $act['body'], 'on the client’s behalf' ) && false !== strpos( $act['body'], 'moved the project to Design' ), 'history shows "on behalf" and the stage move' );
	$back = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/stage", array( 'stage' => 'scope' ) );
	check( 200 === $back['code'], 'moving back is always allowed' );

	echo "== Milestones + phase dates\n";
	$cms = api( $base, $maya, $nonce, 'POST', "projects/$p_scope/milestones", array( 'name' => 'x' ) );
	check( 403 === $cms['code'], 'client cannot add milestones' );
	$noname = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/milestones", array( 'name' => ' ' ) );
	check( 400 === $noname['code'], 'milestone needs a name' );
	$ms = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/milestones", array( 'name' => 'E2E check-in', 'due_date' => '2027-01-08' ) );
	check( 201 === $ms['code'] && '2027-01-08' === ( $ms['json']['due_date'] ?? '' ), 'staff adds a milestone' );
	$msid = (int) ( $ms['json']['id'] ?? 0 );
	$msd = api( $base, $alex, $anonce, 'POST', "milestones/$msid", array( 'status' => 'done' ) );
	check( 200 === $msd['code'] && 'done' === ( $msd['json']['status'] ?? '' ), 'staff marks it done' );
	$tlp = http( $maya, 'GET', "$base/portal/project/$p_scope/" );
	check( false !== strpos( $tlp['body'], 'E2E check-in' ) && false !== strpos( $tlp['body'], 'class="gantt"' ), 'client sees it on the Timeline' );
	$msx = api( $base, $alex, $anonce, 'DELETE', "milestones/$msid" );
	check( 200 === $msx['code'], 'staff removes it' );
	$badph = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/phases", array( 'phases' => array( 'design' => array( 'start' => '2027-02-01', 'end' => '2027-01-01' ) ) ) );
	check( 400 === $badph['code'], 'phase ending before it starts is refused' );
	$ph = api( $base, $alex, $anonce, 'POST', "projects/$p_scope/phases", array( 'phases' => array( 'design' => array( 'start' => '2026-12-14', 'end' => '2027-01-22' ) ) ) );
	check( 200 === $ph['code'] && '2027-01-22' === ( $ph['json']['phases']['design']['end'] ?? '' ), 'staff saves phase dates' );
	$cph = api( $base, $maya, $nonce, 'POST', "projects/$p_scope/phases", array( 'phases' => array() ) );
	check( 403 === $cph['code'], 'client cannot change phase dates' );

	echo "== Board / Grid preference\n";
	api( $base, $maya, $nonce, 'POST', 'me/preferences', array( 'projects_view' => 'grid' ) );
	$g = http( $maya, 'GET', "$base/portal/projects/" );
	check( false !== strpos( $g['body'], 'data-blkrm-grid>' ) && false !== strpos( $g['body'], 'data-blkrm-board hidden' ), 'Grid choice is remembered' );
	api( $base, $maya, $nonce, 'POST', 'me/preferences', array( 'projects_view' => 'board' ) );
	$b = http( $maya, 'GET', "$base/portal/projects/" );
	check( false !== strpos( $b['body'], 'data-blkrm-board>' ), 'back to Board' );
}

echo "== To-dos (visibility, permissions) + Home\n";
list( $tnonce, $tpage ) = rest_nonce( $base, $alex, $p_mine );
list( $snonce2 ) = rest_nonce( $base, $sam, $p_other );
preg_match( '/<option value="(\d+)" data-kind="client"[^>]*>Maya/', $tpage['body'], $m );
$maya_id = (int) ( $m[1] ?? 0 );
preg_match( '/<option value="(\d+)" data-kind="staff"[^>]*>Alex/', $tpage['body'], $m );
$alex_id = (int) ( $m[1] ?? 0 );
check( $maya_id && $alex_id, 'staff project tab offers staff and the client team as assignees' );
$sam_page = http( $alex, 'GET', "$base/portal/project/$p_other/" );
preg_match( '/<option value="(\d+)" data-kind="client"[^>]*>Sam/', $sam_page['body'], $m );
$sam_id = (int) ( $m[1] ?? 0 );

$ctd = api( $base, $maya, $nonce, 'POST', 'todos', array( 'project_id' => $p_mine, 'title' => 'x' ) );
check( 403 === $ctd['code'], 'client cannot create to-dos' );
$wrong = api( $base, $alex, $tnonce, 'POST', 'todos', array( 'project_id' => $p_mine, 'title' => 'E2E wrong team', 'assignee_id' => $sam_id ) );
check( 400 === $wrong['code'], 'cannot assign to someone on another client\'s team' );
$hid = api( $base, $alex, $tnonce, 'POST', 'todos', array( 'project_id' => $p_mine, 'title' => 'E2E internal secret', 'assignee_id' => $alex_id, 'due_date' => '2026-12-09' ) );
check( 201 === $hid['code'] && false === $hid['json']['visible_to_client'], 'staff to-do is hidden by default' );
$hid_id = (int) ( $hid['json']['id'] ?? 0 );
$cli = api( $base, $alex, $tnonce, 'POST', 'todos', array( 'project_id' => $p_mine, 'title' => 'E2E client task', 'assignee_id' => $maya_id, 'due_date' => '2026-12-10' ) );
check( 201 === $cli['code'] && true === $cli['json']['for_client'], 'to-do assigned to a client is marked for the client' );
$cli_id = (int) ( $cli['json']['id'] ?? 0 );

$ct = http( $maya, 'GET', "$base/portal/todos/" );
check( false !== strpos( $ct['body'], 'E2E client task' ) && false === strpos( $ct['body'], 'E2E internal secret' ), 'client sees their task, not the hidden staff one' );
$ch = http( $maya, 'GET', "$base/portal/" );
check( false === strpos( $ch['body'], 'E2E internal secret' ), 'hidden to-do is not on the client\'s calendar or activity feed' );
check( false !== strpos( $ch['body'], 'data-blkrm-cal' ) && false !== strpos( $ch['body'], 'E2E client task' ), 'client Home shows the calendar and their to-do' );
$peek = api( $base, $maya, $nonce, 'POST', "todos/$hid_id", array( 'status' => 'done' ) );
check( 404 === $peek['code'], 'client cannot touch a hidden to-do (404)' );

$vis = api( $base, $alex, $tnonce, 'POST', "todos/$hid_id", array( 'visible_to_client' => true ) );
check( 200 === $vis['code'] && true === $vis['json']['visible_to_client'], 'staff switches on Visible to client' );
$ct2 = http( $maya, 'GET', "$base/portal/todos/" );
check( false !== strpos( $ct2['body'], 'E2E internal secret' ), 'it now shows under "BLKRM is on it"' );
$ro = api( $base, $maya, $nonce, 'POST', "todos/$hid_id", array( 'status' => 'done' ) );
check( 403 === $ro['code'], 'shared BLKRM to-dos are read-only for clients' );
$edit = api( $base, $maya, $nonce, 'POST', "todos/$cli_id", array( 'status' => 'done', 'title' => 'hacked' ) );
check( 200 === $edit['code'] && 'done' === $edit['json']['status'] && 'E2E client task' === $edit['json']['title'], 'client ticks their task (and cannot rename it)' );
$other_t = api( $base, $sam, $snonce2, 'POST', "todos/$cli_id", array( 'status' => 'open' ) );
check( 404 === $other_t['code'], 'another client cannot see the to-do (404)' );
$sh = http( $alex, 'GET', "$base/portal/?client=999999&month=2026-12" );
check( 200 === $sh['code'] && false !== strpos( $sh['body'], 'December 2026' ), 'staff Home renders a chosen month (bad client filter ignored)' );
// 0.8.3: snapshot, assignee / due filters, sort groups, amber "due soon", no system accounts.
$soon = api( $base, $alex, $tnonce, 'POST', 'todos', array( 'project_id' => $p_mine, 'title' => 'E2E due today', 'assignee_id' => $alex_id, 'due_date' => gmdate( 'Y-m-d' ) ) );
$soon_id = (int) ( $soon['json']['id'] ?? 0 );
$sv = http( $alex, 'GET', "$base/portal/todos/" );
check( false !== strpos( $sv['body'], 'stats--todos' ) && false !== strpos( $sv['body'], 'Past due' ), 'staff To-dos page shows the daily snapshot' );
check( (bool) preg_match( '/E2E due today.*?class="is-soon"/s', $sv['body'] ), 'a to-do due today shows as due soon (amber)' );
check( false === stripos( $sv['body'], 'manage-system-user' ), 'host system accounts are not offered as assignees' );
$sw = http( $alex, 'GET', "$base/portal/todos/?who=$alex_id&due=today" );
check( false !== strpos( $sw['body'], 'E2E due today' ) && false === strpos( $sw['body'], 'E2E internal secret' ), 'filter by assignee + due today' );
$sn = http( $alex, 'GET', "$base/portal/todos/?who=none" );
check( false === strpos( $sn['body'], 'E2E due today' ), 'Unassigned filter leaves out assigned to-dos' );
$sg = http( $alex, 'GET', "$base/portal/todos/?sort=assignee" );
check( false !== strpos( $sg['body'], 'todos__group' ), 'sort by assignee groups the list with headings' );
$cs = http( $maya, 'GET', "$base/portal/todos/?who=$alex_id" );
check( false !== strpos( $cs['body'], 'stats--todos' ) && false === strpos( $cs['body'], 'name="who"' ), 'clients see the snapshot, not the staff filters' );
api( $base, $alex, $tnonce, 'DELETE', "todos/$soon_id" );
$cdel = api( $base, $maya, $nonce, 'DELETE', "todos/$cli_id" );
check( 403 === $cdel['code'], 'client cannot delete to-dos' );
foreach ( array( $hid_id, $cli_id ) as $tid ) {
	$d = api( $base, $alex, $tnonce, 'DELETE', "todos/$tid" );
}
check( 200 === $d['code'], 'staff deletes to-dos' );

echo "== Requests\n";
$brief = array(
	'title'        => 'E2E open house',
	'types'        => array( 'print' ),
	'overview'     => 'Signage for the new office.',
	'goal'         => 'Visits',
	'deliverables' => array( array( 'item' => 'Window decal', 'size' => '48 x 72 in', 'material' => 'Vinyl', 'qty' => '2' ) ),
	'target_date'  => '2027-03-06',
	'key_dates'    => array( array( 'label' => 'Grand opening', 'date' => '2027-03-14' ) ),
);
$draft = api( $base, $maya, $nonce, 'POST', 'requests', array( 'title' => 'E2E open house' ) );
check( 201 === $draft['code'] && 'draft' === $draft['json']['status'], 'client starts a draft request' );
$rid = (int) ( $draft['json']['id'] ?? 0 );
$peek = api( $base, $sam, $snonce2, 'POST', "requests/$rid", array( 'title' => 'hijack' ) );
check( 404 === $peek['code'], 'another client cannot touch the draft (404)' );
$sdraft = api( $base, $alex, $tnonce, 'POST', "requests/$rid/decide", array( 'action' => 'accept' ) );
check( 404 === $sdraft['code'], 'staff do not see unsent drafts' );
$early = api( $base, $maya, $nonce, 'POST', "requests/$rid/submit", array() );
check( 400 === $early['code'] && in_array( 'overview', (array) ( $early['json']['data']['missing'] ?? array() ), true ), 'sending an incomplete request lists what is missing' );

$small = "%PDF-1.4\n" . random_bytes( 2000 );
$up    = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'request_id' => $rid, 'name' => "E2E moodboard $rid.pdf", 'size' => strlen( $small ) ) );
check( 201 === $up['code'], 'client attaches a file to the request' );
api( $base, $maya, $nonce, 'PUT', 'uploads/' . $up['json']['upload_id'] . '/chunks/0', $small, array( 'Content-Type: application/octet-stream' ) );
$upd    = api( $base, $maya, $nonce, 'POST', 'uploads/' . $up['json']['upload_id'] . '/complete', array() );
$rfile  = (int) ( $upd['json']['file_id'] ?? 0 );
check( 200 === $upd['code'] && $rfile, 'request attachment saved' );
$sup = api( $base, $sam, $snonce2, 'POST', 'uploads', array( 'request_id' => $rid, 'name' => 'x.pdf', 'size' => 10 ) );
check( 403 === $sup['code'], 'another client cannot upload to the request' );
$fp = http( $maya, 'GET', "$base/portal/files/" );
check( false === strpos( $fp['body'], "E2E-moodboard-$rid.pdf" ), 'request attachments stay out of the Files page until accepted' );

$sent = api( $base, $maya, $nonce, 'POST', "requests/$rid/submit", $brief );
check( 200 === $sent['code'] && 'new' === $sent['json']['status'], 'client sends the request (status New)' );
$again = api( $base, $maya, $nonce, 'POST', "requests/$rid", array( 'title' => 'late edit' ) );
check( 409 === $again['code'], 'a sent request is locked for the client' );
$sp = http( $sam, 'GET', "$base/portal/requests/" );
check( false === strpos( $sp['body'], 'E2E open house' ), 'another client does not see the request' );
$sl = api( $base, $sam, $snonce2, 'POST', "files/$rfile/download-link", array() );
check( 404 === $sl['code'], 'another client cannot download the attachment' );
$q = http( $alex, 'GET', "$base/portal/requests/?open=$rid" );
check( false !== strpos( $q['body'], 'E2E open house' ) && false !== strpos( $q['body'], "E2E-moodboard-$rid.pdf" ), 'staff queue shows the brief and its files' );
$cd = api( $base, $maya, $nonce, 'POST', "requests/$rid/decide", array( 'action' => 'accept' ) );
check( 403 === $cd['code'], 'clients cannot decide requests' );

$nomsg = api( $base, $alex, $tnonce, 'POST', "requests/$rid/decide", array( 'action' => 'changes', 'message' => ' ' ) );
check( 400 === $nomsg['code'], 'request changes needs a message' );
$ch = api( $base, $alex, $tnonce, 'POST', "requests/$rid/decide", array( 'action' => 'changes', 'message' => 'How many decals?' ) );
check( 200 === $ch['code'] && 'changes' === $ch['json']['status'], 'staff asks for changes' );
$cp = http( $maya, 'GET', "$base/portal/requests/" );
check( false !== strpos( $cp['body'], 'How many decals?' ) && false !== strpos( $cp['body'], 'requests/?edit=' . $rid ), 'client sees the message and an Update my request link' );
$re = api( $base, $maya, $nonce, 'POST', "requests/$rid/submit", array( 'deliverables' => array( array( 'item' => 'Window decal', 'qty' => '1' ), array( 'item' => 'A-frame' ) ) ) );
check( 200 === $re['code'] && 'reviewing' === $re['json']['status'], 'client updates and resends (status Reviewing)' );

$acc = api( $base, $alex, $tnonce, 'POST', "requests/$rid/decide", array( 'action' => 'accept', 'name' => 'E2E Open House Signage', 'message' => 'Scoped to 1 decal + 1 A-frame.' ) );
$new_pid = (int) ( $acc['json']['project_id'] ?? 0 );
check( 200 === $acc['code'] && 'accepted' === $acc['json']['status'] && $new_pid, 'staff accepts: a project is created' );
$twice = api( $base, $alex, $tnonce, 'POST', "requests/$rid/decide", array( 'action' => 'accept' ) );
check( 409 === $twice['code'], 'a request cannot be accepted twice' );
$np = http( $maya, 'GET', "$base/portal/project/$new_pid/" );
check( 200 === $np['code'] && false !== strpos( $np['body'], 'E2E Open House Signage' ) && false !== strpos( $np['body'], 'Discovery' ), 'client opens the new project in Discovery' );
check( false !== strpos( $np['body'], "E2E-moodboard-$rid.pdf" ) && false !== strpos( $np['body'], 'Grand opening' ), 'attached files and key dates moved into the project' );
$ml = api( $base, $maya, $nonce, 'POST', "files/$rfile/download-link", array() );
check( 200 === $ml['code'], 'client still downloads the moved file' );
$snp = http( $sam, 'GET', "$base/portal/project/$new_pid/" );
check( 404 === $snp['code'], 'another client cannot open the new project' );

$d2 = api( $base, $maya, $nonce, 'POST', 'requests', $brief );
$d2id = (int) ( $d2['json']['id'] ?? 0 );
api( $base, $maya, $nonce, 'POST', "requests/$d2id/submit", array() );
$dec = api( $base, $alex, $tnonce, 'POST', "requests/$d2id/decide", array( 'action' => 'decline', 'message' => '' ) );
check( 400 === $dec['code'], 'declining needs a reason' );
$dec = api( $base, $alex, $tnonce, 'POST', "requests/$d2id/decide", array( 'action' => 'decline', 'message' => 'Fold it into the kit.' ) );
check( 200 === $dec['code'] && 'declined' === $dec['json']['status'], 'staff declines with a reason' );
$d3 = api( $base, $maya, $nonce, 'POST', 'requests', array( 'title' => 'E2E throwaway' ) );
$del = api( $base, $maya, $nonce, 'DELETE', 'requests/' . (int) $d3['json']['id'] );
check( 200 === $del['code'], 'client discards a draft' );

echo "== Resources\n";
$rp = http( $alex, 'GET', "$base/portal/resources/" );
preg_match( '#<option value="(\d+)">Only Northline#', $rp['body'], $m );
$nl_org = (int) ( $m[1] ?? 0 );
check( $nl_org > 0, 'staff resource form offers each client as an audience' );
$mk = function ( $title, $org, $pub, $url = 'https://example.com/e2e' ) use ( $base, $alex, $tnonce ) {
	$r = api( $base, $alex, $tnonce, 'POST', 'resources', array( 'title' => $title, 'kind' => 'worksheet', 'format' => 'link', 'url' => $url, 'org_id' => $org, 'published' => $pub ) );
	return (int) ( $r['json']['id'] ?? 0 );
};
$r_all  = $mk( 'E2E for everyone', 0, true );
$r_nl   = $mk( 'E2E Northline only', $nl_org, true );
$r_hide = $mk( 'E2E unpublished', 0, false );
check( $r_all && $r_nl && $r_hide, 'staff adds resources' );
$bad = api( $base, $alex, $tnonce, 'POST', 'resources', array( 'title' => 'Bad', 'format' => 'link', 'url' => 'javascript:alert(1)' ) );
check( 400 === $bad['code'], 'resource links must be http(s)' );
$cr = api( $base, $maya, $nonce, 'POST', 'resources', array( 'title' => 'Client resource' ) );
check( 403 === $cr['code'], 'clients cannot add resources' );
$mr = http( $maya, 'GET', "$base/portal/resources/" );
check( false !== strpos( $mr['body'], 'E2E for everyone' ) && false === strpos( $mr['body'], 'E2E Northline only' ) && false === strpos( $mr['body'], 'E2E unpublished' ), 'client sees shared resources, not another client\'s or drafts' );
$sr = http( $sam, 'GET', "$base/portal/resources/" );
check( false !== strpos( $sr['body'], 'E2E Northline only' ) && false !== strpos( $sr['body'], 'Picked for you' ), 'the chosen client sees theirs under Picked for you' );
$open = http( $maya, 'GET', "$base/portal/resource/$r_all/" );
check( 302 === $open['code'] && false !== strpos( $open['headers'], 'example.com/e2e' ), 'opening a link resource redirects to it' );
check( 404 === http( $maya, 'GET', "$base/portal/resource/$r_nl/" )['code'] && 404 === http( $maya, 'GET', "$base/portal/resource/$r_hide/" )['code'], 'other client\'s and unpublished resources 404' );
$rup = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'resource_id' => $r_all, 'name' => 'x.pdf', 'size' => 10 ) );
check( 403 === $rup['code'], 'clients cannot upload to resources' );
$rf  = "%PDF-1.4\n" . random_bytes( 500 );
$rfu = api( $base, $alex, $tnonce, 'POST', 'uploads', array( 'resource_id' => $r_nl, 'name' => 'E2E sponsor deck.pdf', 'size' => strlen( $rf ) ) );
api( $base, $alex, $tnonce, 'PUT', 'uploads/' . $rfu['json']['upload_id'] . '/chunks/0', $rf, array( 'Content-Type: application/octet-stream' ) );
$rfd = api( $base, $alex, $tnonce, 'POST', 'uploads/' . $rfu['json']['upload_id'] . '/complete', array() );
check( 201 === $rfu['code'] && 200 === $rfd['code'], 'staff attach a file to a resource' );
$so  = http( $sam, 'GET', "$base/portal/resource/$r_nl/" );
preg_match( '#Location: (\S+)#i', $so['headers'], $lm );
$got = $lm ? http( $sam, 'GET', trim( $lm[1] ) ) : array( 'body' => '' );
check( false !== strpos( $so['headers'], '/portal/download/' ) && $got['body'] === $rf, 'the client opens it through a signed download' );
$mfl = api( $base, $maya, $nonce, 'POST', 'files/' . (int) $rfd['json']['file_id'] . '/download-link', array() );
check( 404 === $mfl['code'], 'another client cannot download that resource file' );
$rp2 = http( $alex, 'GET', "$base/portal/resources/" );
check( false !== strpos( $rp2['body'], 'Opened 1 time' ), 'staff see how often a resource was opened' );
$pub = api( $base, $alex, $tnonce, 'POST', "resources/$r_hide", array( 'published' => true ) );
check( 200 === $pub['code'] && true === $pub['json']['published'] && false !== strpos( http( $maya, 'GET', "$base/portal/resources/" )['body'], 'E2E unpublished' ), 'publishing makes it visible to clients' );
foreach ( array( $r_all, $r_nl, $r_hide ) as $x ) {
	$d = api( $base, $alex, $tnonce, 'DELETE', "resources/$x" );
}
check( 200 === $d['code'], 'staff delete resources' );

// Needs BLKRM_MAIL_LOG: a file the site writes each outgoing email to as a
// JSON line (see tests/smoke/README.md). Skipped without it.
$mail_log = getenv( 'BLKRM_MAIL_LOG' );
function last_mail( $log, $to ) {
	clearstatcache();
	if ( ! is_file( $log ) ) {
		return null;
	}
	$found = null;
	foreach ( file( $log ) as $line ) {
		$m = json_decode( $line, true );
		if ( $m && ( $m['to'] === $to || ( is_array( $m['to'] ) && in_array( $to, $m['to'], true ) ) ) ) {
			$found = $m;
		}
	}
	return $found;
}
function mail_link( $mail, $path ) {
	if ( ! $mail || ! preg_match( '#href="([^"]*/portal/' . $path . '/[^"]*)"#', $mail['message'], $m ) ) {
		return '';
	}
	return html_entity_decode( $m[1] );
}
function reset_with( $base, $jar, $link, $p1, $p2 ) {
	$page = http( $jar, 'GET', $link );
	preg_match( '/name="_blkrm_reset" value="([^"]+)"/', $page['body'], $n );
	$q = array();
	parse_str( (string) parse_url( $link, PHP_URL_QUERY ), $q );
	return array( $page, http( $jar, 'POST', "$base/portal/reset/", http_build_query( array_merge( $q, array( '_blkrm_reset' => $n[1] ?? '', 'pass1' => $p1, 'pass2' => $p2 ) ) ) ) );
}
function forgot( $base, $jar, $email ) {
	$page = http( $jar, 'GET', "$base/portal/forgot/" );
	preg_match( '/name="_blkrm_forgot" value="([^"]+)"/', $page['body'], $n );
	return http( $jar, 'POST', "$base/portal/forgot/", http_build_query( array( 'email' => $email, '_blkrm_forgot' => $n[1] ?? '' ) ) );
}

echo "== Forgot password + invites\n";
$lp = http( $tmp . '/anon.cookies', 'GET', "$base/portal/login/" );
check( false !== strpos( $lp['body'], '/portal/forgot/' ) && false === strpos( $lp['body'], 'wp-login.php' ), 'sign-in links to the portal’s own forgot page' );
check( false !== strpos( $lp['body'], 'mailto:help@blkrm.com?subject=Client%20Portal%20Access' ), 'Contact your BLKRM Lead opens an email to help@blkrm.com' );
$fp = http( $tmp . '/anon.cookies', 'GET', "$base/portal/forgot/" );
check( 200 === $fp['code'] && false !== strpos( $fp['body'], 'Please enter your email, and we’ll send you a link to reset your password.' ) && false !== strpos( $fp['body'], 'Reset Password' ) && false !== strpos( $fp['body'], 'Return to login' ), 'forgot page has the copy, field, button and return link' );
if ( ! $mail_log ) {
	echo "  SKIP  email checks (set BLKRM_MAIL_LOG)\n";
} else {
	$anon  = $tmp . '/anon2.cookies';
	$nobody = forgot( $base, $anon, 'nobody-' . getmypid() . '@example.com' );
	$known  = forgot( $base, $anon, 'jordan' );
	check( false !== strpos( $nobody['body'], 'Check your email' ) && false !== strpos( $known['body'], 'Check your email' ), 'same answer whether or not the account exists' );
	$jmail = null;
	foreach ( file( $mail_log ) as $line ) {
		$m = json_decode( $line, true );
		if ( $m && false !== strpos( $m['message'], 'login=jordan' ) ) {
			$jmail = $m;
		}
	}
	$link = mail_link( $jmail, 'reset' );
	check( '' !== $link && false !== strpos( $jmail['subject'], 'Reset your BLKRM portal password' ), 'reset email sent with a portal link' );
	list( $page, $r ) = reset_with( $base, $anon, $link, 'new-pass-123', 'different-123' );
	check( 200 === $page['code'] && false !== strpos( $page['body'], 'New password' ) && false !== strpos( $r['body'], 'don’t match' ), 'mismatched passwords are refused' );
	list( $page, $r ) = reset_with( $base, $anon, $link, 'short', 'short' );
	check( false !== strpos( $r['body'], 'at least 8' ), 'short passwords are refused' );
	list( $page, $r ) = reset_with( $base, $anon, $link, 'new-pass-123', 'new-pass-123' );
	check( 302 === $r['code'] && false !== strpos( $r['headers'], 'reset=done' ), 'new password saved, back to sign in' );
	list( $j2, $r ) = login( $base, 'jordan', 'new-pass-123', 'jordan-new' );
	check( 302 === $r['code'], 'signs in with the new password' );
	$again = http( $anon, 'GET', $link );
	check( false !== strpos( $again['body'], 'Link expired' ), 'a used link no longer works' );
	$bad = http( $anon, 'GET', "$base/portal/reset/?key=nope&login=jordan" );
	check( false !== strpos( $bad['body'], 'Link expired' ), 'a made-up key is refused' );
	// Put Jordan's password back so the suite repeats.
	forgot( $base, $anon, 'jordan' );
	$jmail = null;
	foreach ( file( $mail_log ) as $line ) {
		$m = json_decode( $line, true );
		if ( $m && false !== strpos( $m['message'], 'login=jordan' ) ) {
			$jmail = $m;
		}
	}
	reset_with( $base, $anon, mail_link( $jmail, 'reset' ), 'pass-jordan', 'pass-jordan' );

	// Staff invite a new person to a client (wp-admin form).
	$list = http( $alex, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal" );
	check( false !== strpos( $list['body'], 'Go to Portal' ), 'admin screens have Go to Portal' );
	preg_match_all( '~page=blkrm-portal(?:&|&amp;|&#038;)org=(\d+)~', $list['body'], $orgs );
	$invited = false;
	foreach ( array_unique( $orgs[1] ) as $oid ) {
		$op = http( $alex, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal&org=$oid" );
		if ( ! preg_match( '#name="action" value="blkrm_add_member">.*?name="_wpnonce" value="([^"]+)"#s', $op['body'], $n ) ) {
			continue;
		}
		$email = 'invite-' . getmypid() . '@example.com';
		$r     = http( $alex, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_add_member', 'org_id' => $oid, 'email' => $email, 'display_name' => 'Ivy Invite', 'org_role' => 'member', '_wpnonce' => $n[1] ) ) );
		$after = http( $alex, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal&org=$oid&added=1" );
		check( false !== strpos( $after['body'], 'Ivy Invite successfully invited' ) && false !== strpos( $after['body'], 'Invite sent' ), 'staff see “successfully invited” and an Invite sent tag' );
		$im   = last_mail( $mail_log, $email );
		$link = mail_link( $im, 'reset' );
		check( '' !== $link && false !== strpos( $link, 'invite=1' ) && false !== strpos( $im['message'], 'Create your password' ), 'invite email with a Create your password link' );
		$anon3 = $tmp . '/ivy.cookies';
		list( $page, $r ) = reset_with( $base, $anon3, $link, 'ivy-pass-123', 'ivy-pass-123' );
		check( false !== strpos( $page['body'], 'Create your password' ) && 302 === $r['code'], 'invitee creates their password' );
		list( $ivy, $r ) = login( $base, $email, 'ivy-pass-123', 'ivy-login' );
		check( 302 === $r['code'], 'invitee signs in' );
		$after = http( $alex, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal&org=$oid" );
		check( false === strpos( $after['body'], 'Invite sent' ) || false === strpos( $after['body'], 'Ivy Invite <span class="blkrm-tag">' ), 'Invite sent tag clears once they set a password' );
		// Clean up: remove access again.
		preg_match_all( '#<tr[^>]*>\s*<td>Ivy Invite.*?name="user_id" value="(\d+)".*?blkrm_remove_member.*?name="_wpnonce" value="([^"]+)"#s', $after['body'], $rm );
		if ( ! empty( $rm[1] ) ) {
			http( $alex, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_remove_member', 'org_id' => $oid, 'user_id' => $rm[1][0], '_wpnonce' => $rm[2][0] ) ) );
		}
		$invited = true;
		break;
	}
	check( $invited, 'found a client with a free seat to invite into' );
}
$pp = http( $alex, 'GET', "$base/portal/project/$p_mine/" );
check( false !== strpos( $pp['body'], 'target="_blank" rel="noopener"' ) && false !== strpos( $pp['body'], 'panel__head--ink' ), 'portal → WP-admin links open a new tab; Scope + Brief header is black' );

echo "== Team (wp-admin)\n";
$adm_pass = getenv( 'BLKRM_ADMIN_PASS' );
$st = http( $alex, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
check( false === strpos( $st['body'], 'Invite a team member' ), 'BLKRM staff (not admins) cannot open the Team screen' );
$sp = http( $alex, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_add_staff', 'email' => 'sneaky@example.com', '_wpnonce' => 'x' ) ) );
check( 403 === $sp['code'], 'BLKRM staff cannot add team members' );
if ( ! $adm_pass ) {
	echo "  SKIP  Team screen as admin (set BLKRM_ADMIN_PASS and BLKRM_ADMIN_USER)\n";
} else {
list( $admin ) = login( $base, getenv( 'BLKRM_ADMIN_USER' ) ?: 'admin', $adm_pass, 'admin' );
$tp = http( $admin, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
check( 200 === $tp['code'] && false !== strpos( $tp['body'], 'Invite a team member' ) && false !== strpos( $tp['body'], 'Alex' ), 'site admins see the Team screen' );
$mt = http( $maya, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
check( false === strpos( $mt['body'], 'Invite a team member' ), 'clients cannot open the Team screen' );
preg_match( '#value="blkrm_add_staff">.*?name="_wpnonce" value="([^"]+)"#s', $tp['body'], $n );
$cl = http( $admin, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_add_staff', 'email' => 'jordan@example.test', '_wpnonce' => $n[1] ?? '' ) ) );
$tp2 = http( $admin, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
check( false !== strpos( $tp2['body'], 'belongs to a client login' ), 'a client login cannot be added to the team' );
$temail = 'team-' . getmypid() . '@example.com';
http( $admin, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_add_staff', 'email' => $temail, 'display_name' => 'Tess Team', '_wpnonce' => $n[1] ?? '' ) ) );
$tp3 = http( $admin, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
check( false !== strpos( $tp3['body'], 'Tess Team added to the team' ) && false !== strpos( $tp3['body'], 'Invite sent' ), 'admins invite a team member' );
$mail_log = getenv( 'BLKRM_MAIL_LOG' );
if ( $mail_log && is_readable( $mail_log ) ) {
	$tm   = last_mail( $mail_log, $temail );
	$link = mail_link( $tm, 'reset' );
	check( '' !== $link && false !== strpos( $tm['message'], 'Welcome to the team' ), 'team invite email with a password link' );
	reset_with( $base, $tmp . '/tess.cookies', $link, 'tess-pass-123', 'tess-pass-123' );
	list( $tess, $r ) = login( $base, $temail, 'tess-pass-123', 'tess-login' );
	check( 302 === $r['code'] && 200 === http( $tess, 'GET', "$base/portal/project/$p_other/" )['code'], 'new team member signs in and sees every client' );
	preg_match( '#<td><strong>Tess Team</strong>.*?blkrm_remove_staff">\s*<input type="hidden" name="user_id" value="(\d+)">\s*<input type="hidden" id="_wpnonce" name="_wpnonce" value="([^"]+)"#s', http( $admin, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" )['body'], $rm );
	http( $admin, 'POST', "$base/wp-admin/admin-post.php", http_build_query( array( 'action' => 'blkrm_remove_staff', 'user_id' => $rm[1] ?? 0, '_wpnonce' => $rm[2] ?? '' ) ) );
	$tp4 = http( $admin, 'GET', "$base/wp-admin/admin.php?page=blkrm-portal-team" );
	check( false !== strpos( $tp4['body'], 'Tess Team removed from the team' ), 'admins remove a team member' );
	check( 200 !== http( $tess, 'GET', "$base/portal/" )['code'], 'a removed team member is signed out of the portal' );
}
}

echo "== Projects in the portal (create + edit)\n";
list( $fnonce, $fp ) = rest_nonce( $base, $alex, $p_mine );
$np = http( $alex, 'GET', "$base/portal/project/new/" );
check( 200 === $np['code'] && false !== strpos( $np['body'], 'data-blkrm-project-form' ), 'staff open the New project form' );
$ep = http( $alex, 'GET', "$base/portal/project/$p_mine/edit/" );
check( 200 === $ep['code'] && false !== strpos( $ep['body'], 'Patient Welcome Kit' ), 'staff open the Edit project form' );
check( 404 === http( $maya, 'GET', "$base/portal/project/new/" )['code'] && 404 === http( $maya, 'GET', "$base/portal/project/$p_mine/edit/" )['code'], 'clients get 404 for the project forms' );
check( false !== strpos( $fp['body'], "/portal/project/$p_mine/edit/" ), 'Edit project links to the portal form' );
$cc = api( $base, $maya, $nonce, 'POST', 'projects', array( 'name' => 'Nope', 'org_id' => 1 ) );
check( 403 === $cc['code'], 'clients cannot create projects' );
$bad = api( $base, $alex, $fnonce, 'POST', 'projects', array( 'name' => 'E2E bad', 'org_id' => 999999 ) );
check( 400 === $bad['code'], 'unknown client is refused' );
$bd = api( $base, $alex, $fnonce, 'POST', 'projects', array( 'name' => 'E2E bad', 'org_id' => 1, 'start_date' => '2027-02-01', 'due_date' => '2027-01-01' ) );
check( 400 === $bd['code'], 'due date before start is refused' );
$nm = 'E2E Portal Project ' . getmypid();
$cr = api( $base, $alex, $fnonce, 'POST', 'projects', array( 'name' => $nm, 'org_id' => 1, 'types' => array( 'print', 'digital' ), 'start_date' => '2027-01-04', 'due_date' => '2027-03-01', 'scope' => 'Three rounds.', 'description' => 'Warm and clear.' ) );
$new_id = (int) ( $cr['json']['id'] ?? 0 );
check( 200 === $cr['code'] && $new_id > 0 && false !== strpos( (string) ( $cr['json']['url'] ?? '' ), "/portal/project/$new_id/" ), 'staff create a project in the portal' );
$seen = http( $maya, 'GET', "$base/portal/project/$new_id/" );
check( 200 === $seen['code'] && false !== strpos( $seen['body'], $nm ), 'the client sees the new project' );
check( 404 === http( $sam, 'GET', "$base/portal/project/$new_id/" )['code'], 'other clients do not' );
$ed = api( $base, $alex, $fnonce, 'POST', "projects/$new_id", array( 'name' => $nm . ' v2', 'org_id' => 1, 'types' => array( 'print' ), 'due_date' => '2027-03-15' ) );
$after = http( $alex, 'GET', "$base/portal/project/$new_id/" );
check( 200 === $ed['code'] && false !== strpos( $after['body'], $nm . ' v2' ), 'staff edit it' );
$gate = api( $base, $alex, $fnonce, 'POST', "projects/$new_id", array( 'name' => $nm . ' v2', 'org_id' => 1, 'stage' => 'design' ) );
check( $gate['code'] >= 400, 'editing cannot skip the Scope + Brief approval gate' );
$miss = api( $base, $alex, $fnonce, 'POST', 'projects/999999', array( 'name' => 'x', 'org_id' => 1 ) );
check( 404 === $miss['code'], 'editing a missing project is a 404' );

echo "== Files: Brand Library, folders, versions, previews\n";
$one = function ( $jar, $n, $body, $bytes ) use ( $base ) {
	$st = api( $base, $jar, $n, 'POST', 'uploads', $body + array( 'size' => strlen( $bytes ) ) );
	if ( 201 !== $st['code'] ) {
		return $st;
	}
	$uid = $st['json']['upload_id'];
	api( $base, $jar, $n, 'PUT', "uploads/$uid/chunks/0", $bytes, array( 'Content-Type: application/octet-stream', 'X-Chunk-SHA256: ' . hash( 'sha256', $bytes ) ) );
	return api( $base, $jar, $n, 'POST', "uploads/$uid/complete", array( 'note' => $body['note'] ?? '' ) );
};
$png  = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8/58BAwAI/AL+hc2rNAAAAABJRU5ErkJggg==' );
$lib  = $one( $maya, $nonce, array( 'library_org_id' => 1, 'name' => 'E2E logo.png', 'folder' => ' Logos / Primary// ' ), $png );
check( 200 === $lib['code'] && 1 === $lib['json']['version'], 'client adds a file to their Brand Library' );
$lib_id = $lib['json']['file_id'] ?? 0;
$cross  = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'library_org_id' => 2, 'name' => 'x.png', 'size' => 10 ) );
check( 403 === $cross['code'], 'clients cannot add to another client\'s Brand Library' );
$ll = api( $base, $maya, $nonce, 'GET', 'orgs/1/library' );
$mine = array_values( array_filter( (array) $ll['json'], static function ( $f ) use ( $lib_id ) { return (int) $f['id'] === (int) $lib_id; } ) );
check( 200 === $ll['code'] && $mine && 'Logos/Primary' === $mine[0]['folder'] && $mine[0]['library'] && 'image' === $mine[0]['preview'], 'library lists it in a cleaned folder, previewable' );
check( 404 === api( $base, $sam, $sam_nonce, 'GET', 'orgs/1/library' )['code'], 'other clients cannot list it' );
check( 404 === api( $base, $sam, $sam_nonce, 'GET', "files/$lib_id" )['code'], 'other clients cannot open it' );
$pf = api( $base, $maya, $nonce, 'GET', "projects/$p_mine/files" );
check( ! in_array( (int) $lib_id, array_map( 'intval', array_column( (array) $pf['json'], 'id' ) ), true ), 'library files stay out of project file lists' );
$v2l = $one( $maya, $nonce, array( 'library_org_id' => 1, 'name' => 'E2E logo.png', 'file_id' => $lib_id, 'note' => 'Darker' ), $png );
check( 200 === $v2l['code'] && 2 === $v2l['json']['version'] && (int) $lib_id === (int) $v2l['json']['file_id'], 'new version of a library file' );
$wrongv = api( $base, $maya, $nonce, 'POST', 'uploads', array( 'project_id' => $p_mine, 'name' => 'x.png', 'size' => 10, 'file_id' => $lib_id ) );
check( 404 === $wrongv['code'], 'a library file cannot get a version through a project' );
$det = api( $base, $maya, $nonce, 'GET', "files/$lib_id" );
check( 200 === $det['code'] && 2 === count( $det['json']['versions'] ) && 'Darker' === $det['json']['versions'][0]['note'] && $det['json']['versions'][0]['current'], 'file detail lists versions with notes' );
$inl = api( $base, $maya, $nonce, 'POST', "files/$lib_id/download-link", array( 'inline' => true ) );
check( 'image' === ( $inl['json']['inline'] ?? '' ) && false !== strpos( $inl['json']['url'], 'inline=1' ), 'preview link for images' );
$iv = http( $maya, 'GET', $inl['json']['url'] );
check( 200 === $iv['code'] && false !== stripos( $iv['headers'], 'Content-Disposition: inline' ) && false !== stripos( $iv['headers'], 'sandbox' ) && $png === $iv['body'], 'preview served inline, sandboxed, decrypted' );
$pdfinl = api( $base, $maya, $nonce, 'POST', "files/$file_id/download-link", array( 'inline' => true ) );
check( 'pdf' === ( $pdfinl['json']['inline'] ?? '' ), 'PDFs preview inline too' );
$svg = $one( $alex, $tnonce, array( 'library_org_id' => 1, 'name' => 'E2E mark.svg' ), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
if ( 200 === $svg['code'] ) {
	$sl = api( $base, $maya, $nonce, 'POST', "files/{$svg['json']['file_id']}/download-link", array( 'inline' => true ) );
	$sv = http( $maya, 'GET', $sl['json']['url'] . '&inline=1' );
	check( ! isset( $sl['json']['inline'] ) && false !== stripos( $sv['headers'], 'Content-Disposition: attachment' ), 'SVG is never shown inline (download only)' );
} else {
	check( true, 'SVG uploads not allowed here (nothing to preview)' );
}
$ren = api( $base, $maya, $nonce, 'POST', "files/$lib_id", array( 'name' => 'Renamed' ) );
check( 403 === $ren['code'], 'clients cannot rename files' );
$ren = api( $base, $alex, $tnonce, 'POST', "files/$lib_id", array( 'name' => 'E2E primary logo', 'folder' => 'Logos' ) );
check( 200 === $ren['code'] && 'E2E-primary-logo.png' === $ren['json']['name'] && 'Logos' === $ren['json']['folder'], 'staff rename (extension kept) and move' );
$ver = $det['json']['versions'];
$res = api( $base, $alex, $tnonce, 'POST', "files/$lib_id/restore", array( 'version_id' => $ver[1]['id'] ) );
check( 200 === $res['code'] && 1 === $res['json']['version'], 'staff make v1 current again' );
$det2 = api( $base, $maya, $nonce, 'GET', "files/$lib_id" );
check( 2 === count( $det2['json']['versions'] ) && $det2['json']['versions'][1]['current'], 'history is kept after a restore' );
check( 404 === api( $base, $alex, $tnonce, 'POST', "files/$lib_id/restore", array( 'version_id' => 999999 ) )['code'], 'restore refuses a version of another file' );
$fp = http( $maya, 'GET', "$base/portal/files/" );
check( false !== strpos( $fp['body'], 'Brand Library' ) && false !== strpos( $fp['body'], 'E2E-primary-logo.png' ) && false !== strpos( $fp['body'], 'data-library-org="1"' ), 'Files page shows the client\'s Brand Library with an uploader' );
check( false !== strpos( $fp['body'], 'data-blkrm-viewer' ), 'Files page has the file viewer' );
$sf = http( $alex, 'GET', "$base/portal/files/?org=1" );
check( false !== strpos( $sf['body'], 'E2E-primary-logo.png' ), 'staff open a client\'s Brand Library' );
api( $base, $alex, $tnonce, 'DELETE', "files/$lib_id" );
check( 404 === api( $base, $maya, $nonce, 'GET', "files/$lib_id" )['code'], 'deleted file is gone' );

echo "== Project PDF downloads\n";
foreach ( array( 'scope', 'timeline', 'both' ) as $part ) {
	$pdf = http( $maya, 'GET', "$base/portal/project/$p_mine/pdf/?part=$part" );
	check( 200 === $pdf['code'] && 0 === strpos( $pdf['body'], '%PDF-' ) && false !== stripos( $pdf['headers'], 'Content-Type: application/pdf' ), "client downloads the $part PDF" );
	check( (bool) preg_match( '/Content-Disposition: attachment; filename="BLKRM_Patient-Welcome-Kit_[A-Za-z-]+_\\d{4}-\\d{2}-\\d{2}\\.pdf"/i', $pdf['headers'] ), "$part PDF has a branded file name" );
}
$np = http( $maya, 'GET', "$base/portal/project/$p_other/pdf/" );
check( 404 === $np['code'] && 0 !== strpos( $np['body'], '%PDF-' ), 'clients cannot download another client\'s project PDF' );
$sp = http( $alex, 'GET', "$base/portal/project/$p_other/pdf/?part=nonsense" );
check( 200 === $sp['code'] && 0 === strpos( $sp['body'], '%PDF-' ), 'staff download any project PDF (unknown part falls back to both)' );
$pg = http( $maya, 'GET', "$base/portal/project/$p_mine/" );
check( false !== strpos( $pg['body'], 'data-blkrm-pdfpick' ) && false !== strpos( $pg['body'], 'data-blkrm-pdf-part="timeline"' ), 'project page has the Download PDF picker and Timeline link' );

echo "== Feedback: pinned comments, proof rounds\n";
$pr = $one( $alex, $tnonce, array( 'project_id' => $p_mine, 'name' => 'E2E proof.png' ), $png );
check( 200 === $pr['code'], 'staff upload a proof image to the project' );
$pr_id = (int) ( $pr['json']['file_id'] ?? 0 );
$pv1   = (int) api( $base, $alex, $tnonce, 'GET', "files/$pr_id" )['json']['versions'][0]['id'];
$c1    = api( $base, $maya, $nonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'Bigger wordmark here', 'x' => 20, 'y' => 130 ) );
check( 201 === $c1['code'] && 1 === $c1['json']['threads'][0]['pin'] && 100.0 === (float) $c1['json']['threads'][0]['y'], 'client pins a comment (position clamped to the image)' );
$t1 = (int) ( $c1['json']['id'] ?? 0 );
check( 404 === api( $base, $sam, $sam_nonce, 'GET', "files/$pr_id/comments" )['code'], 'other clients cannot read the comments' );
check( 404 === api( $base, $sam, $sam_nonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'hi' ) )['code'], 'other clients cannot comment' );
check( 400 === api( $base, $maya, $nonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => '   ' ) )['code'], 'empty comments are refused' );
check( 404 === api( $base, $maya, $nonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1 + 999999, 'body' => 'x' ) )['code'], 'a version of another file is refused' );
$g = api( $base, $alex, $tnonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'General note' ) );
$g_id = (int) ( $g['json']['id'] ?? 0 );
check( 201 === $g['code'] && 0 === $g['json']['threads'][1]['pin'] && null === $g['json']['threads'][1]['x'], 'general comments have no pin' );
$rp = api( $base, $alex, $tnonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'On it', 'parent_id' => $t1, 'x' => 50, 'y' => 50 ) );
check( 201 === $rp['code'] && 1 === count( $rp['json']['threads'][0]['replies'] ) && 2 === count( $rp['json']['threads'] ), 'staff reply in the thread (no pin of its own)' );
check( 400 === api( $base, $maya, $nonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'x', 'parent_id' => (int) $rp['json']['id'] ) )['code'], 'replies are one level deep' );
check( 403 === api( $base, $maya, $nonce, 'POST', "comments/$g_id", array( 'resolved' => true ) )['code'], 'clients cannot resolve someone else\'s thread' );
$rs = api( $base, $maya, $nonce, 'POST', "comments/$t1", array( 'resolved' => true ) );
check( 200 === $rs['code'] && $rs['json']['threads'][0]['resolved'] && 1 === $rs['json']['open'], 'client resolves their own thread' );
$ro = api( $base, $alex, $tnonce, 'POST', "files/$pr_id/comments", array( 'version_id' => $pv1, 'body' => 'One more thing', 'parent_id' => $t1 ) );
check( 201 === $ro['code'] && ! $ro['json']['threads'][0]['resolved'], 'a reply reopens a resolved thread' );
check( 403 === api( $base, $maya, $nonce, 'DELETE', "comments/$g_id" )['code'], 'clients cannot delete others\' comments' );
$dl = api( $base, $alex, $tnonce, 'DELETE', "comments/$g_id" );
check( 200 === $dl['code'] && 1 === count( $dl['json']['threads'] ), 'staff delete a comment' );
check( in_array( api( $base, $maya, $nonce, 'POST', "files/$pr_id/proofs", array( 'version_id' => $pv1 ) )['code'], array( 401, 403 ), true ), 'clients cannot send proofs' );
$s1 = api( $base, $alex, $tnonce, 'POST', "files/$pr_id/proofs", array( 'version_id' => $pv1 ) );
check( 201 === $s1['code'] && 1 === $s1['json']['round'], 'staff send v1 as round R1' );
check( 409 === api( $base, $alex, $tnonce, 'POST', "files/$pr_id/proofs", array( 'version_id' => $pv1 ) )['code'], 'cannot send while R1 is waiting' );
$home = http( $maya, 'GET', "$base/portal/" );
check( false !== strpos( $home['body'], 'Proof R1 · E2E-proof.png' ) && false !== strpos( $home['body'], "review/$pr_id" ), 'client home shows the proof waiting, linking to the review page' );
$rv = http( $maya, 'GET', "$base/portal/review/$pr_id/" );
check( 200 === $rv['code'] && false !== strpos( $rv['body'], 'data-blkrm-review' ) && false !== strpos( $rv['body'], 'Round R1' ) && false !== strpos( $rv['body'], 'review.js' ), 'client opens the review page' );
check( 404 === http( $sam, 'GET', "$base/portal/review/$pr_id/" )['code'], 'other clients get a 404 for the review page' );
$fb = http( $maya, 'GET', "$base/portal/project/$p_mine/" );
check( false !== strpos( $fb['body'], 'tabs__n--wait' ) && false !== strpos( $fb['body'], "review/$pr_id" ), 'Feedback tab lists the proof with a waiting badge' );
$ch = api( $base, $maya, $nonce, 'POST', 'approvals/' . (int) $s1['json']['id'], array( 'decision' => 'changes_requested', 'note' => '' ) );
check( 200 === $ch['code'], 'client requests changes; open pinned comments stand in for the note' );
check( 409 === api( $base, $alex, $tnonce, 'POST', "files/$pr_id/proofs", array( 'version_id' => $pv1 ) )['code'], 'the same version cannot be sent twice' );
$v2 = $one( $alex, $tnonce, array( 'project_id' => $p_mine, 'name' => 'E2E proof.png', 'file_id' => $pr_id, 'note' => 'Bigger wordmark' ), $png );
$pv2 = (int) api( $base, $alex, $tnonce, 'GET', "files/$pr_id" )['json']['versions'][0]['id'];
$s2 = api( $base, $alex, $tnonce, 'POST', "files/$pr_id/proofs", array( 'version_id' => $pv2 ) );
check( 200 === $v2['code'] && 201 === $s2['code'] && 2 === $s2['json']['round'], 'staff upload v2 and send it as R2' );
$fresh = api( $base, $maya, $nonce, 'GET', "files/$pr_id/comments?version_id=$pv2" );
check( 200 === $fresh['code'] && 0 === count( $fresh['json']['threads'] ), 'each version has its own comments' );
check( 400 === api( $base, $maya, $nonce, 'POST', 'approvals/' . (int) $s2['json']['id'], array( 'decision' => 'changes_requested', 'note' => '' ) )['code'], 'changes without a note or a pin are refused' );
check( 200 === api( $base, $maya, $nonce, 'POST', 'approvals/' . (int) $s2['json']['id'], array( 'decision' => 'approved' ) )['code'], 'client approves R2' );
$after = http( $maya, 'GET', "$base/portal/project/$p_mine/" );
check( false !== strpos( $after['body'], 'approved E2E-proof.png (R2)' ) && false !== strpos( $after['body'], 'requested changes to E2E-proof.png (R1)' ), 'activity records both rounds' );
$hist = preg_match( '#<details class="history">.*?</details>#s', $after['body'], $hm ) ? $hm[0] : '';
check( false === stripos( $hist, 'proof' ), 'proof rounds stay out of the Scope + Brief history' );
api( $base, $alex, $tnonce, 'DELETE', "files/$pr_id" );
check( 404 === api( $base, $maya, $nonce, 'GET', "files/$pr_id/comments" )['code'], 'comments go with a deleted file' );

echo "== Messages + notifications\n";
$ml = api( $base, $maya, $nonce, 'GET', "projects/$p_mine/messages" );
$staff_p = array_values( array_filter( (array) ( $ml['json']['people'] ?? array() ), static function ( $p ) { return $p['staff']; } ) );
check( 200 === $ml['code'] && $staff_p, 'client opens Messages and sees who can be mentioned' );
$al_id   = (int) ( $staff_p[0]['id'] ?? 0 );
$al_name = (string) ( $staff_p[0]['name'] ?? '' );
check( 404 === api( $base, $sam, $sam_nonce, 'GET', "projects/$p_mine/messages" )['code'], 'other clients cannot read the messages' );
check( 404 === api( $base, $sam, $sam_nonce, 'POST', "projects/$p_mine/messages", array( 'body' => 'hi' ) )['code'], 'other clients cannot post' );
check( 400 === api( $base, $maya, $nonce, 'POST', "projects/$p_mine/messages", array( 'body' => '   ' ) )['code'], 'empty messages are refused' );
$att = $one( $maya, $nonce, array( 'project_id' => $p_mine, 'name' => 'E2E brief.png', 'folder' => 'Messages' ), $png );
$att_id = (int) ( $att['json']['file_id'] ?? 0 );
// Mention every BLKRM person (whoever "alex" is among them gets the bell item).
$all_ids  = array_map( 'intval', array_column( $staff_p, 'id' ) );
$all_tags = implode( ' ', array_map( static function ( $p ) { return '@' . $p['name']; }, $staff_p ) );
$m1 = api( $base, $maya, $nonce, 'POST', "projects/$p_mine/messages", array( 'body' => "Hi $all_tags, brief attached", 'mentions' => array_merge( $all_ids, array( 999999 ) ), 'file_ids' => array( $att_id ) ) );
$m1_row = end( $m1['json']['messages'] );
check( 201 === $m1['code'] && $all_ids === $m1_row['mentions'] && 1 === count( $m1_row['files'] ) && 'E2E-brief.png' === $m1_row['files'][0]['name'], 'client posts with a mention and an attachment' );
$m1_id = (int) $m1['json']['id'];
check( 400 === api( $base, $maya, $nonce, 'POST', "projects/$p_mine/messages", array( 'body' => 'again', 'file_ids' => array( $att_id ) ) )['code'], 'an attachment belongs to one message' );
$att2 = $one( $maya, $nonce, array( 'project_id' => $p_mine, 'name' => 'E2E other.png', 'folder' => 'Messages' ), $png );
check( 400 === api( $base, $alex, $tnonce, 'POST', "projects/$p_mine/messages", array( 'body' => 'x', 'file_ids' => array( (int) $att2['json']['file_id'] ) ) )['code'], 'nobody can attach someone else\'s upload' );
$bell = api( $base, $alex, $tnonce, 'GET', 'notifications' );
$hit  = array_values( array_filter( (array) ( $bell['json']['items'] ?? array() ), static function ( $n ) { return 'mentions' === $n['category'] && false !== strpos( $n['text'], 'brief attached' ); } ) );
check( 200 === $bell['code'] && $hit && ! $hit[0]['read'] && $bell['json']['unread'] >= 1, 'the mentioned person gets a bell notification' );
$mbell = api( $base, $maya, $nonce, 'GET', 'notifications' );
check( ! array_filter( (array) $mbell['json']['items'], static function ( $n ) { return false !== strpos( $n['text'], 'brief attached' ); } ), 'the author is not notified about their own message' );
check( 404 === api( $base, $maya, $nonce, 'POST', 'notifications/' . (int) $hit[0]['id'] . '/read' )['code'], 'nobody can mark someone else\'s notification read' );
api( $base, $alex, $tnonce, 'GET', "projects/$p_mine/messages" );
$bell2 = api( $base, $alex, $tnonce, 'GET', 'notifications' );
$hit2  = array_values( array_filter( (array) $bell2['json']['items'], static function ( $n ) use ( $hit ) { return (int) $n['id'] === (int) $hit[0]['id']; } ) );
check( $hit2 && $hit2[0]['read'], 'opening Messages clears its notifications' );
$m2 = api( $base, $alex, $tnonce, 'POST', "projects/$p_mine/messages", array( 'body' => 'Thanks, on it.' ) );
check( 201 === $m2['code'], 'staff reply' );
check( 403 === api( $base, $maya, $nonce, 'DELETE', 'messages/' . (int) $m2['json']['id'] )['code'], 'clients cannot delete others\' messages' );
check( 200 === api( $base, $maya, $nonce, 'DELETE', "messages/$m1_id" )['code'], 'clients delete their own message' );
$ml2 = api( $base, $maya, $nonce, 'GET', "projects/$p_mine/messages" );
$gone = array_values( array_filter( (array) $ml2['json']['messages'], static function ( $m ) use ( $m1_id ) { return (int) $m['id'] === $m1_id; } ) );
check( $gone && $gone[0]['deleted'] && '' === $gone[0]['body'] && ! $gone[0]['files'], 'a deleted message shows as deleted, without its text or files' );
check( 200 === api( $base, $maya, $nonce, 'GET', "files/$att_id" )['code'], 'its attachment stays in the project files' );
$pr0 = api( $base, $maya, $nonce, 'GET', 'me/notifications' );
check( 200 === $pr0['code'] && true === $pr0['json']['prefs']['messages'], 'email choices default to on' );
$pr1 = api( $base, $maya, $nonce, 'POST', 'me/notifications', array( 'messages' => false ) );
check( 200 === $pr1['code'] && false === $pr1['json']['prefs']['messages'] && true === $pr1['json']['prefs']['mentions'], 'a client switches off message emails' );
api( $base, $maya, $nonce, 'POST', 'me/notifications', array( 'messages' => true ) );
check( 200 === api( $base, $maya, $nonce, 'POST', 'notifications/read' )['code'] && 0 === api( $base, $maya, $nonce, 'GET', 'notifications' )['json']['unread'], 'mark all read' );
$st = http( $maya, 'GET', "$base/portal/settings/" );
check( 200 === $st['code'] && false !== strpos( $st['body'], 'data-blkrm-email-prefs' ), 'the settings page loads' );
$pp = http( $maya, 'GET', "$base/portal/project/$p_mine/" );
check( false !== strpos( $pp['body'], 'data-blkrm-messages' ) && false !== strpos( $pp['body'], 'messages.js' ) && false !== strpos( $pp['body'], 'data-blkrm-bell' ), 'project page has the Messages tab and the bell' );

echo "== Choose your view (staff preview)\n";
list( $vnonce, $vp ) = rest_nonce( $base, $alex, $p_mine );
check( false !== strpos( $vp['body'], 'Choose your view' ) && false === strpos( $vp['body'], 'preview-bar' ), 'staff see the view picker, in BLKRM view' );
$mv = http( $maya, 'GET', "$base/portal/project/$p_mine/" );
check( false === strpos( $mv['body'], 'Choose your view' ), 'clients do not see the view picker' );
$cm = api( $base, $maya, $nonce, 'POST', 'me/view', array( 'org_id' => 0 ) );
check( 403 === $cm['code'], 'clients cannot switch view' );
$sw = api( $base, $alex, $vnonce, 'POST', 'me/view', array( 'org_id' => -1 ) );
check( 200 === $sw['code'], 'staff switch to Client view (last client previewed)' );
$sw1 = api( $base, $alex, $vnonce, 'POST', 'me/view', array( 'org_id' => 1 ) );
check( 200 === $sw1['code'], 'staff pick a client to view as' );
$pv = http( $alex, 'GET', "$base/portal/project/$p_mine/" );
check( 200 === $pv['code'] && false !== strpos( $pv['body'], 'preview-bar' ) && false !== strpos( $pv['body'], 'Patient Welcome Kit' ), 'Client view shows the client\'s project with the preview bar' );
check( false === strpos( $pv['body'], 'wp-admin/admin.php?page=blkrm-portal-projects' ), 'Client view hides staff-only links' );
preg_match( '/"nonce":"([a-f0-9]+)"/', $pv['body'], $m );
$pnonce = $m[1] ?? $vnonce;
$w = api( $base, $alex, $pnonce, 'POST', 'requests', array( 'project_id' => $p_mine, 'title' => 'Should not save', 'body' => 'x' ) );
check( 409 === $w['code'] && 'blkrm_preview' === ( $w['json']['code'] ?? '' ), 'writes are refused in Client view' );
$ov = http( $alex, 'GET', "$base/portal/project/$p_other/" );
check( 302 === $ov['code'] || 200 === $ov['code'], 'opening another client\'s project switches the preview' );
$pf = http( $alex, 'GET', "$base/portal/project/new/" );
check( 302 === $pf['code'], 'Client view has no project editor (redirects)' );
$back = api( $base, $alex, $pnonce, 'POST', 'me/view', array( 'org_id' => 0 ) );
check( 200 === $back['code'], 'staff switch back to BLKRM view' );
$bv = http( $alex, 'GET', "$base/portal/project/$p_mine/" );
check( false === strpos( $bv['body'], 'preview-bar' ), 'BLKRM view restored' );

echo "== Sign out\n";
$home = http( $maya, 'GET', "$base/portal/" );
preg_match( '#href="([^"]*/portal/logout/[^"]*)"#', $home['body'], $m );
$out = http( $maya, 'GET', html_entity_decode( $m[1] ?? '' ) );
$after = http( $maya, 'GET', "$base/portal/" );
check( 302 === $after['code'], 'signed out: portal redirects to login' );
$csrf = http( $alex, 'GET', "$base/portal/logout/" );
$still = http( $alex, 'GET', "$base/portal/" );
check( 200 === $still['code'], 'logout without nonce (CSRF) does not sign out' );

exec( 'rm -rf ' . escapeshellarg( $tmp ) );
echo $fails ? "\n$fails FAILED\n" : "\nALL PASSED\n";
exit( $fails ? 1 : 0 );
