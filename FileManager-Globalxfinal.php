<?php
/**
 * =============================================================================
 *  FileManager GLOBAL edition — a complete file manager in ONE file
 * =============================================================================
 *  Upload · Download · Edit · Delete · Zip · Unzip · Cut/Copy/Paste · Chmod
 *  · Rename · New folder · New file · Browse · Live filter
 *  · GLOBAL filesystem access — the whole disk, every drive
 *  · Fully clickable FULL path bar: click the beginning (drive/root), the end
 *    or ANY middle segment and it goes straight to that directory
 *  · HOME button jumps to the upload directory — the last successful upload
 *    destination is remembered server-side (survives browser restarts);
 *    before any upload it lands on the directory where this very file lives
 *  · OPENS IN THE UPLOAD DIRECTORY by default — not the root: the folder that
 *    received the most recent upload becomes the start location of every new
 *    session (before any upload: the directory where this very file lives)
 *  · CLEAN URLS: the address bar always reads just "FileManager-Globalx.php"
 *    — no ?root=&p= tail, no redirect on open; the current directory is kept
 *    in the session and every move (crumbs, folders, Home, drives, editor)
 *    posts back and lands on the bare URL again; the clickable path bar
 *    still takes you anywhere (root, drive or any middle segment)
 *  · SHIELD protect / unprotect button inside the manager: click PROTECT and
 *    every future open asks for the access key (password gate); click
 *    UNPROTECT and it opens passwordless again — one click each, the switch
 *    is stored server-side in a tiny state file next to this script
 *  · Passwordless by default: with SHIELD down no login page ever appears
 *  · WORKS EVERYWHERE: on hosts where the configured root cannot be opened
 *    (open_basedir, permissions, ACLs — e.g. shared hosting with root='/')
 *    a fallback ladder auto-picks the best folder PHP can really open —
 *    script folder → docroot → cwd → open_basedir dirs → ancestors → tmp —
 *    and the manager runs fully there (browse/upload/edit/zip), no dead end
 *  · REDIRECT-LOOP PROOF: a start/current folder that exists but cannot be
 *    opened (permissions, open_basedir, ACLs) never triggers an endless
 *    redirect chain (ERR_TOO_MANY_REDIRECTS) — the manager falls back to a
 *    readable folder in place, refuses unreadable navigation targets with a
 *    clear message, and a circuit breaker halts any other self-redirect
 *    chain with a recovery page
 *  · HOST-REWRITE PROOF: hosts/plugins that canonicalise URLs (keep adding
 *    ?p=… or redirecting the bare URL) can no longer force the manager into
 *    bouncing forever — the second hit inside a chain renders directly
 *  · ?do=diag — a never-redirecting diagnostic page (build, PHP, session
 *    cookie, roots, default-open folder, readability checks, loop log)
 *  · Centered "Mr.X imunify File Manager" banner + hacker terminal UI
 *    (matrix rain, scanlines, neon glow, monospace everywhere)
 *  · "Go to" box: paste any absolute path (/var/log  or  C:\xampp\htdocs)
 *  · Windows: every local drive (C:, D:, ...) auto-detected & switchable
 *  · Uploads always report the FULL destination path (status + flash)
 * =============================================================================
 */

declare(strict_types=1);
define('FM_BUILD', '2.6-octalfix');   // visible in the status bar + ?do=diag — confirms the replaced file is actually running (OPcache check)
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/* ─────────────────────────── CONFIG ─────────────────────────────── */

$CONFIG = [
    'password_hash'  => '',
    'plain_password' => 'xy',
    'roots'          => [
        'system' => '/',                    // GLOBAL: full filesystem access
    ],
    'default_root'   => 'system',
    'max_edit'       => 2097152,
    'session_name'   => 'fm_sid',
    'idle_timeout'   => 3600,
    'hide_dotfiles'  => false,
    'blocked_ext'    => [],
];

/* ── GLOBAL: on Windows auto-detect every local drive (C:, D:, …) ── */
if ( stripos(PHP_OS, 'WIN') === 0 ) {
    $fm_drives = [];
    foreach ( range('A','Z') as $fm_letter ) {
        $fm_drive = $fm_letter . ':';
        if ( @is_dir($fm_drive . '/') ) { $fm_drives[$fm_drive] = $fm_drive . '/'; }
    }
    $fm_sd = strtoupper(substr((string) realpath(__DIR__), 0, 3));
    $fm_sd = rtrim($fm_sd, '\\');
    if ( '' !== $fm_sd && !isset($fm_drives[$fm_sd]) && @is_dir($fm_sd . '/') ) {
        $fm_drives[$fm_sd] = $fm_sd . '/';
    }
    if ( $fm_drives ) {
        $CONFIG['roots'] = $fm_drives + $CONFIG['roots'];
        if ( isset($fm_drives[$fm_sd]) ) { $CONFIG['default_root'] = $fm_sd; }
    }
    unset($fm_drives, $fm_letter, $fm_drive, $fm_sd);
}

/* ─────────────────────────── UTILS ──────────────────────────────── */

function fm_cfg( string $key, $default = null ) {
    global $CONFIG;
    return array_key_exists( $key, $CONFIG ) ? $CONFIG[$key] : $default;
}

function fm_e( $s ): string {
    return htmlspecialchars( (string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
}

function fm_norm( string $p ): string {
    $p = str_replace( '\\', '/', $p );
    $p = preg_replace( '#/+#', '/', $p );
    $p = $p === null ? '' : $p;
    if ( $p !== '/' && $p !== '' ) {
        $p = rtrim( $p, '/' );
    }
    return $p;
}

function fm_root_id(): string {
    global $FM_ROOT_ID;
    if ( !isset($FM_ROOT_ID) || !is_string($FM_ROOT_ID) || '' === $FM_ROOT_ID ) {
        $FM_ROOT_ID = (string) fm_cfg('default_root', '');
    }
    return $FM_ROOT_ID;
}

function fm_root_list(): array {
    $roots = fm_cfg('roots', []);
    return is_array($roots) ? $roots : [];
}

function fm_dir_openable( string $dir ): bool {
    if ( '' === $dir || !@is_dir($dir) ) return false;
    $h = @opendir($dir);
    if ( false === $h ) return false;
    closedir($h);
    return true;
}

/* ── WORKS EVERYWHERE ladder ─────────────────────────────────────
 * On many real hosts (shared hosting, cPanel/Imunify, hardened php.ini)
 * the configured root — '/' on the GLOBAL edition — cannot be opened by
 * PHP: open_basedir excludes it, the directory is not listable, ACLs
 * deny it. realpath() returns false or opendir() fails and without a
 * replacement the manager would end on the "permission denied" page.
 * The ladder instead picks the best folder PHP can ACTUALLY opendir(),
 * in order of usefulness:
 *   1. this script's own folder
 *   2. the web document root
 *   3. the current working directory
 *   4. every open_basedir entry
 *   5. ancestors of the script folder (nearest first, up to /)
 *   6. temp directories (sys temp, upload tmp, /tmp, Windows temp)
 * The chosen folder becomes the effective base: browse, upload, edit,
 * zip, rename — everything then works inside it, on any host. Cached
 * per request; on hosts where the configured root opens normally the
 * ladder is never consulted (GLOBAL disk access unchanged). */
function fm_ladder_base(): string {
    static $pick = null;
    if ( null !== $pick ) return $pick;
    $here = realpath(__DIR__);
    $ob_list = [];
    $ob = trim((string) ini_get('open_basedir'));
    if ( '' !== $ob ) {
        foreach ( explode(PATH_SEPARATOR, $ob) as $one ) {
            $one = fm_norm(trim($one));
            if ( '' !== $one && '.' !== $one ) $ob_list[] = $one;
        }
    }
    $cands = [];
    if ( false !== $here && '' !== $here ) {
        /* widest open_basedir entry that CONTAINS this script (shortest path
         * first) — on cPanel/Imunify that is the home dir, so the manager
         * opens the whole account like the hosting's own file manager */
        $containing = [];
        foreach ( $ob_list as $one ) {
            if ( fm_inside($here, $one) ) { $containing[] = $one; }
        }
        usort($containing, function ( string $a, string $b ): int { return strlen($a) - strlen($b); });
        foreach ( $containing as $one ) { $cands[] = $one; }
        $cands[] = $here;                     // the script's own folder
    }
    $dr = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    if ( '' !== $dr ) $cands[] = $dr;
    $cwd = @getcwd();
    if ( false !== $cwd && '' !== $cwd ) $cands[] = $cwd;
    foreach ( $ob_list as $one ) { $cands[] = $one; }   // remaining entries
    if ( false !== $here && '' !== $here ) {   // ancestors, nearest first
        $p = $here;
        for ( $i = 0; $i < 40; ++$i ) {
            $par = dirname($p);
            if ( '' === $par || $par === $p ) break;
            $cands[] = $par;
            if ( '/' === $par || preg_match('#^[A-Za-z]:$#', $par) ) break;
            $p = $par;
        }
    }
    foreach ( [ (string) sys_get_temp_dir(), (string) ini_get('upload_tmp_dir'), '/tmp', 'C:\\Windows\\Temp' ] as $t ) {
        if ( '' !== $t ) $cands[] = $t;
    }
    $seen = [];
    foreach ( $cands as $c ) {
        $real = @realpath($c);
        if ( false === $real || '' === $real || isset($seen[$real]) ) continue;
        $seen[$real] = true;
        if ( fm_dir_openable($real) ) { return $pick = fm_norm($real); }
    }
    return $pick = '';
}

function fm_root_real( string $id ): string {
    $roots = fm_root_list();
    if ( !array_key_exists($id, $roots) ) return '';
    $real = @realpath((string) $roots[$id]);          // @: the configured root is commonly OUTSIDE open_basedir on shared hosts — probing it is expected to warn
    $real = (false === $real) ? '' : fm_norm($real);
    if ( '' !== $real && fm_dir_openable($real) ) return $real;
    /* configured base unusable on THIS host (open_basedir / permissions /
     * ACLs) → auto-pick the best folder PHP can really open and run there.
     * No redirect, no dead end: the manager simply works. */
    return fm_ladder_base();
}

function fm_root(): string {
    static $cache = [];
    $id = fm_root_id();
    if ( isset($cache[$id]) ) return $cache[$id];
    return $cache[$id] = fm_root_real($id);
}

function fm_set_root_from_request(): void {
    global $FM_ROOT_ID;
    $requested = (string)($_POST['root'] ?? $_GET['root'] ?? '');
    $roots   = fm_root_list();
    $default = (string) fm_cfg('default_root', '');
    $FM_ROOT_ID = array_key_exists($requested, $roots) ? $requested : $default;
}

function fm_clean_rel( string $rel ): ?string {
    if ( false !== strpos($rel, "\0") ) return null;
    $rel = str_replace('\\', '/', $rel);
    $rel = preg_replace('#/+#', '/', $rel);
    $rel = $rel === null ? '' : $rel;
    $parts = [];
    foreach ( explode('/', $rel) as $seg ) {
        if ( '' === $seg || '.' === $seg ) continue;
        if ( '..' === $seg ) return null;
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function fm_inside( string $path, string $base ): bool {
    if ( $path === $base ) return true;
    if ( '/' === $base ) return 1 === strlen($path) ? false : 0 === strncmp($path, '/', 1);
    return 0 === strncmp($path, $base . '/', strlen($base) + 1);
}

function fm_rel_from( string $abs, string $base ): string {
    if ( $abs === $base ) return '';
    if ( '/' === $base ) return ltrim($abs, '/');
    return 0 === strncmp($abs, $base . '/', strlen($base) + 1)
        ? substr($abs, strlen($base) + 1)
        : '';
}

function fm_initial_rel(): string {
    $base = fm_root();
    $here = realpath(__DIR__);
    if ( false === $here || '' === $base ) return '';
    $here = fm_norm($here);
    if ( !fm_inside($here, $base) ) return '';
    return fm_rel_from($here, $base);
}

function fm_resolve( string $rel, bool $must_exist = true ): ?array {
    $base = fm_root();
    if ( '' === $base ) return null;
    $rel  = fm_clean_rel($rel);
    if ( null === $rel ) return null;
    $abs  = '' === $rel ? $base : ( '/' === $base ? '' : $base ) . '/' . $rel;
    $real = @realpath($abs);                          // @: probed paths may legally sit outside open_basedir (goto box, stored homes)
    if ( false === $real ) {
        if ( $must_exist ) return null;
        $parent = @realpath(dirname($abs));
        if ( false === $parent ) return null;
        $parent = fm_norm($parent);
        if ( !fm_inside($parent, $base) ) return null;
        $target = $parent . '/' . basename($abs);
        return ['abs'=>$target,'rel'=>fm_rel_from($target,$base),'base'=>$base,'exists'=>false];
    }
    $real = fm_norm($real);
    if ( !fm_inside($real, $base) ) return null;
    return ['abs'=>$real,'rel'=>fm_rel_from($real,$base),'base'=>$base,'exists'=>true];
}

function fm_size( int $bytes ): string {
    $units = ['B','KB','MB','GB','TB','PB'];
    $n = (float)$bytes; $i = 0;
    while ( $n >= 1024 && $i < 5 ) { $n /= 1024; ++$i; }
    return ($i > 0 ? number_format($n, $n < 10 ? 2 : 1) : (string)$n) . ' ' . $units[$i];
}

function fm_perm( string $path ): string {
    $p = @fileperms($path);
    return false === $p ? '----' : substr(sprintf('%o', $p), -4);
}

function fm_safe_name( string $name ): ?string {
    $name = str_replace(['/', '\\', "\0"], '', $name);
    $name = preg_replace('/[\x00-\x1F\x7F]+/', '', $name);
    $name = trim((string)$name);
    if ( '' === $name || '.' === $name || '..' === $name ) return null;
    return $name;
}

function fm_blocked( string $name ): bool {
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $bad = (array) fm_cfg('blocked_ext', []);
    return '' !== $ext && in_array($ext, array_map('strtolower', $bad), true);
}

function fm_rmrf( string $path ): bool {
    if ( is_link($path) || is_file($path) ) return @unlink($path);
    if ( !is_dir($path) ) return false;
    $items = @scandir($path);
    if ( false === $items ) return false;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        fm_rmrf($path . '/' . $item);
    }
    return @rmdir($path);
}

function fm_copyr( string $src, string $dst ): bool {
    if ( is_link($src) || !is_dir($src) ) return @copy($src, $dst);
    if ( !@mkdir($dst, 0755) && !is_dir($dst) ) return false;
    $items = @scandir($src);
    if ( false === $items ) return false;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        if ( !fm_copyr($src . '/' . $item, $dst . '/' . $item) ) return false;
    }
    return true;
}

/* ── CHMOD helpers ────────────────────────────────────────────────
 * Plain @chmod() hides the real reason, and on many hardened shared
 * hosts (Imunify/cPanel) chmod() is not restricted — it is REMOVED
 * from PHP entirely via php.ini disable_functions. There a call
 * FATALS with "Call to undefined function chmod()" on PHP 8 and
 * silently returns null on PHP 7, so EVERY internal chmod must go
 * through fm_chmod_quiet() (never throws, never warns). The explicit
 * Apply action uses fm_chmod_one(), which captures the OS reason and
 * fm_chmod_reason() translates the two big causes: the function being
 * disabled by the host and the file being owned by another account
 * (typical for FTP-uploaded files on shared hosting). */
function fm_chmod_disabled(): bool {
    return !function_exists('chmod');
}

/* safe bool wrapper for internal calls (upload/paste): no throw, no warning */
function fm_chmod_quiet( string $abs, int $oct ): bool {
    if ( fm_chmod_disabled() ) return false;
    $ok = false;
    set_error_handler(function (): bool { return true; }, E_WARNING);
    try { $ok = chmod($abs, $oct); }
    catch ( \Throwable $e ) { $ok = false; }          // disable_functions fatal on PHP 8
    finally { restore_error_handler(); }
    return true === $ok;
}

/* returns '' on success, otherwise the captured OS reason */
function fm_chmod_one( string $abs, int $oct ): string {
    if ( fm_chmod_disabled() ) return 'DISABLED: chmod() is not available on this host (php.ini disable_functions)';
    $err = '';
    set_error_handler(function ( int $no, string $msg ) use ( &$err ): bool {
        $err = (string) preg_replace('/^chmod\(\)(:|\s)+/i', '', $msg);
        return true;                       // consume the PHP warning
    }, E_WARNING);
    try { $ok = chmod($abs, $oct); }
    catch ( \Throwable $e ) { $ok = false; $err = 'not callable — ' . $e->getMessage(); }
    finally { restore_error_handler(); }
    return $ok ? '' : ( '' !== $err ? $err : 'chmod failed' );
}

function fm_chmod_reason( string $abs, string $osmsg ): string {
    if ( 0 === stripos($osmsg, 'DISABLED') || false !== stripos($osmsg, 'has been disabled') || false !== stripos($osmsg, 'not callable') ) {
        return 'the host has disabled the chmod() function (php.ini disable_functions) — change permissions with cPanel File Manager, or ask hosting support to enable chmod()';
    }
    $own  = @fileowner($abs);
    $euid = function_exists('posix_geteuid') ? (int) posix_geteuid()
          : (function_exists('getmyuid') ? getmyuid() : null);
    $pname = function_exists('posix_getpwuid')
        ? function ( $uid ): string { $u = @posix_getpwuid((int) $uid); return is_array($u) && isset($u['name']) ? (string) $u['name'] : (string) $uid; }
        : function ( $uid ): string { return (string) $uid; };
    if ( null !== $own && null !== $euid && (int) $own !== (int) $euid ) {
        return $osmsg . ' — file belongs to "' . $pname($own) . '" but PHP runs as "' . $pname($euid)
            . '" (only files owned by PHP can be changed here; use your hosting control panel for the rest)';
    }
    return $osmsg;
}

function fm_collect_tree( string $dir, array &$out ): void {
    $out[] = $dir;
    $items = @scandir($dir);
    if ( false === $items ) return;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        $p = $dir . '/' . $item;
        if ( is_link($p) ) { $out[] = $p; continue; }
        if ( is_dir($p) ) fm_collect_tree($p, $out);
        else $out[] = $p;
    }
}

function fm_dirsize( string $dir ): int {
    $total = 0;
    $items = @scandir($dir);
    if ( false === $items ) return 0;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        $p = $dir . '/' . $item;
        $total += is_dir($p) && !is_link($p) ? fm_dirsize($p) : (int)@filesize($p);
    }
    return $total;
}

function fm_flash( ?string $msg = null, string $type = 'ok' ): ?array {
    if ( null !== $msg ) {
        $_SESSION['fm_flash'] = ['msg'=>$msg,'type'=>$type];
        return null;
    }
    $f = $_SESSION['fm_flash'] ?? null;
    unset($_SESSION['fm_flash']);
    return is_array($f) ? $f : null;
}

function fm_self(): string {
    $name = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '/filemanager.php';
    return str_replace(["\r", "\n"], '', $name);
}

function fm_redirect( string $url ): void {
    /* Circuit breaker: a few self-redirects in a row are normal (POST → GET
     * lands on a rendered page that resets the counter), but a longer chain
     * means something is bouncing back to the bare URL forever — the browser
     * would abort with ERR_TOO_MANY_REDIRECTS. Stop the chain instead and
     * show a recovery page (no redirect). */
    if ( rtrim($url, '?') === fm_self() ) {
        $_SESSION['fm_loops'] = (int)($_SESSION['fm_loops'] ?? 0) + 1;
        if ( (int)$_SESSION['fm_loops'] > 6 ) { fm_loop_break_page(); }
    }
    header('Location: ' . $url);
    exit;
}

/* Recovery page shown instead of an endless redirect chain. Includes the
 * facts needed to find the cause, appends one line to .fm-loop.log next to
 * this script (best effort) and links to the never-redirecting ?do=diag
 * report. */
function fm_loop_break_page(): void {
    $n        = (int)($_SESSION['fm_loops'] ?? 0);
    $_SESSION['fm_loops'] = 0;
    $uri      = (string)($_SERVER['REQUEST_URI'] ?? '?');
    $self     = fm_self();
    $cookie   = isset($_COOKIE[session_name()]) ? 'yes' : 'NO (browser blocking cookies?)';
    $line     = json_encode([
        'at'    => date('c'),
        'uri'   => $uri,
        'self'  => $self,
        'bounces' => $n,
        'cookie'  => $cookie,
        'home'    => (string) fm_state_get('home_abs', ''),
        'protected' => fm_protect_enabled(),
    ]);
    foreach ( [ __DIR__ . '/.fm-loop.log', ( sys_get_temp_dir() ?: '/tmp' ) . '/fm-loop-' . md5(__FILE__) . '.log' ] as $lf ) {
        if ( ( file_exists($lf) && is_writable($lf) ) || ( !file_exists($lf) && is_writable(dirname($lf)) ) ) {
            @file_put_contents($lf, $line . "\n", FILE_APPEND);
            break;
        }
    }
    http_response_code(508);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Redirect loop blocked — Mr.X imunify File Manager</title></head><body'
        . ' style="background:#070a08;color:#39ff14;font-family:ui-monospace,Menlo,Consolas,monospace;padding:44px;line-height:1.8;max-width:860px">';
    echo '<h2 style="letter-spacing:2px;text-shadow:0 0 8px #39ff14">[ MR.X IMUNIFY ] — REDIRECT LOOP BLOCKED</h2>';
    echo '<p>The manager stopped a navigation that kept redirecting back to itself<br>(browser error: <b>ERR_TOO_MANY_REDIRECTS</b>).</p>';
    echo '<table style="border-collapse:collapse;font-size:13px">'
        . '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff">build</td><td>' . fm_e(FM_BUILD) . '</td></tr>'
        . '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff">requested URL</td><td>' . fm_e($uri) . '</td></tr>'
        . '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff">script</td><td>' . fm_e($self) . '</td></tr>'
        . '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff">self-redirects in a row</td><td>' . (int)$n . '</td></tr>'
        . '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff">session cookie received</td><td>' . fm_e($cookie) . '</td></tr>'
        . '</table>';
    echo '<p>Common causes:<br>'
        . '· the start folder is not readable (permissions or open_basedir)<br>'
        . '· the host rewrites / canonicalises URLs (keeps adding <code>?p=…</code> or redirects to another URL form)<br>'
        . '· cookies are blocked, so the session cannot remember anything<br>'
        . '· an old build is still cached (OPcache) — restart PHP / wait a minute after replacing the file</p>';
    echo '<p><a style="color:#00e5ff" href="' . fm_e($self) . '?do=diag">Open diagnostic report</a> &nbsp;·&nbsp; '
        . '<a style="color:#00e5ff" href="' . fm_e($self) . '?do=logout">Reset session &amp; reopen</a></p>';
    echo '<p>If it persists: delete <code>.fm-state.json</code> next to the script (resets the start folder), open the bare script URL<br>'
        . '(<code>' . fm_e($self) . '</code> — without any <code>?…</code> tail) and check <code>.fm-loop.log</code> next to the script.</p>';
    echo '</body></html>';
    exit;
}

/* ?do=diag — environment report on a page that NEVER redirects for ANY
 * input. Safe when protected: while the gate is up and you are not signed
 * in, no filesystem paths are revealed (only PHP/session/host facts). */
function fm_page_diag(): void {
    $_SESSION['fm_loops'] = 0;
    $prot   = fm_protect_enabled();
    $authed = $prot ? fm_authed() : true;
    $cookie = isset($_COOKIE[session_name()]) ? 'yes' : 'NOT received (browser or proxy blocking cookies?)';
    $stf    = fm_state_file();
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html><head><meta charset="utf-8"><title>Diagnostics — Mr.X imunify File Manager</title></head><body'
        . ' style="background:#070a08;color:#39ff14;font-family:ui-monospace,Menlo,Consolas,monospace;padding:44px;line-height:1.8;max-width:900px">';
    echo '<h2 style="letter-spacing:2px;text-shadow:0 0 8px #39ff14">[ MR.X IMUNIFY ] — DIAGNOSTIC REPORT</h2>';
    echo '<p style="color:#8fff88">This page never redirects. It only reports facts — no password hashes are shown.</p>';
    echo '<table style="border-collapse:collapse;font-size:13px">';
    $row = function ( string $k, string $v ): void {
        echo '<tr><td style="padding:2px 18px 2px 0;color:#00e5ff;vertical-align:top">' . fm_e($k) . '</td><td>' . fm_e($v) . '</td></tr>';
    };
    $row('build', FM_BUILD);
    $row('php version', PHP_VERSION . ' · sapi ' . php_sapi_name());
    $row('requested URL', (string)($_SERVER['REQUEST_URI'] ?? '?'));
    $row('script name', fm_self());
    $row('https detected', ( !empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS'] ) || ( ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ) ? 'yes' : 'no' . ( isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? ' (X-Forwarded-Proto: ' . $_SERVER['HTTP_X_FORWARDED_PROTO'] . ')' : '' ));
    $row('host', (string)($_SERVER['HTTP_HOST'] ?? '?'));
    $row('session cookie', $cookie);
    $row('session active', PHP_SESSION_ACTIVE === session_status() ? 'yes' : 'NO');
    $row('shield', $prot ? 'UP (access key required)' : 'down (passwordless)');
    $row('state file', '' === $stf ? 'NONE writable (falls back to session)' : ( $authed ? $stf : 'exists (path hidden while gate is up)' ));
    if ( $authed ) {
        $row('state home (last upload dir)', (string) fm_state_get('home_abs', '(none yet — opens in this script\'s folder)'));
        $row('state protected flag', fm_protect_enabled() ? 'on' : 'off');
        $row('state key hash', '' !== (string) fm_state_get('protect_hash', '') ? 'stored' : ( '' !== (string) fm_cfg('password_hash', '' ) ? 'from config' : 'plain config fallback' ));
        foreach ( fm_root_list() as $rid => $rpath ) {
            $real = fm_root_real((string) $rid);
            $row('root "' . $rid . '"', (string) $rpath . ' → ' . ( '' === $real ? 'realpath FAILED' : $real )
                . ' · dir? ' . ( '' !== $real && @is_dir($real) ? 'yes' : 'NO' )
                . ' · readable? ' . ( '' !== $real && @is_readable($real) ? 'yes' : 'NO' )
                . ' · opendir? ' . ( '' !== $real && false !== @opendir($real) ? 'yes' : 'NO' ));
        }
        $obini = trim((string) ini_get('open_basedir'));
        $row('open_basedir (ini)', '' === $obini ? '(not set — full disk allowed)' : $obini);
        $roots_now = fm_root_list();
        $rid_now   = fm_root_id();
        $cfg_now   = fm_norm((string)($roots_now[$rid_now] ?? ''));
        $eff_now   = fm_root();
        $cfg_open  = '' !== $cfg_now && fm_dir_openable((false !== ( $r = @realpath($cfg_now) )) ? $r : $cfg_now);
        $eff_note  = $cfg_open ? '' : '  ← AUTO-FALLBACK: configured root cannot be opened on this host — the works-everywhere ladder picked the folder above';
        $row('effective base', '' === $eff_now ? 'NONE FOUND — no openable folder on this host (denied page)' : $eff_now . $eff_note);
        $row('effective base writable', '' !== $eff_now && @is_writable($eff_now) ? 'yes (uploads will work)' : 'no (uploads will fail — pick a writable folder inside)');
        /* ── chmod capability — the #1 cause of "permission change failed":
         * chmod() itself removed via php.ini disable_functions, or the file
         * owned by another account. The live probe answers definitively. */
        $dislist = trim((string) ini_get('disable_functions'));
        $row('disable_functions (ini)', '' === $dislist ? '(not set)' : $dislist);
        if ( fm_chmod_disabled() ) {
            $row('chmod() available', 'NO — the host has DISABLED it (php.ini disable_functions). Permission changes cannot work here; use cPanel File Manager or ask support to enable chmod()');
        } else {
            $row('chmod() available', 'yes');
        }
        $fmuid = function_exists('posix_geteuid') ? (int) posix_geteuid() : (function_exists('getmyuid') ? (int) getmyuid() : null);
        $pwname = function_exists('posix_getpwuid')
            ? function ( $uid ): string { $u = @posix_getpwuid((int) $uid); return is_array($u) && isset($u['name']) ? (string) $u['name'] : (string) $uid; }
            : function ( $uid ): string { return (string) $uid; };
        $row('php runs as', null === $fmuid ? 'unknown (posix/getmyuid not available)' : '#' . $fmuid . ' (' . $pwname($fmuid) . ')');
        if ( '' !== $eff_now ) {
            $bown = @fileowner($eff_now);
            $match = ( null !== $fmuid && false !== $bown ) ? ( (int) $bown === $fmuid ? ' — same as PHP user' : ' — DIFFERENT from PHP user' ) : '';
            $row('effective base owner', false === $bown ? 'unknown' : '#' . $bown . ' (' . $pwname($bown) . ')' . $match);
            if ( !fm_chmod_disabled() && @is_writable($eff_now) ) {
                $pf = $eff_now . '/.fm-chmod-probe-' . ( function_exists('getmypid') ? getmypid() : 'x' );
                $probe = 'could not create a probe file in the base';
                if ( @file_put_contents($pf, 'probe') !== false ) {
                    $p0 = substr(sprintf('%o', (int) @fileperms($pf)), -4);
                    $perr = fm_chmod_one($pf, 0666);
                    $p1 = substr(sprintf('%o', (int) @fileperms($pf)), -4);
                    @unlink($pf);
                    $probe = 'probe file ' . $p0 . ' → tried 0666 → now ' . $p1 . ( '' === $perr ? ' · CHMOD WORKS' : ' · FAILED: ' . fm_chmod_reason($pf, $perr) );
                }
                $row('chmod live probe', $probe);
            }
        }
        $h = fm_home_target();
        $row('default open (home target)', ( $h['last'] ? 'last upload dir: ' : 'script folder: ' ) . (string) $h['abs']
            . ( '' !== (string) $h['abs'] ? ' · dir? ' . ( @is_dir((string) $h['abs']) ? 'yes' : 'NO' ) . ' · readable? ' . ( @is_readable((string) $h['abs']) ? 'yes' : 'NO' ) : '' ));
        $sh = fm_script_home();
        $row('HOME button target', 'always this file\'s own folder: ' . (string) $sh['abs'] . ' (root "' . (string) $sh['root'] . '", rel "' . (string) $sh['rel'] . '")'
            . ( (string) $sh['abs'] === fm_norm((string) realpath(__DIR__)) ? '' : '  ← FALLBACK: script folder itself is not browsable on this host' ));
        $row('dotfiles visibility', fm_show_dots() ? 'shown — dot files and dot folders are listed (toggle: Dots button)' : 'hidden — toggle: Dots button');
        $looplog = __DIR__ . '/.fm-loop.log';
        if ( file_exists($looplog) && is_readable($looplog) ) {
            $lines = @file($looplog, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            $row('recent loop events', implode("\n", array_slice((array) $lines, -5)));
        }
    }
    echo '</table>';
    echo '<p style="margin-top:18px"><a style="color:#00e5ff" href="' . fm_e(fm_self()) . '">Open the manager</a></p>';
    echo '</body></html>';
    exit;
}

/* Clean-URL navigation: the current directory is kept in the session and
 * every move bounces back to the bare script name, so the address bar
 * always reads just  FileManager-Globalx.php  (no ?root=&p= tail). */
function fm_go( string $root_id, string $rel, bool $keep_edit = false ): void {
    if ( !$keep_edit ) unset($_SESSION['fm_edit']);
    $_SESSION['fm_cwd'] = ['root'=>$root_id, 'rel'=>$rel];
    fm_redirect(fm_self());
}

function fm_back( string $rel, array $q = [] ): void {
    fm_go( (string)($q['root'] ?? fm_root_id()), $rel );
}

/* ── HOME = the directory where files get uploaded ─────────────────
 * Every successful upload stores its destination here (persisted in the
 * state file, so it survives browser restarts); the default-open landing
 * page then jumps straight back to it (fm_home_target).
 * The HOME button is DIFFERENT: it ALWAYS returns to the directory where
 * this manager file itself is sitting — the file-manager directory — no
 * matter where you are or where uploads landed (fm_script_home). */

function fm_note_home( string $abs, string $rel ): void {
    $h = ['root'=>fm_root_id(), 'rel'=>$rel, 'abs'=>fm_norm($abs)];
    $_SESSION['fm_home'] = $h;
    fm_state_set(['home_root'=>$h['root'], 'home_rel'=>$h['rel'], 'home_abs'=>$h['abs']]);
}

/* ── persistent state file (SHIELD switch + last upload destination) ──
 * A tiny JSON file next to this script keeps two switches across browser
 * restarts: whether SHIELD protection is enabled, and where the most
 * recent upload landed. Falls back to sys_get_temp_dir(), then to the
 * PHP session when nothing on disk is writable. */

function fm_state_file(): string {
    static $f = null;
    if ( null !== $f ) return $f;
    $cands = [
        __DIR__ . '/.fm-state.json',
        ( sys_get_temp_dir() ?: '/tmp' ) . '/fm-state-' . md5(__FILE__) . '.json',
    ];
    foreach ( $cands as $c ) {
        $dir = dirname($c);
        if ( ( file_exists($c) && is_writable($c) ) || ( !file_exists($c) && is_dir($dir) && is_writable($dir) ) ) {
            return $f = $c;
        }
    }
    return $f = '';
}

function fm_state_load(): void {
    global $FM_STATE;
    $f = fm_state_file();
    $FM_STATE = [];
    if ( '' !== $f && file_exists($f) ) {
        $raw = @file_get_contents($f);
        $d   = $raw ? json_decode($raw, true) : null;
        if ( is_array($d) ) $FM_STATE = $d;
    }
    if ( '' === $f && !empty($_SESSION) ) {          // no writable file → session fallback
        foreach ( $_SESSION as $k => $v ) {
            if ( is_string($k) && 0 === strpos($k, 'fm_st_') ) $FM_STATE[substr($k, 6)] = $v;
        }
    }
}

function fm_state_get( string $key, $default = null ) {
    global $FM_STATE;
    return array_key_exists($key, $FM_STATE) ? $FM_STATE[$key] : $default;
}

function fm_state_set( array $patch ): void {
    global $FM_STATE;
    $FM_STATE = array_merge($FM_STATE, $patch);
    $f = fm_state_file();
    if ( '' !== $f ) {
        @file_put_contents($f, json_encode($FM_STATE), LOCK_EX);
    } else {
        foreach ( $patch as $k => $v ) { $_SESSION['fm_st_' . $k] = $v; }
    }
}

/* Resolves the HOME target: the directory that received the most recent
 * upload (state file first, then the session), falling back to the
 * directory where this manager file itself is sitting. */
function fm_home_target(): array {
    $cands = [];
    $s_abs = fm_norm((string) fm_state_get('home_abs', ''));
    if ( '' !== $s_abs ) {
        $cands[] = ['root'=>(string) fm_state_get('home_root',''), 'rel'=>(string) fm_state_get('home_rel',''), 'abs'=>$s_abs];
    }
    $h = $_SESSION['fm_home'] ?? null;
    if ( is_array($h) ) {
        $cands[] = ['root'=>(string)($h['root'] ?? ''), 'rel'=>(string)($h['rel'] ?? ''), 'abs'=>fm_norm((string)($h['abs'] ?? ''))];
    }
    foreach ( $cands as $c ) {
        if ( '' === $c['root'] || !array_key_exists($c['root'], fm_root_list()) ) continue;
        $real = fm_root_real($c['root']);
        if ( '' === $real || '' === $c['abs'] || !@is_dir($c['abs'])
            || !@is_readable($c['abs']) || !fm_inside($c['abs'], $real) ) continue;   // is_readable: never default-open a folder opendir() cannot open
        /* the stored REL must really describe ABS under the CURRENT base —
         * state written while the script lived elsewhere (other host, other
         * folder, other open_basedir) would otherwise resolve its rel to a
         * nonexistent path under the new base and bounce. */
        if ( fm_rel_from($c['abs'], $real) !== (string) $c['rel'] ) continue;
        $c['last'] = true;
        return $c;
    }
    $selfRel = fm_initial_rel();
    $base    = fm_root();
    return ['root'=>fm_root_id(), 'rel'=>$selfRel,
            'abs'=>'' === $base ? '' : ($base . ('' === $selfRel ? '' : '/' . $selfRel)), 'last'=>false];
}

function fm_home_url( array $t ): string {
    return fm_self() . '?root=' . rawurlencode((string)$t['root']) . '&p=' . rawurlencode((string)$t['rel']);
}

function fm_home_info(): array {
    $t = fm_home_target();
    $t['url'] = fm_home_url($t);
    return $t;
}

/* HOME button target: ALWAYS the directory where this manager file itself
 * is sitting — the file-manager directory — from anywhere, regardless of
 * the current folder and regardless of where the last upload landed.
 * Prefers the configured default root, then any other root whose base
 * contains the script folder. Falls back to the ordinary home target when
 * the script folder lies outside every browsable base or cannot be opened
 * on this host (open_basedir): the validated ladder base is used then, so
 * clicking Home can never trigger a redirect loop. */
function fm_script_home(): array {
    $here = fm_norm((string) realpath(__DIR__));   // the file-manager directory
    if ( '' !== $here && fm_dir_openable($here) ) {
        $list  = fm_root_list();
        $order = [ (string) fm_cfg('default_root', '') ];
        foreach ( array_keys($list) as $rid ) {
            if ( !in_array($rid, $order, true) ) $order[] = $rid;
        }
        foreach ( $order as $rid ) {
            if ( '' === $rid || !array_key_exists($rid, $list) ) continue;
            $real = fm_root_real($rid);
            if ( '' === $real || !fm_inside($here, $real) ) continue;   // outside the browsable base → try next root
            return ['root'=>$rid, 'rel'=>fm_rel_from($here, $real), 'abs'=>$here, 'last'=>false];
        }
    }
    return fm_home_target();   // validated fallback — never a trap
}

/* Dotfiles visibility — a RUNTIME toggle (Dots button in the toolbar),
 * persisted in the state file so the choice survives browser restarts and
 * re-logins. Applies to dot files AND dot folders (.htaccess, .git, …).
 * Before the first toggle the configured `hide_dotfiles` decides. */
function fm_show_dots(): bool {
    $v = fm_state_get('show_dots');
    if ( null !== $v ) return (bool) $v;
    return !(bool) fm_cfg('hide_dotfiles', false);
}

/* Current directory of this session (clean-URL navigation). */
function fm_session_cwd(): ?array {
    $c = $_SESSION['fm_cwd'] ?? null;
    if ( !is_array($c) ) return null;
    $rid = (string)($c['root'] ?? '');
    $rel = (string)($c['rel'] ?? '');
    if ( '' === $rid || !array_key_exists($rid, fm_root_list()) ) return null;
    $GLOBALS['FM_ROOT_ID'] = $rid;
    $ctx = fm_resolve($rel, true);
    if ( null === $ctx || !is_dir($ctx['abs']) || !@is_readable($ctx['abs']) ) return null;   // unreadable dir → not a valid cwd
    return ['root'=>$rid, 'rel'=>$ctx['rel']];
}

/* ───────────────────────── SESSION + AUTH ───────────────────────── */

$fm_https = (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS'])
    || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && 'https' === $_SERVER['HTTP_X_FORWARDED_PROTO']);

session_name((string) fm_cfg('session_name', 'fm_sid'));
session_set_cookie_params([
    'lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => (bool)$fm_https,
]);
session_start();
fm_state_load();

function fm_authed(): bool {
    if ( empty($_SESSION['fm_auth']) ) return false;
    $idle = (int) fm_cfg('idle_timeout', 3600);
    if ( $idle > 0 && time() - (int)($_SESSION['fm_seen'] ?? 0) > $idle ) {
        fm_logout(); return false;
    }
    $_SESSION['fm_seen'] = time();
    return true;
}

/* ── SHIELD: optional protection switch ─────────────────────────────
 * OFF (default): the manager opens straight away, no login page at all.
 * ON : every fresh open (new browser session, expired session, after
 *      logout) asks for the access key before anything is shown. */
function fm_protect_enabled(): bool {
    return (bool) fm_state_get('protected', false);
}

function fm_verify_key( string $given ): bool {
    $stHash = (string) fm_state_get('protect_hash', '');
    if ( '' !== $stHash ) return password_verify($given, $stHash);
    $hash = (string) fm_cfg('password_hash', '');
    if ( '' !== $hash ) return password_verify($given, $hash);
    $plain = (string) fm_cfg('plain_password', '');
    return '' !== $plain && hash_equals($plain, $given);
}

function fm_logout(): void {
    $_SESSION = [];
    if ( ini_get('session.use_cookies') ) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], (bool)$p['secure'], (bool)$p['httponly']);
    }
    @session_destroy();
}

function fm_token(): string {
    if ( empty($_SESSION['fm_csrf']) ) {
        $_SESSION['fm_csrf'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['fm_csrf'];
}

function fm_verify_token(): void {
    $sent = (string)($_POST['t'] ?? $_GET['t'] ?? '');
    $have = (string)($_SESSION['fm_csrf'] ?? '');
    if ( '' === $sent || '' === $have || !hash_equals($have, $sent) ) {
        http_response_code(419);
        exit('Security token mismatch. Reload the page and try again.');
    }
}

/* ──────────────────────── LOGIN / LOGOUT ────────────────────────── */

/* never-redirecting diagnostics page (?do=diag) — safe to hit any time,
 * even while a host rewrite loop would bounce every other URL */
if ( 'diag' === ($_GET['do'] ?? '') ) { fm_page_diag(); exit; }

if ( 'logout' === ($_GET['do'] ?? '') ) {
    fm_logout(); fm_redirect(fm_self());
}

if ( 'login' === ($_POST['do'] ?? '') ) {
    $now   = time();
    $tries = (int)($_SESSION['fm_tries'] ?? 0);
    $since = (int)($_SESSION['fm_tries_at'] ?? 0);
    if ( $tries >= 8 && ($now - $since) < 900 ) {
        fm_flash('Too many failed attempts. Wait 15 minutes.', 'err');
        fm_redirect(fm_self());
    }
    $given = (string)($_POST['password'] ?? '');
    if ( '' === (string) fm_state_get('protect_hash', '')
        && '' === (string) fm_cfg('password_hash', '')
        && '' === (string) fm_cfg('plain_password', '') ) {
        fm_flash('No password configured.', 'err'); fm_redirect(fm_self());
    }
    $ok = fm_verify_key($given);
    if ( $ok ) {
        session_regenerate_id(true);
        $_SESSION['fm_auth'] = true;
        $_SESSION['fm_seen'] = time();
        unset($_SESSION['fm_tries'], $_SESSION['fm_tries_at']);
        fm_token();
        fm_redirect(fm_self());   // default open → lands in the last upload directory
    }
    $_SESSION['fm_tries']    = $tries + 1;
    $_SESSION['fm_tries_at'] = $now;
    sleep(1);
    fm_flash('Wrong password.', 'err');
    fm_redirect(fm_self());
}

if ( fm_protect_enabled() && !fm_authed() ) { fm_page_login(); exit; }

if ( 'POST' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') && empty($_POST) && empty($_FILES)
    && !empty($_SERVER['CONTENT_LENGTH']) ) {
    fm_flash('Request too large (post_max_size = ' . ini_get('post_max_size') . ').', 'err');
    fm_redirect(fm_self());
}

/* ──────────────────────────── ROUTING ───────────────────────────── */

fm_set_root_from_request();
$fm_do  = (string)($_POST['do'] ?? '');
$fm_cwd = (string)($_POST['p'] ?? $_GET['p'] ?? '');

/* ── CLEAN URL + DEFAULT OPEN ────────────────────────────────────
 * The address bar always shows just the script name — the current
 * directory lives in the session, never in the URL. A bare open
 * (FileManager-Globalx.php) directly renders — with NO redirect — the
 * last upload directory, or the directory where this very file sits
 * when nothing was uploaded yet. Legacy ?p= / ?root= URLs are adopted
 * and bounced once to the bare URL. */
$fm_explicit = array_key_exists('p', $_GET) || array_key_exists('p', $_POST)
    || isset($_GET['root']) || isset($_POST['root']);
if ( !$fm_explicit ) {
    $fm_scwd = fm_session_cwd();
    if ( null !== $fm_scwd ) {
        $FM_ROOT_ID = $fm_scwd['root'];
        $fm_cwd     = $fm_scwd['rel'];
    } else {
        $fm_home_t = fm_home_target();
        if ( array_key_exists((string) $fm_home_t['root'], fm_root_list()) ) {
            $FM_ROOT_ID = (string) $fm_home_t['root'];
        }
        $fm_cwd = (string) $fm_home_t['rel'];
    }
}

if ( '' !== $fm_do ) {
    fm_verify_token();
    fm_action($fm_do, $fm_cwd);
    exit;
}

if ( isset($_GET['dl']) ) {
    fm_verify_token();
    fm_download((string)($_GET['path'] ?? ''));
    exit;
}

if ( isset($_POST['fm_async_upload']) ) {
    fm_verify_token();
    fm_async_upload();
    exit;
}

/* legacy ?edit= link → remember the file in the session, bounce to bare URL */
if ( isset($_GET['edit']) ) {
    $fm_e = fm_resolve((string)$_GET['edit'], true);
    if ( null !== $fm_e && is_file($fm_e['abs']) ) {
        $_SESSION['fm_edit'] = $fm_e['rel'];
        $fm_dirrel = dirname($fm_e['rel']); $fm_dirrel = '.' === $fm_dirrel ? '' : $fm_dirrel;
        if ( (int)($_SESSION['fm_loops'] ?? 0) > 0 ) {
            /* already inside a redirect chain (host keeps rewriting the URL)
             * → adopt in place and render, never bounce again */
            $_SESSION['fm_loops'] = 0;
            $_SESSION['fm_cwd']   = ['root'=>fm_root_id(), 'rel'=>$fm_dirrel];
            $fm_cwd = $fm_dirrel;
            $fm_ctx = fm_resolve($fm_dirrel, true);
            if ( null === $fm_ctx || !is_dir($fm_ctx['abs']) ) {
                $fm_ctx = ['abs'=>fm_root(),'rel'=>'','base'=>fm_root(),'exists'=>true];
            }
        } else {
            fm_go( fm_root_id(), $fm_dirrel, true );
        }
    } else {
        unset($_SESSION['fm_edit']);
        fm_flash('File not found.', 'err');
        if ( (int)($_SESSION['fm_loops'] ?? 0) === 0 ) { fm_redirect(fm_self()); }
        $_SESSION['fm_loops'] = 0;   // inside a chain → render instead of bouncing
    }
}

$fm_ctx = fm_resolve($fm_cwd, true);

/* legacy ?p= / ?root= on a plain GET → adopt the directory, then show the
 * bare URL (one silent bounce, same directory, nothing else changes).
 * GUARD: if this request is already inside a self-redirect chain — typically
 * because the HOST rewrites / canonicalises the bare URL back to ?p=… —
 * bouncing again would loop forever, so adopt the directory and render
 * right here instead (the address bar then keeps ?p= — harmless). */
if ( null !== $fm_ctx && is_dir($fm_ctx['abs']) && $fm_explicit
    && 'GET' === ($_SERVER['REQUEST_METHOD'] ?? 'GET') ) {
    if ( (int)($_SESSION['fm_loops'] ?? 0) > 0 ) {
        $_SESSION['fm_loops'] = 0;
        $_SESSION['fm_cwd']   = ['root'=>fm_root_id(), 'rel'=>$fm_ctx['rel']];
    } else {
        fm_go( fm_root_id(), $fm_ctx['rel'] );
    }
}

if ( null === $fm_ctx || !is_dir($fm_ctx['abs']) ) {
    unset($_SESSION['fm_cwd']);   // stale session directory → default open again
    fm_flash('That folder does not exist or is not accessible.', 'err');
    if ( (int)($_SESSION['fm_loops'] ?? 0) > 0 ) {
        /* inside a redirect chain → render the default view (home target /
         * script folder) instead of bouncing — a host that re-adds its own
         * query cannot trap the manager in a loop */
        $_SESSION['fm_loops'] = 0;
        $fm_home_t = fm_home_target();
        if ( array_key_exists((string) $fm_home_t['root'], fm_root_list()) ) {
            $FM_ROOT_ID = (string) $fm_home_t['root'];
        }
        $fm_cwd = (string) $fm_home_t['rel'];
        $fm_ctx = fm_resolve($fm_cwd, true);
        if ( null === $fm_ctx || !is_dir($fm_ctx['abs']) ) {
            $fm_ctx = ['abs'=>fm_root(),'rel'=>'','base'=>fm_root(),'exists'=>true];
        }
    } else {
        fm_redirect(fm_self());
    }
}

if ( '' !== (string)($_SESSION['fm_edit'] ?? '') ) {
    fm_page_edit((string)$_SESSION['fm_edit']); exit;
}

fm_page_app($fm_cwd);

/* ═══════════════════════════ ACTIONS ═══════════════════════════════ */

function fm_post_paths(): array {
    $raw = $_POST['paths'] ?? [];
    if ( !is_array($raw) ) return [];
    $out = [];
    foreach ( $raw as $p ) {
        $ctx = fm_resolve((string)$p, true);
        if ( null === $ctx ) continue;
        $out[$ctx['rel']] = $ctx;
    }
    return array_values($out);
}

function fm_zip_add( ZipArchive $zip, string $abs, string $prefix, int &$count ): void {
    $zip->addEmptyDir($prefix);
    $items = @scandir($abs);
    if ( false === $items ) return;
    foreach ( $items as $item ) {
        if ( '.' === $item || '..' === $item ) continue;
        $p = $abs . '/' . $item;
        $e = $prefix . '/' . $item;
        if ( is_dir($p) && !is_link($p) ) fm_zip_add($zip, $p, $e, $count);
        else { $zip->addFile($p, $e); ++$count; }
    }
}

function fm_zip_relative( string $name ): ?string {
    $name = str_replace('\\', '/', $name);
    if ( false !== strpos($name, "\0") || preg_match('#^[a-zA-Z]:#', $name) ) return null;
    $parts = [];
    foreach ( explode('/', $name) as $seg ) {
        if ( '' === $seg || '.' === $seg ) continue;
        if ( '..' === $seg ) return null;
        $parts[] = $seg;
    }
    return implode('/', $parts);
}

function fm_async_upload(): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');

    $rel = (string)($_POST['p'] ?? '');
    $ctx = fm_resolve($rel, true);
    if ( null === $ctx || !is_dir($ctx['abs']) ) {
        echo json_encode(['ok'=>false,'msg'=>'Invalid directory']); exit;
    }
    $dir = $ctx['abs'];

    if ( !is_writable($dir) ) {
        echo json_encode(['ok'=>false,'msg'=>'Directory not writable']); exit;
    }
    if ( empty($_FILES['file']) ) {
        echo json_encode(['ok'=>false,'msg'=>'No file received']); exit;
    }

    $files  = $_FILES['file'];
    $names  = is_array($files['name']) ? $files['name'] : [$files['name']];
    $tmps   = is_array($files['tmp_name']) ? $files['tmp_name'] : [$files['tmp_name']];
    $errs   = is_array($files['error']) ? $files['error'] : [$files['error']];
    $done   = 0; $failed = [];

    foreach ( array_keys($names) as $i ) {
        $orig = (string)$names[$i];
        $tmp  = (string)$tmps[$i];
        $err  = (int)$errs[$i];

        if ( UPLOAD_ERR_OK !== $err || '' === $tmp ) {
            $failed[] = $orig . ' (upload error ' . $err . ')'; continue;
        }
        if ( !is_uploaded_file($tmp) ) {
            $failed[] = $orig . ' (not uploaded file)'; continue;
        }
        $safe = fm_safe_name(basename(str_replace('\\', '/', $orig)));
        if ( null === $safe ) { $failed[] = $orig . ' (invalid name)'; continue; }
        if ( fm_blocked($safe) ) { $failed[] = $safe . ' (blocked type)'; continue; }

        $dest = $dir . '/' . $safe;
        if ( file_exists($dest) ) {
            $info = pathinfo($safe);
            $stem = $info['filename'];
            $ext  = isset($info['extension']) ? '.' . $info['extension'] : '';
            $n = 1;
            while ( file_exists($dir . '/' . $stem . '-' . $n . $ext) ) ++$n;
            $dest = $dir . '/' . $stem . '-' . $n . $ext;
        }

        $ok = false;
        if ( @move_uploaded_file($tmp, $dest) ) {
            fm_chmod_quiet($dest, 0644); $ok = true;   // quiet: chmod may be disabled on the host — never fatal the upload
        } else {
            if ( @copy($tmp, $dest) ) {
                fm_chmod_quiet($dest, 0644); @unlink($tmp); $ok = true;
            } else {
                $data = @file_get_contents($tmp);
                if ( $data !== false && @file_put_contents($dest, $data) !== false ) {
                    fm_chmod_quiet($dest, 0644); @unlink($tmp); $ok = true;
                }
            }
        }
        if ( $ok ) { ++$done; fm_note_home($dir, $ctx['rel']); } else { $failed[] = $safe . ' (move failed)'; }
    }
    $msg = $done . ' file(s) uploaded into ' . $dir . ($failed ? '. Failed: ' . implode('; ', $failed) : '');
    fm_flash($msg, $failed ? ($done ? 'info' : 'err') : 'ok');
    $_SESSION['fm_cwd'] = ['root'=>fm_root_id(), 'rel'=>$ctx['rel']];   // clean URL: reload lands here
    echo json_encode(['ok'=>$done > 0,'done'=>$done,'failed'=>$failed,'path'=>$dir,'msg'=>$msg]);
    exit;
}

function fm_action( string $do, string $cwd ): void {
    $ctx = fm_resolve($cwd, true);
    if ( null === $ctx || !is_dir($ctx['abs']) ) {
        unset($_SESSION['fm_cwd']);
        fm_flash('The current folder is not accessible.', 'err');
        fm_redirect(fm_self());
    }
    $dir = $ctx['abs']; $rel = $ctx['rel'];
    $paths = fm_post_paths(); $errors = []; $done = 0;

    /* ── SHIELD toggle: protect / unprotect ── */
    if ( 'protect' === $do ) {
        if ( fm_protect_enabled() ) { fm_flash('SHIELD is already UP.', 'info'); fm_back($rel); }
        $key = trim((string)($_POST['protect_pw'] ?? ''));
        if ( '' === $key ) $key = (string) fm_cfg('plain_password', '');
        if ( '' === $key && '' === (string) fm_cfg('password_hash', '') ) {
            fm_flash('Type an access key into the Shield box first — none is configured.', 'err'); fm_back($rel);
        }
        fm_state_set([
            'protected'    => true,
            'protect_hash' => '' !== $key ? password_hash($key, PASSWORD_DEFAULT) : '',
        ]);
        fm_flash('SHIELD UP — protection enabled. The access key is now required every time the manager is opened.', 'ok');
        fm_back($rel);
    }
    if ( 'unprotect' === $do ) {
        if ( !fm_protect_enabled() ) { fm_flash('SHIELD is already DOWN — the manager opens passwordless.', 'info'); fm_back($rel); }
        fm_state_set(['protected' => false, 'protect_hash' => '']);
        fm_flash('SHIELD DOWN — protection removed. The manager opens passwordless again.', 'ok');
        fm_back($rel);
    }

    /* ── dotfiles visibility toggle (persisted) ── */
    if ( 'dots' === $do ) {
        $now = !fm_show_dots();
        fm_state_set(['show_dots' => $now]);
        fm_flash($now ? 'Dotfiles and dot-folders are now SHOWN (.htaccess, .git, …).'
                      : 'Dotfiles and dot-folders are now HIDDEN.', 'info');
        fm_back($rel);
    }

    /* ── clean-URL navigation: move to another directory ── */
    if ( 'nav' === $do ) {
        $v   = (string)($_POST['nav_target'] ?? '');
        $sep = strpos($v, '|');
        $rid = ( false === $sep || '' === substr($v, 0, $sep) ) ? fm_root_id() : (string) substr($v, 0, $sep);
        $tgt = ( false === $sep ) ? '' : (string) substr($v, $sep + 1);
        if ( !array_key_exists($rid, fm_root_list()) ) $rid = fm_root_id();
        $GLOBALS['FM_ROOT_ID'] = $rid;
        $ctxN = fm_resolve($tgt, true);
        if ( null === $ctxN || !is_dir($ctxN['abs']) ) {
            fm_flash('That folder does not exist or is not accessible.', 'err');
            fm_go($rid, $rel);
        }
        if ( !@is_readable($ctxN['abs']) ) {   // opendir() would fail → refuse cleanly instead of bouncing forever
            fm_flash('That folder is not readable (permissions?) — staying here.', 'err');
            fm_go($rid, $rel);
        }
        fm_go($rid, $ctxN['rel']);
    }

    /* ── open the built-in editor (file kept in session → clean URL) ── */
    if ( 'editpage' === $do ) {
        $ctxE = fm_resolve((string)($_POST['edit_path'] ?? ''), true);
        if ( null === $ctxE || !is_file($ctxE['abs']) ) {
            fm_flash('File not found.', 'err'); fm_go(fm_root_id(), $rel);
        }
        $_SESSION['fm_edit'] = $ctxE['rel'];
        fm_go(fm_root_id(), $rel, true);
    }

    if ( 'chmod' === $do && !isset($_POST['mode']) && isset($_POST['cmode']) ) {
        $_POST['mode'] = $_POST['cmode'];
    }

    if ( 'goto' === $do ) {
        $raw = trim((string)($_POST['goto_path'] ?? ''));
        if ( '' === $raw ) fm_back($rel);
        $p = str_replace('\\', '/', $raw);
        $first = substr($p, 0, 1);
        $try   = ( '/' === $first || preg_match('#^[a-zA-Z]:#', $p) ) ? $p : $dir . '/' . $p;
        $real  = @realpath($try);                 // @: the goto box may legally point outside open_basedir / outside roots
        if ( false === $real ) {
            fm_flash('Path not found: ' . $raw, 'err'); fm_back($rel);
        }
        $real = fm_norm($real);
        if ( !@is_dir($real) ) {
            $real = fm_norm(dirname($real));
            fm_flash('Target is a file — opened its folder instead.', 'info');
        }
        $troot = null; $trel = '';
        foreach ( fm_root_list() as $rid => $rpath ) {
            $rb = fm_root_real((string) $rid);
            if ( '' !== $rb && fm_inside($real, $rb) ) { $troot = (string) $rid; $trel = fm_rel_from($real, $rb); break; }
        }
        if ( null === $troot ) {
            fm_flash('That path is outside every configured root.', 'err'); fm_back($rel);
        }
        if ( !@is_readable(fm_root_real($troot) . ('' === $trel ? '' : '/' . $trel)) ) {   // unreadable target → refuse cleanly
            fm_flash('That folder is not readable (permissions?) — staying here.', 'err'); fm_back($rel);
        }
        fm_back($trel, ['root' => $troot]);
    }

    if ( 'mkdir' === $do || 'newfile' === $do ) {
        $name = fm_safe_name((string)($_POST['name'] ?? ''));
        if ( null === $name ) { fm_flash('Please enter a valid name.', 'err'); fm_back($rel); }
        $target = $dir . '/' . $name;
        if ( file_exists($target) ) { fm_flash('"' . $name . '" already exists here.', 'err'); fm_back($rel); }
        $ok = 'mkdir' === $do ? @mkdir($target, 0755) : (false !== @file_put_contents($target, ''));
        fm_flash($ok ? ('mkdir' === $do ? 'Folder created: ' . $name : 'File created: ' . $name) : 'Could not create "' . $name . '" (permissions?).', $ok ? 'ok' : 'err');
        fm_back($rel);
    }

    if ( 'save' === $do ) {
        $ctx2 = fm_resolve((string)($_POST['path'] ?? ''), false);
        if ( null === $ctx2 ) { fm_flash('Invalid file path.', 'err'); fm_back($rel); }
        if ( is_dir($ctx2['abs']) ) { fm_flash('That path is a folder.', 'err'); fm_back($rel); }
        if ( fm_blocked($ctx2['abs']) ) { fm_flash('That file type is blocked.', 'err'); fm_back($rel); }
        if ( !is_writable(dirname($ctx2['abs'])) ) { fm_flash('The folder is not writable.', 'err'); fm_back($rel); }
        $body = (string)($_POST['content'] ?? '');
        $n = @file_put_contents($ctx2['abs'], $body);
        clearstatcache(true, $ctx2['abs']);
        fm_flash(false === $n ? 'Could not save the file.' : 'Saved "' . basename($ctx2['abs']) . '" — ' . fm_size((int)$n) . '.', false === $n ? 'err' : 'ok');
        fm_back($rel);
    }

    if ( 'upload' === $do ) {
        if ( empty($_FILES['files']) || empty($_FILES['files']['name']) ) {
            fm_flash('No file was selected.', 'err'); fm_back($rel);
        }
        if ( !is_writable($dir) ) { fm_flash('This folder is not writable.', 'err'); fm_back($rel); }
        $files = $_FILES['files']; $names = (array)$files['name']; $saved = 0; $errs2 = [];
        foreach ( array_keys($names) as $i ) {
            $orig = (string)$files['name'][$i]; $err = (int)$files['error'][$i]; $tmp = (string)$files['tmp_name'][$i];
            if ( UPLOAD_ERR_OK !== $err || '' === $tmp || !is_uploaded_file($tmp) ) {
                $errs2[] = $orig . ': upload error ' . $err; continue;
            }
            $name = fm_safe_name(basename(str_replace('\\', '/', $orig)));
            if ( null === $name ) { $errs2[] = $orig . ': invalid name'; continue; }
            if ( fm_blocked($name) ) { $errs2[] = $name . ': blocked type'; continue; }
            $target = $dir . '/' . $name;
            if ( file_exists($target) ) {
                $info = pathinfo($name); $stem = $info['filename']; $ext = isset($info['extension']) ? '.' . $info['extension'] : ''; $n = 1;
                while ( file_exists($dir . '/' . $stem . '-' . $n . $ext) ) ++$n;
                $target = $dir . '/' . $stem . '-' . $n . $ext;
            }
            $ok = false;
            if ( @move_uploaded_file($tmp, $target) ) { fm_chmod_quiet($target, 0644); $ok = true; }
            elseif ( @copy($tmp, $target) ) { fm_chmod_quiet($target, 0644); @unlink($tmp); $ok = true; }
            else {
                $data = @file_get_contents($tmp);
                if ( $data !== false && @file_put_contents($target, $data) !== false ) { fm_chmod_quiet($target, 0644); $ok = true; }
            }
            if ( $ok ) { ++$saved; fm_note_home($dir, $rel); } else { $errs2[] = $name . ': move failed'; }
        }
        $msg = $saved . ' file' . (1 === $saved ? '' : 's') . ' uploaded into ' . $dir . '.';
        if ( $errs2 ) $msg .= ' Failed: ' . implode('; ', array_slice($errs2, 0, 4));
        fm_flash($msg, $errs2 ? ($saved ? 'info' : 'err') : 'ok');
        fm_back($rel);
    }

    if ( 'delete' === $do ) {
        if ( !$paths ) { fm_flash('Nothing selected.', 'err'); fm_back($rel); }
        foreach ( $paths as $p ) {
            if ( $p['abs'] === fm_root() ) { $errors[] = 'refusing to delete root'; continue; }
            if ( fm_rmrf($p['abs']) ) ++$done; else $errors[] = basename($p['abs']) . ': delete failed';
        }
        $msg = $done . ' item' . (1 === $done ? '' : 's') . ' deleted.';
        if ( $errors ) $msg .= ' ' . implode('; ', array_slice($errors, 0, 4));
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($rel);
    }

    if ( 'rename' === $do ) {
        $one = $paths[0] ?? null;
        if ( null === $one ) { fm_flash('Select one item to rename.', 'err'); fm_back($rel); }
        if ( $one['abs'] === fm_root() ) { fm_flash('Root cannot be renamed.', 'err'); fm_back($rel); }
        $raw  = (string)($_POST['newname'] ?? ($_POST['name'] ?? ''));
        $name = fm_safe_name($raw);
        if ( null === $name ) { fm_flash('Enter a new name.', 'err'); fm_back($rel); }
        $dest = dirname($one['abs']) . '/' . $name;
        if ( !fm_inside(fm_norm($dest), fm_root()) ) { fm_flash('Invalid destination.', 'err'); fm_back($rel); }
        if ( $dest === $one['abs'] ) fm_back($rel);
        if ( file_exists($dest) ) { fm_flash('"' . $name . '" already exists.', 'err'); fm_back($rel); }
        $ok = @rename($one['abs'], $dest);
        fm_flash($ok ? 'Renamed to "' . $name . '".' : 'Rename failed.', $ok ? 'ok' : 'err');
        fm_back($rel);
    }

    if ( 'chmod' === $do ) {
        if ( !$paths ) { fm_flash('Nothing selected.', 'err'); fm_back($rel); }
        /* cmode beats mode: the toolbar form always carries an unrelated hidden
         * mode field (clipboard move/copy). When the browser posts BOTH, the
         * clipboard value ("move"/"copy") must never be mistaken for the octal
         * mode the user typed — that exact collision made every chmod from the
         * real UI flash "Enter an octal mode" while 644 sat in the box. */
        $rawC = $_POST['cmode'] ?? ($_POST['mode'] ?? '');
        $raw  = trim(is_string($rawC) ? $rawC : '');
        $raw  = strtr($raw, [   // full-width / Arabic / Persian / Bengali digit keys → ASCII
            '０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9',
        ]);
        $mode = ltrim(preg_replace('/[^0-7]/', '', $raw), '0');
        if ( strlen($mode) < 3 || strlen($mode) > 4 ) {
            $typed = substr(preg_replace('/[^ -~]/', '', $raw), 0, 24);   // printable-ASCII echo of what arrived
            $hint  = '' !== $typed ? ' You typed "' . $typed . '".' : ' The Chmod box was empty.';
            fm_flash('Enter an octal mode — 3-4 digits using only 0-7, e.g. 644 or 755.' . $hint, 'err');
            fm_back($rel);
        }
        $oct  = (int) octdec($mode);
        $rec  = !empty($_POST['crec']);
        $targets = [];
        foreach ( $paths as $p ) {
            if ( $rec && is_dir($p['abs']) && !is_link($p['abs']) ) {
                fm_collect_tree($p['abs'], $targets);   // top dir first, contents after
            } else {
                $targets[] = $p['abs'];
            }
        }
        $targets = array_values(array_unique($targets));
        if ( $rec ) $targets = array_reverse($targets);   // children before parents: a 000 parent never blocks the rest
        $done = 0; $errors = []; $extra = 0;
        foreach ( $targets as $t ) {
            $err = fm_chmod_one($t, $oct);
            if ( '' === $err ) { ++$done; continue; }
            if ( count($errors) < 3 ) { $errors[] = basename($t) . ': ' . fm_chmod_reason($t, $err); }
            else { ++$extra; }
        }
        $msg = $done . ' item' . (1 === $done && !$rec ? '' : 's') . ( $rec ? ' (with contents)' : '' ) . ' set to ' . $mode . '.';
        if ( $extra > 0 ) $errors[] = '+' . $extra . ' more';
        if ( $errors ) $msg .= ' Failed: ' . implode('; ', $errors);
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($rel);
    }

    if ( 'paste' === $do ) {
        $clip = $_SESSION['fm_clip'] ?? null; $mode = 'copy';
        if ( is_array($clip) && !empty($clip['paths']) ) {
            $paths = [];
            foreach ( (array)$clip['paths'] as $cliprel ) {
                $c = fm_resolve((string)$cliprel, true);
                if ( null !== $c ) $paths[] = $c;
            }
            $mode = ('copy' === ($clip['mode'] ?? '')) ? 'copy' : 'move';
        }
        if ( !$paths ) { fm_flash('Clipboard is empty.', 'err'); fm_back($rel); }
        if ( !is_writable($dir) ) { fm_flash('Folder not writable.', 'err'); fm_back($rel); }
        foreach ( $paths as $p ) {
            if ( $p['abs'] === fm_root() ) { $errors[] = 'cannot move root'; continue; }
            $target = $dir . '/' . basename($p['abs']);
            if ( $p['abs'] === $target ) { $errors[] = basename($p['abs']) . ': already here'; continue; }
            if ( is_dir($p['abs']) && fm_inside($dir, $p['abs']) ) { $errors[] = basename($p['abs']) . ': cannot move inside itself'; continue; }
            if ( file_exists($target) ) { $errors[] = basename($p['abs']) . ': already exists here'; continue; }
            $ok = 'copy' === $mode ? fm_copyr($p['abs'], $target) : @rename($p['abs'], $target);
            if ( $ok ) ++$done; else $errors[] = basename($p['abs']) . ': ' . $mode . ' failed';
        }
        $msg = $done . ' item' . (1 === $done ? '' : 's') . ('copy' === $mode ? ' copied.' : ' moved.');
        if ( $errors ) $msg .= ' ' . implode('; ', array_slice($errors, 0, 4));
        if ( !$errors ) unset($_SESSION['fm_clip']);
        fm_flash($msg, $errors ? ($done ? 'info' : 'err') : 'ok');
        fm_back($rel);
    }

    if ( 'setclip' === $do ) {
        if ( !$paths ) { fm_flash('Select at least one item.', 'err'); fm_back($rel); }
        $rels = [];
        foreach ( $paths as $p ) $rels[] = $p['rel'];
        $_SESSION['fm_clip'] = ['paths'=>$rels,'mode'=>('copy' === ($_POST['clipmode'] ?? ($_POST['mode'] ?? ''))) ? 'copy' : 'move'];
        fm_flash(count($rels) . ' item' . (1 === count($rels) ? '' : 's') . ' ready — go to target folder and Paste.', 'info');
        fm_back($rel);
    }

    if ( 'zip' === $do ) {
        if ( !class_exists('ZipArchive') ) { fm_flash('PHP zip extension not installed.', 'err'); fm_back($rel); }
        if ( !$paths ) { fm_flash('Select what to compress.', 'err'); fm_back($rel); }
        $name = fm_safe_name((string)($_POST['name'] ?? 'archive.zip')) ?? 'archive.zip';
        if ( !preg_match('/\.zip$/i', $name) ) $name .= '.zip';
        $archive = $dir . '/' . $name;
        if ( file_exists($archive) ) { fm_flash('"' . $name . '" already exists.', 'err'); fm_back($rel); }
        $zip = new ZipArchive();
        if ( true !== $zip->open($archive, ZipArchive::CREATE) ) { fm_flash('Could not create archive.', 'err'); fm_back($rel); }
        $count = 0;
        foreach ( $paths as $p ) {
            if ( is_dir($p['abs']) ) fm_zip_add($zip, $p['abs'], basename($p['abs']), $count);
            else { $zip->addFile($p['abs'], basename($p['abs'])); ++$count; }
        }
        $zip->close();
        if ( 0 === $count ) { @unlink($archive); fm_flash('Nothing to compress.', 'err'); fm_back($rel); }
        fm_flash('Created ' . $name . ' — ' . $count . ' file' . (1 === $count ? '' : 's') . ', ' . fm_size((int)filesize($archive)) . '.', 'ok');
        fm_back($rel);
    }

    if ( 'unzip' === $do ) {
        if ( !class_exists('ZipArchive') ) { fm_flash('PHP zip extension not installed.', 'err'); fm_back($rel); }
        $one = $paths[0] ?? null;
        if ( null === $one || !is_file($one['abs']) ) { fm_flash('Select one .zip file.', 'err'); fm_back($rel); }
        $zip = new ZipArchive();
        if ( true !== $zip->open($one['abs']) ) { fm_flash('Not a readable zip archive.', 'err'); fm_back($rel); }
        $base = fm_norm($dir); $written = 0; $skipped = 0;
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $entry = $zip->getNameIndex($i);
            if ( false === $entry || '' === $entry ) { ++$skipped; continue; }
            $clean = fm_zip_relative((string)$entry);
            if ( null === $clean ) { ++$skipped; continue; }
            $target = '' === $clean ? $base : $base . '/' . $clean;
            if ( '/' === substr((string)$entry, -1) ) { @mkdir($target, 0755, true); continue; }
            $parent = realpath(dirname($target));
            if ( false === $parent ) { @mkdir(dirname($target), 0755, true); $parent = realpath(dirname($target)); }
            if ( false === $parent || !fm_inside(fm_norm($parent), $base) ) { ++$skipped; continue; }
            $final = fm_norm($parent) . '/' . basename($clean);
            $in = $zip->getStream((string)$entry);
            if ( !$in ) { ++$skipped; continue; }
            $out = @fopen($final, 'wb');
            if ( !$out ) { fclose($in); ++$skipped; continue; }
            stream_copy_to_stream($in, $out); fclose($in); fclose($out); ++$written;
        }
        $zip->close();
        $msg = 'Extracted ' . $written . ' file' . (1 === $written ? '' : 's') . '.';
        if ( $skipped ) $msg .= ' ' . $skipped . ' unsafe entries skipped.';
        fm_flash($msg, $written ? 'ok' : 'err');
        fm_back($rel);
    }

    fm_flash('Unknown action.', 'err'); fm_back($rel);
}

/* ═══════════════════════════ DOWNLOAD ══════════════════════════════ */

function fm_download( string $path ): void {
    $ctx = fm_resolve($path, true);
    if ( null === $ctx || !is_file($ctx['abs']) || !is_readable($ctx['abs']) ) {
        http_response_code(404); exit('File not found or not readable.');
    }
    $name = basename($ctx['abs']); $size = (int)filesize($ctx['abs']);
    while ( ob_get_level() > 0 ) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . $size);
    header('Content-Transfer-Encoding: binary');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    $fp = fopen($ctx['abs'], 'rb');
    if ( false !== $fp ) { while ( !feof($fp) ) { echo fread($fp, 65536); flush(); } fclose($fp); }
    exit;
}

/* ═══════════════════════════ ICONS ══════════════════════════════ */

function fm_icon( string $name ): string {
    $paths = [
        'folder'   => '<path d="M3 6a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6z"/>',
        'file'     => '<path d="M6 2h8l6 6v14H6z"/><path d="M14 2v6h6"/>',
        'zip'      => '<rect x="4" y="3" width="16" height="18" rx="2"/><path d="M12 3v3M12 9v2M12 14v2"/>',
        'code'     => '<path d="M9 18l-6-6 6-6M15 6l6 6-6 6"/>',
        'image'    => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="9" cy="10" r="2"/><path d="M21 17l-5-5-4 4"/>',
        'up'       => '<path d="M12 19V5M5 12l7-7 7 7"/>',
        'download' => '<path d="M12 3v12M7 11l5 5 5-5"/><path d="M5 21h14"/>',
        'upload'   => '<path d="M12 21V9M7 13l5-5 5 5"/><path d="M5 3h14"/>',
        'edit'     => '<path d="M12 20h9"/><path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4z"/>',
        'trash'    => '<path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15"/>',
        'lock'     => '<rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/>',
        'scissors' => '<circle cx="6" cy="6" r="3"/><circle cx="6" cy="18" r="3"/><path d="M20 4L8.1 15.9M20 20L8.1 8.1"/>',
        'copy'     => '<rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15V5a2 2 0 0 1 2-2h10"/>',
        'paste'    => '<rect x="6" y="4" width="12" height="17" rx="2"/><path d="M9 4V2h6v2"/><path d="M9 12h6M9 16h6"/>',
        'archive'  => '<rect x="3" y="4" width="18" height="5" rx="1"/><path d="M5 9v11h14V9"/><path d="M10 13h4"/>',
        'plus'     => '<path d="M12 5v14M5 12h14"/>',
        'logout'   => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="M16 17l5-5-5-5M21 12H9"/>',
        'save'     => '<path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"/><path d="M17 21v-8H7v8M7 3v5h8"/>',
        'back'     => '<path d="M19 12H5M12 19l-7-7 7-7"/>',
        'home'     => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
        'filter'   => '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
        'eye'      => '<path d="M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z"/><circle cx="12" cy="12" r="3"/>',
        'eyeoff'   => '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 19c-7 0-11-7-11-7a19.79 19.79 0 0 1 5.06-6.94M9.9 4.24A9.12 9.12 0 0 1 12 5c7 0 11 7 11 7a19.79 19.79 0 0 1-3.22 4.31"/><path d="M1 1l22 22"/>',
        'unlock'   => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 9.9-1"/>',
    ];
    $d = $paths[$name] ?? $paths['file'];
    return '<svg class="i" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $d . '</svg>';
}

/* ═══════════════════════════ BANNER ════════════════════════════════ */

function fm_banner( string $sub ): void {
?>
<header class="banner" role="banner">
    <span class="cnr tl"></span><span class="cnr tr"></span><span class="cnr bl"></span><span class="cnr br"></span>
    <div class="tag">// G L O B A L&nbsp;&nbsp;E D I T I O N //</div>
    <div class="banner-line"><h1 id="banner-title" data-text="Mr.X imunify File Manager">Mr.X imunify File Manager</h1><span class="banner-cursor" aria-hidden="true"></span></div>
    <div class="banner-sub"><?php echo $sub; ?></div>
</header>
<?php
}

/* ═══════════════════════════ HEAD / FOOT ════════════════════════════ */

function fm_head( string $title, bool $in_app = true ): void {
    $_SESSION['fm_loops'] = 0;   // a real page is rendering → self-redirect chain is healthy again
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo fm_e($title); ?></title>
<style>
:root{
    --bg:#030807; --bg2:#04100b;
    --panel:rgba(7,21,17,.9); --panel2:#0a1c15;
    --ink:#d6ffe6; --muted:#5f9c80; --line:#12402f;
    --brand:#00ff9c; --brand-d:#00cf7e; --brand-bg:rgba(0,255,156,.09);
    --cyan:#00e5ff; --cyan-bg:rgba(0,229,255,.08);
    --ok:#39ff88; --ok-bg:rgba(57,255,136,.09);
    --err:#ff5470; --err-bg:rgba(255,84,112,.09);
    --warn:#ffc857; --warn-bg:rgba(255,200,87,.09);
    --accent:#00e5ff;
    --shadow:0 6px 24px rgba(0,0,0,.55),0 0 0 1px rgba(0,255,156,.05);
    --r:6px;
    --mono:ui-monospace,'Cascadia Mono','JetBrains Mono',SFMono-Regular,Menlo,Consolas,'Liberation Mono',monospace;
}
*{box-sizing:border-box}
html{scrollbar-color:#1f6a44 #04100b}
body{margin:0;background:var(--bg);color:var(--ink);font:13px/1.55 var(--mono)}
body::before{content:'';position:fixed;inset:0;z-index:0;pointer-events:none;
    background:radial-gradient(1100px 700px at 50% -12%,#0a2c1f 0%,var(--bg) 62%),
        linear-gradient(rgba(0,255,156,.04) 1px,transparent 1px),
        linear-gradient(90deg,rgba(0,255,156,.04) 1px,transparent 1px);
    background-size:100% 100%,36px 36px,36px 36px;
    -webkit-mask-image:radial-gradient(ellipse 95% 75% at 50% 0%,#000 25%,transparent 80%);
    mask-image:radial-gradient(ellipse 95% 75% at 50% 0%,#000 25%,transparent 80%)}
body::after{content:'';position:fixed;inset:0;z-index:90;pointer-events:none;opacity:.45;
    background:repeating-linear-gradient(0deg,transparent 0 2px,rgba(0,0,0,.11) 2px 3px)}
body>*:not(#matrix){position:relative;z-index:1}
#matrix{position:fixed;inset:0;z-index:0;opacity:.12;pointer-events:none}
::selection{background:rgba(0,255,156,.35);color:#eafff3}
::-webkit-scrollbar{width:10px;height:10px}
::-webkit-scrollbar-track{background:#04100b}
::-webkit-scrollbar-thumb{background:#17492f;border-radius:5px;border:2px solid #04100b}
::-webkit-scrollbar-thumb:hover{background:#1f6a44}
a{color:var(--brand);text-decoration:none}
a:hover{color:#baffdc;text-shadow:0 0 8px rgba(0,255,156,.55);text-decoration:none}
.i{width:15px;height:15px;vertical-align:-2px;flex:0 0 auto}
.wrap{max-width:1300px;margin:0 auto;padding:14px 16px 60px}
/* ── Mr.X banner ── */
.banner{position:relative;text-align:center;margin:10px auto 16px;padding:16px 18px 13px;max-width:860px;
    border:1px solid rgba(0,255,156,.30);border-radius:10px;
    background:linear-gradient(180deg,rgba(0,255,156,.08),rgba(0,255,156,.015) 60%,transparent);
    box-shadow:0 0 26px rgba(0,255,156,.10),inset 0 0 70px rgba(0,255,156,.05)}
.banner::before{content:'';position:absolute;inset:5px;border:1px dashed rgba(0,255,156,.16);border-radius:7px;pointer-events:none}
.banner .cnr{position:absolute;width:14px;height:14px;border:2px solid var(--brand);opacity:.85;filter:drop-shadow(0 0 4px rgba(0,255,156,.7))}
.banner .cnr.tl{top:-2px;left:-2px;border-right:0;border-bottom:0;border-radius:10px 0 0 0}
.banner .cnr.tr{top:-2px;right:-2px;border-left:0;border-bottom:0;border-radius:0 10px 0 0}
.banner .cnr.bl{bottom:-2px;left:-2px;border-right:0;border-top:0;border-radius:0 0 0 10px}
.banner .cnr.br{bottom:-2px;right:-2px;border-left:0;border-top:0;border-radius:0 0 10px 0}
.banner .tag{font-size:10px;letter-spacing:.42em;color:var(--cyan);text-shadow:0 0 10px rgba(0,229,255,.55);margin-bottom:6px;white-space:nowrap}
.banner-line{display:flex;align-items:center;justify-content:center;gap:8px}
.banner h1{margin:0;font-size:25px;font-weight:800;letter-spacing:.05em;color:#ecfff4;
    text-shadow:0 0 6px rgba(0,255,156,.7),0 0 26px rgba(0,255,156,.38)}
.banner h1 .hl{color:var(--brand)}
.banner-cursor{width:11px;height:22px;background:var(--brand);box-shadow:0 0 10px rgba(0,255,156,.85);animation:blink 1.05s steps(1) infinite;flex:0 0 auto}
@keyframes blink{50%{opacity:0}}
.banner-sub{margin-top:7px;font-size:11px;color:var(--muted);letter-spacing:.06em;overflow-wrap:anywhere}
.banner-sub b{color:var(--brand);font-weight:600}
.banner-sub .grn{color:var(--ok)}
@media (prefers-reduced-motion:reduce){.banner-cursor,.login-caret{animation:none}}
/* ── login ── */
.login-card{max-width:400px;margin:26px auto;background:rgba(7,21,17,.92);border:1px solid rgba(0,255,156,.25);border-radius:10px;box-shadow:var(--shadow),0 0 30px rgba(0,255,156,.07);padding:26px 26px 24px;position:relative;overflow:hidden}
.login-prompt{font-size:12.5px;color:var(--ok);margin:0 0 4px;text-shadow:0 0 6px rgba(57,255,136,.4)}
.login-prompt .dim{color:var(--muted)}
.login-caret{color:var(--brand);animation:blink 1s steps(1) infinite;margin-left:2px;font-weight:700}
.login-card .sub{color:var(--muted);font-size:11.5px;margin:0 0 18px;letter-spacing:.04em}
label.lb{display:block;font-size:10.5px;font-weight:700;letter-spacing:.14em;color:var(--muted);margin:0 0 6px;text-transform:uppercase}
input[type=password],input[type=text],select{
    width:100%;padding:8px 11px;border:1px solid var(--line);border-radius:var(--r);
    font:inherit;background:rgba(3,10,8,.85);color:var(--ink);transition:border .2s,box-shadow .2s;caret-color:var(--brand)}
input[type=password]:focus,input[type=text]:focus{outline:none;border-color:var(--brand);box-shadow:0 0 0 1px rgba(0,255,156,.3),0 0 14px rgba(0,255,156,.18)}
.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 12px;border:1px solid var(--line);
     background:rgba(10,28,21,.9);color:var(--ink);border-radius:var(--r);font:700 11.5px/1 var(--mono);letter-spacing:.08em;text-transform:uppercase;cursor:pointer;white-space:nowrap;transition:background .15s,border .15s,box-shadow .15s,color .15s}
.btn:hover{background:rgba(0,255,156,.10);border-color:var(--brand);color:#eafff3;box-shadow:0 0 12px rgba(0,255,156,.22);text-decoration:none}
.btn-p{background:linear-gradient(180deg,rgba(0,255,156,.18),rgba(0,255,156,.07));border-color:var(--brand);color:#eafff3;box-shadow:0 0 14px rgba(0,255,156,.2)}
.btn-p:hover{background:rgba(0,255,156,.22);border-color:#baffdc;box-shadow:0 0 18px rgba(0,255,156,.3)}
.btn-d{color:var(--err);border-color:rgba(255,84,112,.35)}
.btn-d:hover{background:var(--err-bg);border-color:var(--err);box-shadow:0 0 12px rgba(255,84,112,.25)}
.btn-sm{padding:5px 10px;font-size:11px}
.btn:disabled{opacity:.4;cursor:not-allowed}
.btn-w{width:100%;justify-content:center;padding:10px}
.flash{border-radius:var(--r);padding:9px 14px;margin:0 0 12px;font-size:12.5px;display:flex;gap:9px;align-items:flex-start;border:1px solid}
.flash::before{font-weight:700;letter-spacing:.05em;flex:0 0 auto}
.flash.ok{background:var(--ok-bg);border-color:rgba(57,255,136,.35);color:var(--ok)}
.flash.ok::before{content:'[ OK ]'}
.flash.err{background:var(--err-bg);border-color:rgba(255,84,112,.35);color:var(--err)}
.flash.err::before{content:'[ FAIL ]'}
.flash.info{background:var(--warn-bg);border-color:rgba(255,200,87,.35);color:var(--warn)}
.flash.info::before{content:'[ INFO ]'}
.topbar{display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px}
.topbar h1{font-size:16px;margin:0;display:flex;align-items:center;gap:8px;font-weight:700;letter-spacing:.02em;color:#ecfff4;text-shadow:0 0 10px rgba(0,255,156,.3)}
.topbar h1 .accent{color:var(--brand)}
.topbar .grow{flex:1 1 auto}
.term-chip{display:inline-flex;align-items:center;gap:2px;font-size:11.5px;color:var(--ok);background:rgba(3,12,9,.85);border:1px solid var(--line);border-radius:var(--r);padding:6px 11px;max-width:58vw;overflow:hidden;white-space:nowrap;text-shadow:0 0 6px rgba(57,255,136,.35)}
.term-chip .u{color:var(--cyan)}
.term-chip .p{color:var(--muted);overflow:hidden;text-overflow:ellipsis;direction:rtl;text-align:left;flex:0 1 auto}
.pill{font-size:10.5px;font-weight:700;background:var(--brand-bg);color:var(--brand);border-radius:999px;padding:3px 10px;border:1px solid rgba(0,255,156,.3);letter-spacing:.12em;text-transform:uppercase;text-shadow:0 0 6px rgba(0,255,156,.5)}
.pill-warn{background:var(--warn-bg);color:var(--warn);border-color:rgba(255,200,87,.32);text-shadow:0 0 6px rgba(255,200,87,.5)}
.chip.prot-on{color:var(--warn);background:rgba(255,200,87,.1)}
.chip.prot-off{color:var(--ok);background:rgba(57,255,136,.08)}
/* ── clean-URL navigation: crumbs/folders are real buttons, URL stays bare ── */
.navlink{background:none;border:0;padding:0;margin:0;font:inherit;color:var(--brand);cursor:pointer;text-decoration:none}
.navlink:hover{color:#baffdc;text-shadow:0 0 8px rgba(0,255,156,.55)}
button.crumb-link,button.dchip,button.home-chip,button.act{cursor:pointer}
button.crumb-link{line-height:1.5}
.nm button.navlink{font-weight:500;word-break:break-word}
.inlineform{display:inline;margin:0}
/* ── breadcrumb ── */
.bread{display:flex;flex-wrap:wrap;align-items:center;gap:0;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:10px 13px;margin-bottom:11px;box-shadow:var(--shadow);font-size:12.5px;font-family:var(--mono)}
.bread .crumbs{display:flex;flex-wrap:wrap;align-items:center;gap:0;width:100%}
.bread .crumb-seg{display:flex;align-items:center}
.bread .crumb-link{color:var(--brand);padding:3px 7px;border-radius:4px;transition:background .15s,box-shadow .15s;cursor:pointer;text-decoration:none}
.bread .crumb-link:hover{background:var(--brand-bg);text-decoration:none;box-shadow:inset 0 0 0 1px rgba(0,255,156,.25)}
.bread .crumb-link.current{color:#ecfff4;font-weight:700;text-shadow:0 0 8px rgba(0,255,156,.45)}
.bread .crumb-link.current:hover{background:var(--brand-bg)}
.bread .sep{color:#2a6b4d;padding:0 1px}
.home-chip{display:inline-flex;align-items:center;gap:5px;font-size:10.5px;font-weight:700;letter-spacing:.1em;color:var(--cyan);border:1px dashed rgba(0,229,255,.4);border-radius:var(--r);padding:4px 9px;margin-right:10px;text-transform:uppercase;transition:.15s}
.home-chip:hover{background:var(--cyan-bg);box-shadow:0 0 10px rgba(0,229,255,.25);text-decoration:none;color:#baffdc}
.home-chip .i{width:13px;height:13px}
/* ── global path bar (crumbs + go-to) ── */
.pathbar{display:flex;flex-wrap:wrap;gap:8px;align-items:stretch;margin-bottom:11px}
.pathbar .bread{margin-bottom:0;flex:1 1 320px;min-width:0}
.pathbar .bread .crumbs{width:auto;flex:1 1 auto}
.goto{display:flex;flex-wrap:wrap;gap:6px;align-items:center;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:8px 12px;box-shadow:var(--shadow)}
.goto input[type=text]{width:220px;padding:5px 9px;font-size:12px;font-family:var(--mono)}
.goto b{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--cyan);font-weight:700;white-space:nowrap;text-shadow:0 0 6px rgba(0,229,255,.4)}
.drives{display:flex;flex-wrap:wrap;gap:5px;align-items:center;padding-right:9px;margin-right:2px;border-right:1px solid var(--line)}
.dchip{font-size:11.5px;font-weight:650;color:var(--muted);background:rgba(255,255,255,.04);border:1px solid var(--line);border-radius:5px;padding:2px 8px;text-decoration:none;font-family:var(--mono)}
.dchip:hover{color:var(--brand);border-color:var(--brand);background:var(--brand-bg);text-decoration:none;text-shadow:0 0 6px rgba(0,255,156,.6)}
.dchip.on{color:var(--brand);border-color:rgba(0,255,156,.45);background:var(--brand-bg);text-shadow:0 0 6px rgba(0,255,156,.6)}
.copy-path{margin-left:auto}
/* ── toolbar ── */
.tools{display:flex;flex-wrap:wrap;gap:6px;align-items:center;background:var(--panel);border:1px solid var(--line);border-radius:var(--r);padding:10px 12px;margin-bottom:11px;box-shadow:var(--shadow)}
.tools .sep{width:1px;height:20px;background:var(--line);margin:0 2px}
.tools .field{display:flex;gap:5px;align-items:center}
.tools input[type=text]{width:auto;min-width:100px;padding:5px 8px;font-size:12px}
.tools .grp{display:flex;gap:5px;align-items:center;padding:4px 8px;border:1px solid var(--line);border-radius:6px;background:rgba(0,0,0,.25)}
.tools .grp .reclb{display:inline-flex;align-items:center;gap:3px;font-size:10px;letter-spacing:.06em;color:var(--cyan);cursor:pointer;opacity:.85;white-space:nowrap}
.tools .grp .reclb input{accent-color:var(--cyan);margin:0}
.tools .grp .reclb:hover{opacity:1}
.tools .grp b{font-size:10px;text-transform:uppercase;letter-spacing:.06em;color:var(--cyan);font-weight:700;white-space:nowrap;text-shadow:0 0 6px rgba(0,229,255,.4)}
/* ── upload zone ── */
.upload-zone{border:2px dashed rgba(0,255,156,.35);border-radius:var(--r);padding:14px;text-align:center;color:var(--muted);font-size:12px;transition:border .2s,background .2s,box-shadow .2s;cursor:pointer;margin-bottom:11px;background:rgba(0,255,156,.02)}
.upload-zone:hover,.upload-zone.drag{border-color:var(--brand);background:var(--brand-bg);color:var(--brand);box-shadow:0 0 18px rgba(0,255,156,.15),inset 0 0 24px rgba(0,255,156,.05)}
.upload-zone input[type=file]{display:none}
#upload-bar-wrap{display:none;margin-top:6px}
#upload-bar{height:5px;background:linear-gradient(90deg,#00cf7e,#00ff9c);border-radius:3px;width:0%;transition:width .3s;box-shadow:0 0 10px rgba(0,255,156,.7)}
#upload-status{font-size:11.5px;color:var(--muted);margin-top:4px}
/* ── clipboard notice ── */
.clip{display:flex;align-items:center;gap:8px;font-size:12.5px;background:var(--cyan-bg);border:1px dashed rgba(0,229,255,.4);color:var(--cyan);border-radius:var(--r);padding:8px 12px;margin-bottom:11px}
/* ── table ── */
.panel{background:var(--panel);border:1px solid var(--line);border-radius:var(--r);overflow:hidden;box-shadow:var(--shadow)}
table{width:100%;border-collapse:collapse}
thead th{font-size:10px;text-transform:uppercase;letter-spacing:.14em;color:var(--ok);background:rgba(3,12,9,.92);text-align:left;padding:9px 12px;border-bottom:1px solid var(--line);font-weight:700;text-shadow:0 0 6px rgba(57,255,136,.35)}
tbody td{padding:7px 12px;border-bottom:1px solid rgba(0,255,156,.06);vertical-align:middle;font-size:12.5px}
tbody tr:hover{background:rgba(0,255,156,.045);box-shadow:inset 2px 0 0 var(--brand)}
tbody tr.sel{background:var(--brand-bg) !important;box-shadow:inset 2px 0 0 var(--brand)}
td.c{width:34px}
td.sz,td.pm,td.dt{white-space:nowrap;color:var(--muted);font-family:var(--mono);font-size:11.5px}
td.pm{width:68px}
td.dt{width:148px}
td.ax{width:100px;text-align:right;white-space:nowrap}
td.sz{width:90px;text-align:right}
.nm{display:flex;align-items:center;gap:7px;min-width:0}
.nm a,.nm span.t{font-weight:500;word-break:break-word}
.nm.dir .i{color:var(--warn);filter:drop-shadow(0 0 3px rgba(255,200,87,.4))}
.nm.zip .i{color:var(--accent)}
.nm.img .i{color:var(--ok)}
.nm.code .i{color:var(--cyan)}
.nm .i{color:var(--muted)}
.empty{text-align:center;color:var(--muted);padding:40px 12px}
.empty::before{content:'> ';color:var(--brand)}
.act{display:inline-flex;align-items:center;justify-content:center;width:26px;height:26px;border-radius:6px;color:var(--muted);border:1px solid var(--line);background:transparent;text-decoration:none;transition:.15s}
.act:hover{background:var(--brand-bg);color:var(--brand);border-color:rgba(0,255,156,.45);box-shadow:0 0 8px rgba(0,255,156,.25);text-decoration:none}
.chip{font-family:var(--mono);font-size:10.5px;background:rgba(0,255,156,.07);border-radius:4px;padding:1px 5px;color:var(--muted)}
.foot{font-size:11.5px;color:var(--muted);margin:10px 2px 0;display:flex;gap:12px;flex-wrap:wrap;align-items:center}
input[type=checkbox]{accent-color:#00ff9c;width:14px;height:14px}
/* ── editor ── */
.ed-wrap{background:var(--panel);border:1px solid var(--line);border-radius:var(--r);box-shadow:var(--shadow);overflow:hidden}
.ed-head{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:10px 14px;border-bottom:1px solid var(--line);background:var(--panel2)}
textarea{display:block;width:100%;min-height:62vh;border:0;border-radius:0;padding:14px 16px;font:13px/1.65 var(--mono);resize:vertical;background:#020705;color:var(--ink);tab-size:4}
textarea:focus{outline:none}
.ed-foot{display:flex;align-items:center;gap:9px;padding:10px 14px;border-top:1px solid var(--line);background:var(--panel2)}
.ed-foot .hint{margin-right:auto;color:var(--muted);font-size:12px}
@media(max-width:820px){
    td.pm,td.dt,thead th:nth-child(4),thead th:nth-child(5){display:none}
    .tools .grp{padding:3px 5px}
    .tools .btn span.lbl{display:none}
    .goto input[type=text]{width:150px}
    .banner h1{font-size:17px}
    .banner{padding:13px 10px 10px}
    .banner .tag{letter-spacing:.28em}
    .term-chip .p{display:none}
    .topbar .btn .lbl{display:none}
}
@media(max-width:560px){
    td.sz,thead th:nth-child(3){display:none}
    td.ax{width:56px}
    td.c{width:26px}
    .act{width:24px;height:24px}
    .banner h1{font-size:15px}
    .banner-sub{font-size:10px}
}
</style>
</head>
<body>
<canvas id="matrix" aria-hidden="true"></canvas>
<?php
}

function fm_foot(): void {
?>
<script>
(function(){
    /* ── matrix rain (skipped for reduced-motion users) ── */
    var REDUCE = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var mc = document.getElementById('matrix');
    if (mc && mc.getContext && !REDUCE) {
        var mx = mc.getContext('2d');
        var GLYPHS = 'アィウエオカキクケコサシスセソタチツテトナニヌネノ0123456789ABCDEF<>/\\$#@%&|=+*';
        var COLW = 16, mcols = 0, drops = [];
        function msize(){
            mc.width = window.innerWidth; mc.height = window.innerHeight;
            mcols = Math.max(1, Math.floor(mc.width / COLW));
            drops = [];
            for (var i = 0; i < mcols; i++) drops.push(Math.random() * -60);
        }
        msize();
        window.addEventListener('resize', msize);
        setInterval(function(){
            mx.fillStyle = 'rgba(3,8,7,0.10)';
            mx.fillRect(0, 0, mc.width, mc.height);
            mx.font = '13px monospace';
            for (var i = 0; i < mcols; i++){
                var y = drops[i] * COLW;
                mx.fillStyle = Math.random() < 0.03 ? '#baffdc' : '#00ff9c';
                mx.fillText(GLYPHS.charAt(Math.floor(Math.random() * GLYPHS.length)), i * COLW, y);
                if (y > mc.height && Math.random() > 0.976) drops[i] = 0;
                drops[i]++;
            }
        }, 70);
    }

    /* ── typewriter banner ── */
    var bt = document.getElementById('banner-title');
    if (bt && !REDUCE) {
        var bfull = bt.getAttribute('data-text') || bt.textContent || '';
        if (bfull) {
            var bi = 0;
            bt.textContent = '';
            var btimer = setInterval(function(){
                bi++;
                bt.textContent = bfull.slice(0, bi);
                if (bi >= bfull.length) clearInterval(btimer);
            }, 55);
        }
    }

    var f = document.getElementById('fm-filter');
    if (f) {
        f.addEventListener('input', function(){
            var q = this.value.toLowerCase(), n = 0;
            document.querySelectorAll('#fm-body tr[data-name]').forEach(function(tr){
                var hit = tr.dataset.name.indexOf(q) > -1;
                tr.style.display = hit ? '' : 'none';
                if (hit) n++;
            });
            var e = document.getElementById('fm-count');
            if (e) e.textContent = n + ' shown';
        });
    }

    function syncSel(){
        var boxes = Array.prototype.slice.call(document.querySelectorAll('input[name="paths[]"]'));
        var on = boxes.filter(function(b){ return b.checked; });
        boxes.forEach(function(b){ b.closest('tr').classList.toggle('sel', b.checked); });
        var all = document.getElementById('fm-all');
        if (all){ all.checked = on.length > 0 && on.length === boxes.length; all.indeterminate = on.length > 0 && on.length < boxes.length; }
        var rn = document.getElementById('fm-rename');
        if (rn) rn.value = on.length === 1 ? (on[0].dataset.name || '') : '';
        var cnt = document.getElementById('fm-selcount');
        if (cnt) cnt.textContent = on.length ? on.length + ' selected' : '';
    }
    document.addEventListener('change', function(e){
        if (e.target && e.target.name === 'paths[]') syncSel();
        if (e.target && e.target.id === 'fm-all'){
            document.querySelectorAll('input[name="paths[]"]').forEach(function(b){ b.checked = e.target.checked; });
            syncSel();
        }
    });

    var NEEDS_SEL = ['delete','zip','setclip','chmod'];
    document.getElementById('fmform') && document.getElementById('fmform').addEventListener('submit', function(e){
        var btn = e.submitter || document.activeElement;
        var action = btn ? (btn.value || '') : '';
        if (NEEDS_SEL.indexOf(action) === -1) return;
        var checked = document.querySelectorAll('input[name="paths[]"]:checked');
        if (!checked.length) {
            e.preventDefault();
            alert('Please select at least one item first.');
            return;
        }
        if (action === 'delete') {
            if (!confirm('Delete the selected ' + checked.length + ' item(s) permanently?')) {
                e.preventDefault();
            }
        }
    });

    var ed = document.getElementById('fm-editor');
    if (ed){
        ed.addEventListener('keydown', function(e){
            if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's'){ e.preventDefault(); ed.closest('form').submit(); }
            if (e.key === 'Tab'){ e.preventDefault(); var s=this.selectionStart,t=this.selectionEnd; this.value=this.value.slice(0,s)+'\t'+this.value.slice(t); this.selectionStart=this.selectionEnd=s+1; }
        });
        var dirty = false;
        ed.addEventListener('input', function(){ if(!dirty){ dirty=true; var w=document.getElementById('fm-dirty'); if(w) w.textContent='· unsaved'; } });
    }

    var cp = document.getElementById('fm-copypath');
    if (cp) {
        cp.addEventListener('click', function(){
            var txt = cp.dataset.path || '';
            function done(ok){ cp.textContent = ok ? 'Copied!' : 'Copy failed'; setTimeout(function(){ cp.textContent = 'Copy path'; }, 1400); }
            function fallback(){
                var ta = document.createElement('textarea');
                ta.value = txt; ta.style.position = 'fixed'; ta.style.opacity = '0';
                document.body.appendChild(ta); ta.select();
                var ok = false; try { ok = document.execCommand('copy'); } catch(e) {}
                document.body.removeChild(ta); done(ok);
            }
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(txt).then(function(){ done(true); }, fallback);
            } else { fallback(); }
        });
    }

    var zone = document.getElementById('upload-zone');
    var fileInput = document.getElementById('upload-input');
    if (zone && fileInput){
        zone.addEventListener('click', function(){ fileInput.click(); });
        zone.addEventListener('dragover', function(e){ e.preventDefault(); zone.classList.add('drag'); });
        zone.addEventListener('dragleave', function(){ zone.classList.remove('drag'); });
        zone.addEventListener('drop', function(e){ e.preventDefault(); zone.classList.remove('drag'); uploadFiles(e.dataTransfer.files); });
        fileInput.addEventListener('change', function(){ uploadFiles(this.files); });
    }

    function uploadFiles(files){
        if (!files || !files.length) return;
        var wrap = document.getElementById('upload-bar-wrap');
        var bar  = document.getElementById('upload-bar');
        var stat = document.getElementById('upload-status');
        if (wrap) wrap.style.display = 'block';
        if (bar)  bar.style.width = '0%';
        if (stat) stat.textContent = 'Uploading ' + files.length + ' file(s)...';

        var fd = new FormData();
        fd.append('t', CSRF_TOKEN);
        fd.append('root', CWD_ROOT || '');
        fd.append('p', CWD_REL);
        fd.append('fm_async_upload', '1');
        for (var i = 0; i < files.length; i++) fd.append('file[]', files[i]);

        var xhr = new XMLHttpRequest();
        xhr.open('POST', SELF_URL);
        xhr.upload.addEventListener('progress', function(e){
            if (e.lengthComputable && bar) bar.style.width = Math.round(e.loaded/e.total*100) + '%';
        });
        xhr.onload = function(){
            if (bar) bar.style.width = '100%';
            var d;
            try { d = JSON.parse(xhr.responseText.match(/\{[\s\S]*\}/)[0]); } catch(ex){ d = {ok:false,msg:'Bad response'}; }
            if (stat) stat.textContent = d.msg || (d.ok ? 'Upload complete.' : 'Upload failed.');
            if (stat) stat.style.color = d.ok ? '#39ff88' : '#ff5470';
            setTimeout(function(){ location.reload(); }, 1000);
        };
        xhr.onerror = function(){
            if (stat){ stat.textContent = 'Network error during upload.'; stat.style.color = '#ff5470'; }
        };
        xhr.send(fd);
    }

    syncSel();
})();
</script>
</body>
</html>
<?php
}

/* ═══════════════════════════ VIEWS ══════════════════════════════════ */

function fm_page_login(): void {
    $https = (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $saved = fm_flash();
    fm_head('Mr.X imunify File Manager — Sign in');
?>
<div class="wrap">
<?php fm_banner('root@mr-x:~$ ./authenticate &nbsp;·&nbsp; secure channel · enter access key'); ?>
<div class="login-card">
    <p class="login-prompt">root@mr-x:~$ <span class="dim">./</span>authenticate<span class="login-caret">_</span></p>
    <p class="sub">Restricted area — global edition. Enter the access key to continue.</p>
    <?php if (fm_protect_enabled()): ?><div class="flash info">SHIELD is UP — protection was switched on from inside the manager. The access key is required at every open.</div><?php endif; ?>
    <?php if ($saved): ?><div class="flash <?php echo fm_e($saved['type']); ?>"><?php echo fm_e($saved['msg']); ?></div><?php endif; ?>
    <?php if (!$https): ?><div class="flash info">Not served over HTTPS — password travels in clear text.</div><?php endif; ?>
    <form method="post" autocomplete="off">
        <input type="hidden" name="do" value="login">
        <label class="lb" for="pw">Access key</label>
        <input type="password" id="pw" name="password" autofocus required>
        <div style="height:14px"></div>
        <button class="btn btn-p btn-w" type="submit"><?php echo fm_icon('lock'); ?> Access</button>
    </form>
</div>
</div>
<?php fm_foot(); }

function fm_page_app( string $rel_req ): void {
    $base    = fm_root();
    $rel     = $rel_req;   // computed by the router (default open = upload dir)
    $ctx     = fm_resolve($rel, true);
    if ( null === $ctx || !is_dir($ctx['abs']) ) {
        $ctx = ['abs'=>$base,'rel'=>'','base'=>$base,'exists'=>true];
    }
    $dir     = $ctx['abs'];
    $cur     = $ctx['rel'];
    $token   = fm_token();
    $flash   = fm_flash();
    $hide    = !fm_show_dots();   // runtime toggle (Dots button) — persisted in the state file
    $parent  = '';
    if ( '' !== $cur ) { $parent = dirname($cur); $parent = '.' === $parent ? '' : $parent; }

    $items = [];
    $dh    = @opendir($dir);
    if ( false === $dh ) {
        /* The folder can be stat'd but not opened (permissions, ACLs,
         * open_basedir…). Bouncing to the bare URL would resolve to the SAME
         * folder again → infinite redirect loop (ERR_TOO_MANY_REDIRECTS).
         * So this spot NEVER redirects: it falls back in place to a folder
         * that really opens — root top first, then the script's own folder —
         * and as a last resort renders a static "permission denied" page. */
        unset($_SESSION['fm_cwd']);
        foreach ( [ '', fm_initial_rel() ] as $fbrel ) {
            $fbc = fm_resolve($fbrel, true);
            if ( null !== $fbc && is_dir($fbc['abs']) && false !== ( $dhfb = @opendir($fbc['abs']) ) ) {
                $dir = $fbc['abs']; $cur = $fbc['rel'];
                $parent = '' !== $cur ? dirname($cur) : '';
                if ( '.' === $parent ) $parent = '';
                fm_flash('That folder is not readable (permissions?). Opened a fallback folder instead.', 'err');
                $dh = $dhfb;
                break;
            }
        }
        if ( false === $dh ) {
            fm_flash('No readable folder available — check permissions or open_basedir.', 'err');
            fm_head('Mr.X imunify File Manager', false);
            echo '<div class="wrap">';
            fm_banner('root@mr-x:~$ ls — permission denied');
            echo '<div class="login-card"><p class="login-prompt">root@mr-x:~$ <span class="dim">ls</span> <span style="color:#ff3355">permission denied</span><span class="login-caret">_</span></p>'
                . '<p class="sub">The start folder cannot be opened (permissions or open_basedir). The manager stopped here instead of redirecting forever.</p>'
                . '<p class="sub"><a style="color:#00e5ff" href="' . fm_e(fm_self()) . '?do=diag">Diagnostics (?do=diag)</a> &nbsp;·&nbsp; <a style="color:#00e5ff" href="' . fm_e(fm_self()) . '?do=logout">Reset session &amp; reopen</a></p></div>';
            echo '</div>';
            fm_foot();
            exit;
        }
    }
    while ( false !== ($name = readdir($dh)) ) {
        if ( '.' === $name || '..' === $name ) continue;
        if ( $hide && 0 === strpos($name, '.') ) continue;
        $path = $dir . '/' . $name;
        $is   = is_dir($path);
        $st   = @stat($path);
        $items[] = [
            'name'  => $name,
            'rel'   => '' === $cur ? $name : $cur . '/' . $name,
            'dir'   => $is,
            'size'  => ($is ? 0 : (int)($st['size'] ?? 0)),
            'mtime' => (int)($st['mtime'] ?? 0),
            'perm'  => fm_perm($path),
            'writ'  => is_writable($path),
            'ext'   => $is ? '' : strtolower(pathinfo($name, PATHINFO_EXTENSION)),
            'link'  => is_link($path),
        ];
    }
    closedir($dh);
    usort($items, static function($a,$b){
        if ($a['dir'] !== $b['dir']) return $a['dir'] ? -1 : 1;
        return strnatcasecmp($a['name'], $b['name']);
    });

    $clip     = $_SESSION['fm_clip'] ?? null;
    $writable = is_writable($dir);
    $prot     = fm_protect_enabled();

    // ── GLOBAL: fully clickable FULL path — beginning/end/every segment clickable ──
    // Split the full absolute path so every segment is a link
    $baseName = ( '/' === $base ) ? '/' : $base;   // '/' on Unix, 'C:' on Windows
    $path_parts = [ ['name' => $baseName, 'rel' => '', 'abs' => $base] ];
    if ( '' !== $cur ) {
        $cum = '';
        foreach ( explode('/', $cur) as $seg ) {
            if ( '' === $seg ) continue;
            $cum = '' === $cum ? $seg : $cum . '/' . $seg;
            $path_parts[] = [
                'name' => $seg,
                'rel'  => $cum,
                'abs'  => ( '/' === $base ? '' : $base ) . '/' . $cum,
            ];
        }
    }

    // ── GLOBAL: drive / root switcher chips (shown when several exist) ──
    $root_chips = [];
    $seen_bases = [];
    foreach ( fm_root_list() as $rid => $rpath ) {
        $rb = fm_root_real((string) $rid);
        if ( '' === $rb || isset($seen_bases[$rb]) ) continue;
        $seen_bases[$rb] = true;
        $label = preg_match('/^[a-zA-Z]:$/', (string) $rid) ? strtoupper((string) $rid)
               : ('system' === $rid ? $rb : (string) $rid);
        $root_chips[] = ['id' => (string) $rid, 'label' => $label];
    }
    $show_chips = count($root_chips) > 1;

    $home = fm_script_home();
    $home_title = 'Home — back to the file-manager directory: ' . $home['abs'];

    fm_head('Mr.X imunify File Manager — ' . $dir);
?>
<script>
var CSRF_TOKEN = <?php echo json_encode($token); ?>;
var CWD_ROOT   = <?php echo json_encode(fm_root_id()); ?>;
var CWD_REL    = <?php echo json_encode($cur); ?>;
var SELF_URL   = <?php echo json_encode(fm_self()); ?>;
</script>
<div class="wrap">

<?php fm_banner('root@mr-x:~$ <span class="grn">' . ($prot ? 'access granted — shield up' : 'passwordless channel open — shield down') . '</span> &nbsp;·&nbsp; cwd <b>' . fm_e($dir) . '</b>'); ?>

<div class="topbar">
    <span class="term-chip"><span class="u">root@mr-x</span>:<span class="p" title="Current directory — full path"><?php echo fm_e($dir); ?></span>$</span>
    <span class="pill"><?php echo count($items); ?> items</span>
    <span class="pill <?php echo $prot ? 'pill-warn' : ''; ?>" title="<?php echo $prot ? 'Protection ON — the access key is asked at every open' : 'Protection OFF — the manager opens passwordless'; ?>"><?php echo $prot ? 'shield up' : 'shield down'; ?></span>
    <div class="grow"></div>
    <button type="submit" form="fm-nav" class="btn btn-sm btn-p" name="nav_target" value="<?php echo fm_e((string)$home['root'].'|'.(string)$home['rel']); ?>" title="<?php echo fm_e($home_title); ?>"><?php echo fm_icon('home'); ?> <span class="lbl">Home</span></button>
    <?php if ($prot): ?><a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?do=logout'); ?>" title="End this session — the access key will be asked again on the next open"><?php echo fm_icon('logout'); ?> <span class="lbl">Sign out</span></a><?php endif; ?>
</div>

<!-- clean-URL navigation: crumbs, folders, Home and drives are buttons; the URL stays bare -->
<form id="fm-nav" method="post" action="<?php echo fm_e(fm_self()); ?>">
    <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
    <input type="hidden" name="do" value="nav">
</form>

<!-- GLOBAL: fully clickable full path — click beginning (drive/root), end or any middle segment -->
<div class="pathbar">
<div class="bread">
    <div class="crumbs">
    <?php if ($show_chips): ?>
        <div class="drives">
            <?php foreach ($root_chips as $rc): ?>
                <button type="submit" form="fm-nav" class="dchip <?php echo $rc['id'] === fm_root_id() ? 'on' : ''; ?>"
                   name="nav_target" value="<?php echo fm_e($rc['id'].'|'); ?>"
                   title="Switch to <?php echo fm_e($rc['label']); ?>"><?php echo fm_e($rc['label']); ?></button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php foreach ($path_parts as $idx => $bp): ?>
        <div class="crumb-seg">
            <?php if ($idx > 0 && !($idx === 1 && '/' === $base)): ?><span class="sep">/</span><?php endif; ?>
            <button type="submit" form="fm-nav" class="crumb-link navlink <?php echo $idx === count($path_parts) - 1 ? 'current' : ''; ?>"
               name="nav_target" value="<?php echo fm_e(fm_root_id().'|'.$bp['rel']); ?>"
               title="<?php echo fm_e($bp['abs']); ?>"><?php echo fm_e($bp['name']); ?></button>
        </div>
    <?php endforeach; ?>
        <button type="submit" form="fm-nav" class="home-chip" name="nav_target" value="<?php echo fm_e((string)$home['root'].'|'.(string)$home['rel']); ?>" title="<?php echo fm_e($home_title); ?>"><?php echo fm_icon('home'); ?> HOME</button>
        <button type="button" class="btn btn-sm copy-path" id="fm-copypath" data-path="<?php echo fm_e($dir); ?>" title="Copy the full path">Copy path</button>
    </div>
</div>
<form class="goto" method="post" action="<?php echo fm_e(fm_self()); ?>">
    <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
    <input type="hidden" name="root" value="<?php echo fm_e(fm_root_id()); ?>">
    <input type="hidden" name="p" value="<?php echo fm_e($cur); ?>">
    <b>Go to</b>
    <input type="text" name="goto_path" placeholder="/var/log  or  C:\xampp" aria-label="Go to path">
    <button class="btn btn-sm btn-p" type="submit" name="do" value="goto">Go</button>
</form>
</div>

<?php if ($flash): ?><div class="flash <?php echo fm_e($flash['type']); ?>"><?php echo fm_e($flash['msg']); ?></div><?php endif; ?>
<?php if (!$writable): ?><div class="flash info">This folder is <b>not writable</b> — uploads and new files will fail.</div><?php endif; ?>

<form id="fmform" method="post" enctype="multipart/form-data" action="<?php echo fm_e(fm_self()); ?>">
<input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
<input type="hidden" name="root" value="<?php echo fm_e(fm_root_id()); ?>">
<input type="hidden" name="p" value="<?php echo fm_e($cur); ?>">

<div class="tools">
    <div class="grp">
        <b>New</b>
        <div class="field">
            <input type="text" name="name" placeholder="folder / file name" aria-label="Name">
            <button class="btn btn-sm" type="submit" name="do" value="mkdir"><?php echo fm_icon('plus'); ?> <span class="lbl">Folder</span></button>
            <button class="btn btn-sm" type="submit" name="do" value="newfile"><?php echo fm_icon('file'); ?> <span class="lbl">File</span></button>
        </div>
    </div>
    <div class="grp">
        <b>Selection</b>
        <button class="btn btn-sm" type="submit" name="do" value="zip"><?php echo fm_icon('archive'); ?> <span class="lbl">Zip</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="unzip"><?php echo fm_icon('file'); ?> <span class="lbl">Unzip</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="setclip" onclick="this.form.elements['clipmode'].value='move'"><?php echo fm_icon('scissors'); ?> <span class="lbl">Cut</span></button>
        <button class="btn btn-sm" type="submit" name="do" value="setclip" onclick="this.form.elements['clipmode'].value='copy'"><?php echo fm_icon('copy'); ?> <span class="lbl">Copy</span></button>
        <input type="hidden" name="clipmode" value="move">   <!-- renamed from "mode": that name collided with chmod's octal-mode field -->
        <?php if ($clip): ?>
        <button class="btn btn-sm btn-p" type="submit" name="do" value="paste"><?php echo fm_icon('paste'); ?> <span class="lbl">Paste <?php echo count((array)($clip['paths'] ?? [])); ?></span></button>
        <?php endif; ?>
    </div>
    <div class="grp">
        <b>Rename</b>
        <input type="text" id="fm-rename" name="newname" placeholder="new name" aria-label="New name" style="min-width:120px">
        <button class="btn btn-sm" type="submit" name="do" value="rename" formnovalidate><?php echo fm_icon('edit'); ?> <span class="lbl">Go</span></button>
    </div>
    <div class="grp">
        <b>Chmod</b>
        <?php if ( fm_chmod_disabled() ): ?>
        <span class="chip" style="border-color:#a33;color:#ff9c9c;max-width:340px" title="This host has disabled the chmod() function (php.ini disable_functions). Permission changes cannot work here — use cPanel File Manager or ask hosting support to enable chmod(). See ?do=diag for the full report.">chmod disabled by host — use cPanel</span>
        <?php else: ?>
        <input type="text" name="cmode" value="644" size="5" inputmode="numeric" aria-label="Octal mode" style="width:60px;min-width:0">
        <label class="reclb" title="Also apply the mode to everything inside a selected folder"><input type="checkbox" name="crec" value="1"><span class="lbl">recursive</span></label>
        <button class="btn btn-sm" type="submit" name="do" value="chmod" formnovalidate><?php echo fm_icon('lock'); ?> <span class="lbl">Apply</span></button>
        <?php endif; ?>
    </div>
    <div class="grp">
        <b>Dots</b>
        <button class="btn btn-sm<?php echo fm_show_dots() ? ' btn-p' : ''; ?>" type="submit" name="do" value="dots" formnovalidate
                title="Show or hide dotfiles and dot-folders (.htaccess, .git, …). The choice is remembered across sessions.">
            <?php echo fm_icon(fm_show_dots() ? 'eye' : 'eyeoff'); ?> <span class="lbl"><?php echo fm_show_dots() ? 'Shown' : 'Hidden'; ?></span>
        </button>
    </div>
    <div class="grp">
        <b>Shield</b>
        <span class="chip <?php echo $prot ? 'prot-on' : 'prot-off'; ?>"><?php echo $prot ? 'PROTECTED' : 'UNPROTECTED'; ?></span>
        <?php if ($prot): ?>
        <button class="btn btn-sm btn-d" type="submit" name="do" value="unprotect"
                onclick="return confirm('Disable protection? The manager will open passwordless again.')"
                title="Switch the access-key gate off — passwordless open">
            <?php echo fm_icon('unlock'); ?> <span class="lbl">Unprotect</span>
        </button>
        <?php else: ?>
        <input type="text" name="protect_pw" placeholder="access key (optional)" autocomplete="off"
               style="width:170px;min-width:0"
               title="Key to require at every future open. Leave empty to keep using the configured access key.">
        <button class="btn btn-sm btn-p" type="submit" name="do" value="protect"
                title="Switch the access-key gate on — every future open asks for the key">
            <?php echo fm_icon('lock'); ?> <span class="lbl">Protect</span>
        </button>
        <?php endif; ?>
    </div>
    <button class="btn btn-sm btn-d" type="submit" name="do" value="delete"><?php echo fm_icon('trash'); ?> <span class="lbl">Delete</span></button>
</div>

<?php if ($clip): ?>
<div class="clip"><?php echo fm_icon('paste'); ?>
    <span><b><?php echo 'copy' === ($clip['mode'] ?? 'move') ? 'Copy' : 'Cut'; ?></b>:
    <?php echo fm_e(implode(', ', array_map('basename', (array)($clip['paths'] ?? [])))); ?>
    — go to target folder and press Paste.</span>
</div>
<?php endif; ?>
</form>

<div class="upload-zone" id="upload-zone">
    <?php echo fm_icon('upload'); ?> Drop files here or <u>click to browse</u> — uploads go into <b style="font-family:ui-monospace,Menlo,Consolas,monospace"><?php echo fm_e($dir); ?></b>
    <input type="file" id="upload-input" multiple>
    <div id="upload-bar-wrap">
        <div style="background:var(--line);border-radius:3px;overflow:hidden">
            <div id="upload-bar"></div>
        </div>
        <div id="upload-status"></div>
    </div>
</div>

<div class="panel">
<table>
<thead>
<tr>
    <th class="c"><input type="checkbox" id="fm-all" aria-label="Select all"></th>
    <th>Name</th>
    <th style="width:90px;text-align:right">Size</th>
    <th style="width:68px">Perms</th>
    <th style="width:148px">Modified</th>
    <th style="width:100px;text-align:right">Actions</th>
</tr>
</thead>
<tbody id="fm-body">
<?php if ('' !== $cur): ?>
<tr>
    <td class="c"></td>
    <td colspan="5">
        <button type="submit" form="fm-nav" class="navlink" name="nav_target" value="<?php echo fm_e(fm_root_id().'|'.$parent); ?>">
            <?php echo fm_icon('up'); ?> <b>..</b> <span style="color:var(--muted)">(up one level)</span>
        </button>
    </td>
</tr>
<?php endif; ?>
<?php if (!$items): ?>
<tr><td colspan="6" class="empty">directory empty — nothing here yet</td></tr>
<?php endif; ?>
<?php
$editable = ['txt','md','markdown','php','css','scss','js','json','html','htm','xml','svg','yml','yaml','ini','conf','htaccess','htpasswd','sql','sh','env','log','csv','twig','tpl','less','ts','map','po','pot','dist','bak','gitignore','gitkeep','editorconfig'];
foreach ($items as $it):
    $cls = $it['dir'] ? 'dir' : (in_array($it['ext'],['zip','gz','tar','rar','7z'],true) ? 'zip' : (in_array($it['ext'],['jpg','jpeg','png','gif','webp','svg','bmp','ico','avif'],true) ? 'img' : (in_array($it['ext'],$editable,true) ? 'code' : 'file')));
    $ico = 'file';
    if ($it['dir']) $ico='folder';
    elseif ('zip'===$cls) $ico='zip';
    elseif ('img'===$cls) $ico='image';
    elseif ('code'===$cls) $ico='code';
    $edit_ok = !$it['dir'] && in_array($it['ext'],$editable,true) && $it['size'] <= (int)fm_cfg('max_edit',2097152);
?>
<tr data-name="<?php echo fm_e(mb_strtolower($it['name'])); ?>">
    <td class="c"><input type="checkbox" name="paths[]" value="<?php echo fm_e($it['rel']); ?>" data-name="<?php echo fm_e($it['name']); ?>" form="fmform" aria-label="<?php echo fm_e($it['name']); ?>"></td>
    <td>
        <div class="nm <?php echo fm_e($cls); ?>">
            <?php echo fm_icon($ico); ?>
            <?php if ($it['dir']): ?>
                <button type="submit" form="fm-nav" class="navlink" name="nav_target" value="<?php echo fm_e(fm_root_id().'|'.$it['rel']); ?>" title="Full path: <?php echo fm_e($dir . '/' . $it['name']); ?>"><?php echo fm_e($it['name']); ?></button>
            <?php else: ?>
                <span class="t" title="Full path: <?php echo fm_e($dir . '/' . $it['name']); ?>"><?php echo fm_e($it['name']); ?></span>
            <?php endif; ?>
            <?php if (!$it['writ']): ?><span class="chip" style="color:var(--err)">RO</span><?php endif; ?>
            <?php if ($it['link']): ?><span class="chip">link</span><?php endif; ?>
        </div>
    </td>
    <td class="sz"><?php echo $it['dir'] ? '—' : fm_e(fm_size($it['size'])); ?></td>
    <td class="pm"><span class="chip"><?php echo fm_e($it['perm']); ?></span></td>
    <td class="dt"><?php echo $it['mtime'] ? fm_e(gmdate('Y-m-d H:i',$it['mtime'])) : '—'; ?></td>
    <td class="ax">
        <?php if ($it['dir']): ?>
            <button type="submit" form="fm-nav" class="act" name="nav_target" value="<?php echo fm_e(fm_root_id().'|'.$it['rel']); ?>" title="Open"><?php echo fm_icon('folder'); ?></button>
        <?php else: ?>
            <?php if ($edit_ok): ?>
                <form class="inlineform" method="post" action="<?php echo fm_e(fm_self()); ?>">
                    <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
                    <input type="hidden" name="root" value="<?php echo fm_e(fm_root_id()); ?>">
                    <input type="hidden" name="p" value="<?php echo fm_e($cur); ?>">
                    <input type="hidden" name="do" value="editpage">
                    <input type="hidden" name="edit_path" value="<?php echo fm_e($it['rel']); ?>">
                    <button class="act" type="submit" title="Edit"><?php echo fm_icon('edit'); ?></button>
                </form>
            <?php endif; ?>
            <a class="act" href="<?php echo fm_e(fm_self().'?root='.rawurlencode(fm_root_id()).'&dl=1&path='.rawurlencode($it['rel']).'&t='.$token); ?>" title="Download"><?php echo fm_icon('download'); ?></a>
        <?php endif; ?>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>

<div class="foot">
    <span id="fm-count"><?php echo count($items); ?> shown</span>
    <span id="fm-selcount"></span>
    <span>Filter: <input type="text" id="fm-filter" placeholder="type to filter..." style="width:150px;padding:4px 8px;border:1px solid var(--line);border-radius:5px;font-size:12px;background:var(--panel2);color:var(--ink)" autocomplete="off"></span>
    <span style="margin-left:auto;font-size:11px;color:var(--muted)">MR.X IMUNIFY · build <?php echo fm_e(FM_BUILD); ?> · upload_max: <?php echo fm_e(ini_get('upload_max_filesize')); ?> · post_max: <?php echo fm_e(ini_get('post_max_size')); ?> · php <?php echo fm_e(PHP_VERSION); ?></span>
</div>
</div>
<?php fm_foot(); }

function fm_page_edit( string $rel ): void {
    $ctx   = fm_resolve($rel, true);
    $flash = fm_flash();
    if ( null === $ctx || !is_file($ctx['abs']) ) {
        unset($_SESSION['fm_edit']);
        fm_flash('File not found.', 'err');
        fm_redirect(fm_self());
    }
    $abs    = $ctx['abs'];
    $size   = (int)filesize($abs);
    $max    = (int)fm_cfg('max_edit', 2097152);
    $dirrel = dirname($ctx['rel']); $dirrel = '.' === $dirrel ? '' : $dirrel;
    $token  = fm_token();
    $too_big = $size > $max;
    $content = ''; $binary = false;
    if ( !$too_big ) { $content = (string)@file_get_contents($abs); $binary = false !== strpos(substr($content,0,8000),"\0"); }

    $home = fm_script_home();
    $home_title = 'Home — back to the file-manager directory: ' . $home['abs'];
    fm_head('Edit — ' . basename($abs) . ' · Mr.X imunify');
?>
<script>var CSRF_TOKEN=<?php echo json_encode($token); ?>;var CWD_REL=<?php echo json_encode($dirrel); ?>;var SELF_URL=<?php echo json_encode(fm_self()); ?>;</script>
<form id="fm-nav" method="post" action="<?php echo fm_e(fm_self()); ?>">
    <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
    <input type="hidden" name="do" value="nav">
</form>
<div class="wrap">
<div class="topbar">
    <h1><?php echo fm_icon('edit'); ?> <?php echo fm_e(basename($abs)); ?> <span id="fm-dirty" style="font-size:12px;color:var(--warn);font-weight:500"></span></h1>
    <div class="grow"></div>
    <button type="submit" form="fm-nav" class="btn btn-sm btn-p" name="nav_target" value="<?php echo fm_e((string)$home['root'].'|'.(string)$home['rel']); ?>" title="<?php echo fm_e($home_title); ?>"><?php echo fm_icon('home'); ?> Home</button>
    <button type="submit" form="fm-nav" class="btn btn-sm" name="nav_target" value="<?php echo fm_e(fm_root_id().'|'.$dirrel); ?>" title="Back to the file's folder"><?php echo fm_icon('back'); ?> Back</button>
    <a class="btn btn-sm" href="<?php echo fm_e(fm_self().'?root='.rawurlencode(fm_root_id()).'&dl=1&path='.rawurlencode($ctx['rel']).'&t='.$token); ?>"><?php echo fm_icon('download'); ?> Download</a>
</div>
<?php if ($flash): ?><div class="flash <?php echo fm_e($flash['type']); ?>"><?php echo fm_e($flash['msg']); ?></div><?php endif; ?>
<div class="ed-wrap">
    <div class="ed-head">
        <span style="font-family:monospace;font-size:12px;color:var(--muted)" title="Full path"><?php echo fm_e($abs); ?></span>
        <span class="chip"><?php echo fm_e(fm_perm($abs)); ?></span>
        <span class="chip"><?php echo fm_e(fm_size($size)); ?></span>
        <?php if (!is_writable($abs)): ?><span class="chip" style="color:var(--err)">read-only</span><?php endif; ?>
    </div>
    <?php if ($too_big): ?>
        <div class="flash info" style="margin:14px">File exceeds <?php echo fm_e(fm_size($max)); ?> edit limit. Download and edit locally.</div>
    <?php elseif ($binary): ?>
        <div class="flash info" style="margin:14px">Binary file — cannot display as text. Download it instead.</div>
    <?php else: ?>
        <form method="post" action="<?php echo fm_e(fm_self()); ?>">
            <input type="hidden" name="t" value="<?php echo fm_e($token); ?>">
            <input type="hidden" name="do" value="save">
            <input type="hidden" name="root" value="<?php echo fm_e(fm_root_id()); ?>">
            <input type="hidden" name="p" value="<?php echo fm_e($dirrel); ?>">
            <input type="hidden" name="path" value="<?php echo fm_e($ctx['rel']); ?>">
            <textarea id="fm-editor" name="content" spellcheck="false" wrap="off"><?php echo fm_e($content); ?></textarea>
            <div class="ed-foot">
                <span class="hint">Ctrl/Cmd+S saves · Tab inserts tab</span>
                <button class="btn btn-p" type="submit"><?php echo fm_icon('save'); ?> Save file</button>
            </div>
        </form>
    <?php endif; ?>
</div>
</div>
<?php fm_foot(); }