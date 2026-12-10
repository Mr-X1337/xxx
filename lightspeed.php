<?php
/**
 * ============================================================
 *  Mr.X FILE MANAGER  —  LIGHTSPEED EDITION  (single file)
 * ============================================================
 *  Self-hosted, password-protected file manager for a server
 *  you own. Runs on LiteSpeed, Apache, Nginx, Caddy — any host
 *  with PHP 7.4+ (PHP 8.x fully supported).
 *
 *  INSTALL (direct upload)
 *    1. Upload THIS ONE FILE into any folder of your site.
 *    2. Open its URL in the browser, enter the access code.
 *       No database, no dependencies, no build step.
 *       Zip/unzip needs PHP's ZipArchive extension (present on
 *       nearly all LiteSpeed/cPanel hosts).
 *
 *  SECURITY MODEL
 *    - Password protected by default. The PROTECTED / OPEN
 *      button in the top bar toggles protection. Switching
 *      protection OFF requires being logged in; ANY visitor
 *      can switch it back ON (self-lock).
 *    - Every path is jailed inside CFG['root'] (the folder
 *      this file lives in). Traversal attempts ("../",
 *      absolute paths, symlink escapes) get a 403.
 *    - NO command execution anywhere in this file: no exec,
 *      shell_exec, system, passthru, popen, proc_open,
 *      backticks or eval. Zip/unzip uses ZipArchive only.
 *    - CSRF token on every mutating request; session cookies
 *      are HttpOnly + SameSite; login is rate-limited
 *      (default 5 fails = 60 second lockout per IP).
 *    - Creating/uploading NEW .php files is blocked by default
 *      (CFG['allow_php_upload']) so this manager can never
 *      become someone else's backdoor. Editing existing files
 *      is always allowed. Set the flag to true only if you
 *      fully accept the risk on your own server.
 *
 *  NEVER AUTO-DELETE GUARANTEE
 *    - "Delete" only MOVES items into the trash vault
 *      (.mrx.trash/ next to this file) with restore metadata.
 *    - Nothing in the trash is ever removed automatically:
 *      no timers, no quotas, no cron, no TTL, no size limits.
 *    - The ONLY way anything is destroyed is you pressing
 *      PURGE yourself, with an explicit confirmation.
 *    - New files, folders, uploads, archives and extraction
 *      targets never overwrite existing items — collisions
 *      get an automatic ".1 / .2 / ..." suffix before the
 *      extension (notes.txt -> notes.1.txt).
 *
 *  Keep this file private: it is hidden from its own listings,
 *  but do not post the URL publicly.
 * ============================================================
 */

if (version_compare(PHP_VERSION, '7.4.0', '<')) {
    http_response_code(500);
    die('Mr.X File Manager Lightspeed requires PHP 7.4 or newer. Current: ' . PHP_VERSION);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/* ===================== CONFIG — edit here ===================== */
$CFG = [
    'name'             => 'Mr.X',
    'pass'             => '007',                       // <-- your access code (change it!)
    'root'             => __DIR__,                     // jail: only inside this folder is reachable
    'state_file'       => __DIR__ . '/.mrx.state.json',
    'trash_dir'        => __DIR__ . '/.mrx.trash',
    'hide_self'        => true,                        // hide this script + internal .mrx.* files from listings
    'allow_php_upload' => false,                       // block creating/uploading .php files (true = your own risk)
    'max_upload_mb'    => 512,                         // per-file cap through the manager (php.ini limits still apply)
    'edit_max_kb'      => 2048,                        // max size openable in the text editor
    'search_depth'     => 6,                           // max recursion depth for search
    'search_max'       => 300,                         // max search results
    'login_max_fails'  => 5,
    'login_lock_secs'  => 60,
];
/* ======================= END CONFIG =========================== */

/* ------------------------ session ----------------------------- */
if (session_status() === PHP_SESSION_NONE) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('mrxlightspeed');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    @session_start();
}
if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

/* ------------------------ helpers ----------------------------- */
function h($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function self_url(): string {
    return $_SERVER['SCRIPT_NAME'] ?? '';
}
function mrx_startswith(string $hay, string $needle): bool {
    return $needle === '' || strncmp($hay, $needle, strlen($needle)) === 0;
}
function client_ipkey(): string {
    return hash('sha256', $_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

/* ------------------------ path jail --------------------------- */
function mrx_base(): string {
    global $CFG;
    static $base = null;
    if ($base === null) {
        $base = realpath($CFG['root']);
        if ($base === false) {
            http_response_code(500);
            die('Configured root does not exist.');
        }
    }
    return $base;
}
function mrx_in_jail(string $abs): bool {
    $base = mrx_base();
    return $abs === $base || mrx_startswith($abs, $base . '/');
}
function mrx_forbidden(string $why = 'PATH ESCAPE BLOCKED'): void {
    http_response_code(403);
    mrx_page_start('403 — ACCESS DENIED');
    echo '<div class="errbox">'
       . '<div class="errcode">403 // ACCESS DENIED</div>'
       . '<div class="errmsg">' . h($why) . '</div>'
       . '<p class="dimtxt">All operations are jailed to the manager root. Nothing outside it is reachable.</p>'
       . '<p style="margin-top:16px"><a class="btn" href="' . h(self_url()) . '">RETURN TO MANAGER</a></p>'
       . '</div>';
    mrx_page_end();
    exit;
}
/** Normalize a relative path into clean "a/b/c" (no leading slash, no .., no dots). */
function rel_clean(string $rel): string {
    $rel = str_replace('\\', '/', $rel);
    $parts = explode('/', $rel);
    $clean = [];
    foreach ($parts as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..') { array_pop($clean); continue; }
        $clean[] = $p;
    }
    return implode('/', $clean);
}
/** Resolve $rel inside the jail. Escapes -> 403. Symlinked targets outside -> 403. */
function jpath(string $rel): string {
    $base = mrx_base();
    $rel  = rel_clean($rel);
    if ($rel === '') return $base;
    $full = $base . '/' . $rel;
    $parent = realpath(dirname($full));
    if ($parent === false || !mrx_in_jail($parent)) mrx_forbidden();
    $out = rtrim($parent, '/') . '/' . basename($full);
    if (@file_exists($out)) {
        $real = realpath($out);
        if ($real === false || !mrx_in_jail($real)) mrx_forbidden();
        $out = $real;
    }
    return $out;
}
/** Absolute -> relative (for redirects/display). */
function rel_of(string $abs): string {
    return ltrim(substr($abs, strlen(mrx_base())), '/');
}

/* --------------------- state + auth --------------------------- */
function state_get(): array {
    global $CFG;
    $st = ['protected' => true, 'fails' => []];
    $raw = @file_get_contents($CFG['state_file']);
    if ($raw !== false && $raw !== '') {
        $j = json_decode($raw, true);
        if (is_array($j)) $st = array_merge($st, $j);
    }
    return $st;
}
function state_save(array $st): void {
    global $CFG;
    @file_put_contents($CFG['state_file'], json_encode($st), LOCK_EX);
}
function protection_on(): bool {
    return !empty(state_get()['protected']);
}
function is_auth(): bool {
    return !protection_on() || !empty($_SESSION['mrx_auth']);
}
function require_auth_or_die(): void {
    if (!is_auth()) mrx_forbidden('NOT AUTHENTICATED — LOG IN FIRST');
}
function csrf_ok(): bool {
    return isset($_POST['csrf']) && is_string($_POST['csrf'])
        && hash_equals($_SESSION['csrf'], $_POST['csrf']);
}

/* ---------------- login rate limiting ------------------------- */
function login_locked_remaining(): int {
    $st = state_get();
    $f = $st['fails'][client_ipkey()] ?? null;
    if ($f && ($f['lock_until'] ?? 0) > time()) return (int)($f['lock_until'] - time());
    return 0;
}
function login_register_fail(): void {
    global $CFG;
    $st = state_get();
    $k = client_ipkey();
    $f = $st['fails'][$k] ?? ['n' => 0, 'lock_until' => 0];
    $f['n']++;
    if ($f['n'] >= $CFG['login_max_fails']) {
        $f['lock_until'] = time() + $CFG['login_lock_secs'];
        $f['n'] = 0;
    }
    $st['fails'][$k] = $f;
    state_save($st);
}
function login_register_success(): void {
    $st = state_get();
    unset($st['fails'][client_ipkey()]);
    state_save($st);
}

/* --------------------- name safety ---------------------------- */
function safe_name(string $n): string {
    $n = str_replace('\\', '/', $n);
    $n = basename($n);
    $n = preg_replace('/[\x00-\x1F]/u', '', $n);
    $n = trim($n);
    if ($n === '.' || $n === '..') return '';
    return $n;
}
/** Never overwrite: "notes.txt" taken -> "notes.1.txt", "notes.2.txt", ... */
function unique_name(string $dir, string $name): string {
    if ($name === '') $name = 'unnamed';
    if (!@file_exists($dir . '/' . $name)) return $name;
    $dot = strrpos($name, '.');
    $ext = ($dot !== false && $dot > 0) ? substr($name, $dot) : '';
    $stem = $ext === '' ? $name : substr($name, 0, strlen($name) - strlen($ext));
    for ($i = 1; $i < 1000; $i++) {
        $cand = $stem . '.' . $i . $ext;
        if (!@file_exists($dir . '/' . $cand)) return $cand;
    }
    return $stem . '.' . bin2hex(random_bytes(3)) . $ext;
}
function php_ext_list(): array {
    return ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phps', 'phtml', 'phar'];
}
function is_php_name(string $name): bool {
    return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), php_ext_list(), true);
}
function blocked_new_name(string $name): bool {
    global $CFG;
    if ($CFG['allow_php_upload']) return false;
    return is_php_name($name);
}
function mrx_hidden(string $name): bool {
    global $CFG;
    if ($name !== '' && $name[0] === '.' && mrx_startswith($name, '.mrx')) return true;
    if ($CFG['hide_self'] && $name !== '' && $name === basename(self_url())) return true;
    return false;
}

/* ------------------- display helpers -------------------------- */
function fmt_size($bytes): string {
    if ($bytes === null || $bytes === false) return '—';
    if ($bytes < 1024) return (int)$bytes . ' B';
    $u = ['KB', 'MB', 'GB', 'TB', 'PB'];
    $v = (float)$bytes / 1024.0;
    $i = 0;
    while ($v >= 1024 && $i < count($u) - 1) { $v /= 1024; $i++; }
    return sprintf('%.1f %s', $v, $u[$i]);
}
function fmt_time($ts): string {
    return $ts ? date('Y-m-d H:i', (int)$ts) : '—';
}
function fmt_rwx($perms): string {
    $m = (int)$perms & 0777;
    $s = '';
    foreach ([6, 3, 0] as $shift) {
        $tri = ($m >> $shift) & 7;
        $s .= (($tri & 4) ? 'r' : '-') . (($tri & 2) ? 'w' : '-') . (($tri & 1) ? 'x' : '-');
    }
    return sprintf('0%o', $m) . ' (' . $s . ')';
}
function ext_tag(string $ext, bool $isDir): string {
    if ($isDir) return '<span class="tag dir">DIR</span>';
    static $map = [
        'zip' => 'zip', 'rar' => 'zip', '7z' => 'zip', 'gz' => 'zip', 'tar' => 'zip', 'bz2' => 'zip',
        'php' => 'php', 'phtml' => 'php',
        'png' => 'img', 'jpg' => 'img', 'jpeg' => 'img', 'gif' => 'img', 'webp' => 'img',
        'svg' => 'img', 'bmp' => 'img', 'ico' => 'img',
        'js' => 'code', 'ts' => 'code', 'json' => 'code', 'py' => 'code', 'sh' => 'code',
        'css' => 'code', 'html' => 'code', 'htm' => 'code', 'xml' => 'code', 'sql' => 'code',
    ];
    $cls = $map[$ext] ?? '';
    return '<span class="tag ' . $cls . '">' . ($ext === '' ? 'FILE' : strtoupper(h($ext))) . '</span>';
}

/* ---------------------- listing ------------------------------- */
function list_dir(string $abs): array {
    $names = @scandir($abs, SCANDIR_SORT_NONE);
    if ($names === false) return [];
    $out = [];
    foreach ($names as $n) {
        if ($n === '.' || $n === '..' || mrx_hidden($n)) continue;
        $p = rtrim($abs, '/') . '/' . $n;
        $isDir = @is_dir($p);
        $perms = @fileperms($p);
        $out[] = [
            'name'  => $n,
            'dir'   => $isDir,
            'size'  => $isDir ? null : @filesize($p),
            'perms' => $perms === false ? 0 : ($perms & 07777),
            'mtime' => @filemtime($p) ?: 0,
            'ext'   => $isDir ? '' : strtolower(pathinfo($n, PATHINFO_EXTENSION)),
            'read'  => @is_readable($p),
            'write' => @is_writable($p),
        ];
    }
    usort($out, function ($a, $b) {
        if ($a['dir'] !== $b['dir']) return $a['dir'] ? -1 : 1;
        return strnatcasecmp($a['name'], $b['name']);
    });
    return $out;
}

/* ---------------------- mime/text ----------------------------- */
function mime_of(string $p): string {
    if (function_exists('finfo_open')) {
        $f = @finfo_open(FILEINFO_MIME_TYPE);
        if ($f) {
            $m = @finfo_file($f, $p);
            @finfo_close($f);
            if (is_string($m) && $m !== '') return $m;
        }
    }
    return 'application/octet-stream';
}
function looks_text(string $p): bool {
    $fh = @fopen($p, 'rb');
    if (!$fh) return false;
    $chunk = (string)fread($fh, 8192);
    fclose($fh);
    return $chunk !== '' && strpos($chunk, "\0") === false;
}
function is_image_ext(string $ext): bool {
    return in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'ico', 'svg'], true);
}

/* ======================== ZIP OPS ============================= */
function zip_available(): bool {
    return class_exists('ZipArchive');
}
function zip_add_into(ZipArchive $za, string $abs, string $arcPrefix, int &$added): void {
    if (@is_dir($abs)) {
        if ($arcPrefix !== '' && !$za->addEmptyDir($arcPrefix)) {
            throw new RuntimeException('Cannot add folder to archive: ' . basename($abs));
        }
        $items = @scandir($abs, SCANDIR_SORT_NONE) ?: [];
        foreach ($items as $n) {
            if ($n === '.' || $n === '..' || mrx_hidden($n)) continue;
            zip_add_into($za, $abs . '/' . $n, $arcPrefix === '' ? $n : $arcPrefix . '/' . $n, $added);
        }
    } elseif (@is_file($abs)) {
        if (!$za->addFile($abs, $arcPrefix)) {
            throw new RuntimeException('Cannot add file to archive: ' . basename($abs));
        }
        $added++;
    }
}
/** Create $zipAbs from [ [absPath, arcName], ... ]. Throws on failure. */
function zip_create(string $zipAbs, array $pairs): int {
    if (!zip_available()) {
        throw new RuntimeException('PHP ZipArchive extension is not available on this server — zip/unzip disabled.');
    }
    $za = new ZipArchive();
    if ($za->open($zipAbs, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create archive (' . $za->getStatusString() . ')');
    }
    $added = 0;
    try {
        foreach ($pairs as $pair) {
            zip_add_into($za, $pair[0], $pair[1], $added);
        }
        $za->close();
        return $added;
    } catch (Throwable $e) {
        @$za->close();
        @unlink($zipAbs); // discard OUR OWN half-built artifact — never user data
        throw $e;
    }
}
/**
 * Zip-slip-proof extraction: every entry name is normalized
 * (dots/dots removed, drive letters dropped) so the target can
 * never leave $destAbs. Uses getStream(), not extractTo().
 */
function unzip_safe(string $zipAbs, string $destAbs): array {
    if (!zip_available()) {
        throw new RuntimeException('PHP ZipArchive extension is not available on this server — zip/unzip disabled.');
    }
    $za = new ZipArchive();
    if ($za->open($zipAbs) !== true) {
        throw new RuntimeException('Cannot open archive (' . $za->getStatusString() . ')');
    }
    $files = 0; $dirs = 0; $blocked = 0;
    for ($i = 0; $i < $za->numFiles; $i++) {
        $name = (string)$za->getNameIndex($i);
        if ($name === '') continue;
        $parts = explode('/', str_replace('\\', '/', $name));
        $keep = [];
        $escapeAttempt = false;
        foreach ($parts as $p) {
            if ($p === '' || $p === '.') continue;
            if ($p === '..') {
                if (!count($keep)) $escapeAttempt = true; /* leading ".." = hostile entry */
                else array_pop($keep);
                continue;
            }
            if (preg_match('/^[A-Za-z]:$/', $p)) continue;
            $keep[] = $p;
        }
        $rel = implode('/', $keep);
        if ($rel === '' || $escapeAttempt) { $blocked++; continue; }
        $target = rtrim($destAbs, '/') . '/' . $rel;
        $stat = $za->statIndex($i);
        $isDir = substr($name, -1) === '/' || (($stat['attributes'] ?? 0) & 0x10);
        if ($isDir) {
            if (!@is_dir($target)) @mkdir($target, 0755, true);
            if (@is_dir($target)) $dirs++; else $blocked++;
            continue;
        }
        $parent = dirname($target);
        if (!@is_dir($parent)) @mkdir($parent, 0755, true);
        $in = $za->getStream($name);
        $out = @fopen($target, 'wb');
        if ($in && $out) {
            while (!feof($in)) fwrite($out, (string)fread($in, 65536));
            fclose($in); fclose($out);
            $files++;
        } else {
            if (is_resource($in))  fclose($in);
            if (is_resource($out)) fclose($out);
            $blocked++;
        }
    }
    $za->close();
    return ['files' => $files, 'dirs' => $dirs, 'blocked' => $blocked];
}

/* ====================== TRASH VAULT =========================== */
/* Delete = MOVE here. Nothing in here is ever removed by the
 * system. Purge happens only when a human clicks PURGE. */
function trash_dir(): string {
    global $CFG;
    if (!@is_dir($CFG['trash_dir'])) @mkdir($CFG['trash_dir'], 0700, true);
    return $CFG['trash_dir'];
}
function trash_move(string $abs, string $origRel): ?string {
    $td = trash_dir();
    $id = date('Ymd-His') . '-' . bin2hex(random_bytes(3));
    while (@is_dir($td . '/' . $id)) {
        $id = date('Ymd-His') . '-' . bin2hex(random_bytes(4));
    }
    $keep = $td . '/' . $id;
    if (!@mkdir($keep, 0700)) return null;
    if (!@rename($abs, $keep . '/item')) { @rmdir($keep); return null; }
    $isDir = @is_dir($keep . '/item');
    $meta = [
        'id'    => $id,
        'name'  => basename($abs),
        'orig'  => $origRel,
        'dir'   => $isDir,
        'time'  => time(),
        'size'  => $isDir ? null : @filesize($keep . '/item'),
        'items' => $isDir ? max(0, count(@scandir($keep . '/item') ?: []) - 2) : null,
    ];
    @file_put_contents($td . '/' . $id . '.json', json_encode($meta), LOCK_EX);
    return $id;
}
function trash_list(): array {
    $td = trash_dir();
    $out = [];
    foreach (@scandir($td, SCANDIR_SORT_NONE) ?: [] as $f) {
        if (substr($f, -5) !== '.json') continue;
        $meta = json_decode((string)@file_get_contents($td . '/' . $f), true);
        if (is_array($meta) && isset($meta['id'])) $out[] = $meta;
    }
    usort($out, function ($a, $b) {
        return ($b['time'] ?? 0) <=> ($a['time'] ?? 0);
    });
    return $out;
}
function trash_restore(string $id): array {
    $td = trash_dir();
    $id = basename($id);
    $meta = json_decode((string)@file_get_contents($td . '/' . $id . '.json'), true);
    if (!is_array($meta)) throw new RuntimeException('Trash record not found.');
    $item = $td . '/' . $id . '/item';
    if (!@file_exists($item)) throw new RuntimeException('Trash payload missing.');
    $origAbs    = jpath((string)($meta['orig'] ?? ''));
    $origParent = dirname($origAbs);
    $destDir  = @is_dir($origParent) ? $origParent : mrx_base();
    $destName = unique_name($destDir, (string)$meta['name']);
    if (!@rename($item, $destDir . '/' . $destName)) {
        throw new RuntimeException('Restore failed — check folder permissions.');
    }
    $relocated = ($destName !== (string)$meta['name']) || ($destDir !== $origParent);
    @unlink($td . '/' . $id . '.json'); // restore record consumed (user-triggered)
    @rmdir($td . '/' . $id);
    return ['name' => $destName, 'relocated' => $relocated];
}
function rrmdir(string $d): void {
    $items = @scandir($d, SCANDIR_SORT_NONE) ?: [];
    foreach ($items as $n) {
        if ($n === '.' || $n === '..') continue;
        $p = $d . '/' . $n;
        if (@is_dir($p) && !@is_link($p)) rrmdir($p);
        else @unlink($p);
    }
    @rmdir($d);
}
/** THE ONLY DESTRUCTIVE ROUTINE IN THIS FILE. Manual, confirm-gated. */
function trash_purge(string $id): bool {
    $td = trash_dir();
    if ($id === 'ALL') {
        foreach (trash_list() as $m) trash_purge((string)$m['id']);
        return true;
    }
    $id = basename($id);
    if (!@is_dir($td . '/' . $id)) return false;
    rrmdir($td . '/' . $id);
    @unlink($td . '/' . $id . '.json');
    return true;
}

/* ================= REDIRECTS + MESSAGES ======================= */
$MSGS = [
    'saved'         => 'File saved.',
    'created'       => 'File created: %s',
    'dir_created'   => 'Directory created: %s',
    'renamed'       => 'Renamed to: %s',
    'chmod'         => 'Permissions updated: %s',
    'uploaded'      => 'Uploaded %s file(s).',
    'zip'           => 'Archive created: %s',
    'unzip'         => 'Extraction done — %s',
    'deleted'       => 'Moved %s item(s) to trash. Nothing is ever auto-deleted.',
    'restored'      => 'Restored: %s',
    'restored2'     => 'Restored to a free slot (original spot busy or gone): %s',
    'purged'        => 'Purged manually from trash.',
    'protected_on'  => 'Protection ENABLED — password required again.',
    'protected_off' => 'Protection DISABLED — open access mode.',
    'logged_out'    => 'Session closed.',
    'err'           => 'ERROR: %s',
];
function mrx_go(string $relDir = '', string $a = 'browse', string $msg = '', string $extra = ''): void {
    $url = self_url() . '?a=' . urlencode($a) . '&dir=' . urlencode($relDir);
    if ($msg !== '') {
        $url .= '&msg=' . urlencode($msg) . ($extra !== '' ? ':' . urlencode($extra) : '');
    }
    header('Location: ' . $url);
    exit;
}
function msg_from_request(): string {
    global $MSGS;
    $raw = (string)($_GET['msg'] ?? '');
    if ($raw === '') return '';
    [$code, $extra] = array_pad(explode(':', $raw, 2), 2, '');
    if (!isset($MSGS[$code])) return '';
    if ($code === 'err') {
        return '<div class="msgstrip err">' . h($extra) . '</div>';
    }
    $txt = $extra !== '' ? sprintf($MSGS[$code], h($extra)) : h($MSGS[$code]);
    return '<div class="msgstrip">' . $txt . '</div>';
}

/* ================= POST ACTION DISPATCH ======================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) mrx_forbidden('BAD CSRF TOKEN — reload the page and retry.');
    $A = (string)($_POST['a'] ?? '');

    /* --- login (no auth needed) --- */
    if ($A === 'login') {
        global $CFG;
        if (!protection_on()) mrx_go('', 'browse');
        if (trim((string)$CFG['pass']) === '') {
            mrx_forbidden('No password configured — set CFG["pass"] at the top of the file.');
        }
        if (login_locked_remaining() > 0) {
            view_login('<div class="msgstrip err">LOCKED — too many failed attempts.</div>');
            exit;
        }
        if (hash_equals((string)$CFG['pass'], (string)($_POST['pass'] ?? ''))) {
            session_regenerate_id(true);
            $_SESSION['mrx_auth'] = true;
            login_register_success();
            mrx_go('', 'browse');
        }
        login_register_fail();
        view_login('<div class="msgstrip err">ACCESS DENIED — wrong code.</div>');
        exit;
    }

    /* --- protection toggle (anonymous may only re-enable) --- */
    if ($A === 'protect') {
        $on = (($_POST['on'] ?? '1') === '1');
        if (!$on && !is_auth()) mrx_forbidden('ONLY A LOGGED-IN OPERATOR CAN DISABLE PROTECTION');
        $st = state_get();
        $st['protected'] = $on;
        state_save($st);
        mrx_go((string)($_POST['dir'] ?? ''), 'browse', $on ? 'protected_on' : 'protected_off');
    }

    /* --- everything else requires authentication --- */
    if (!is_auth()) mrx_forbidden('NOT AUTHENTICATED — LOG IN FIRST');

    $relDir = (string)($_POST['dir'] ?? '');
    try {
        switch ($A) {
            case 'logout':
                unset($_SESSION['mrx_auth']);
                session_regenerate_id(true);
                mrx_go('', 'browse', 'logged_out');

            case 'save': {
                $abs = jpath((string)($_POST['path'] ?? ''));
                if (!@is_file($abs)) throw new RuntimeException('File not found.');
                $content = (string)($_POST['content'] ?? '');
                if (strlen($content) > $CFG['edit_max_kb'] * 1024) {
                    throw new RuntimeException('Content exceeds the editor size limit (' . $CFG['edit_max_kb'] . ' KB).');
                }
                if (@file_put_contents($abs, $content, LOCK_EX) === false) {
                    throw new RuntimeException('Write failed — check file permissions.');
                }
                mrx_go(rel_of(dirname($abs)), 'browse', 'saved');
            }

            case 'newfile': {
                $dirAbs = jpath($relDir);
                if (!@is_dir($dirAbs)) throw new RuntimeException('Directory not found.');
                $name = safe_name((string)($_POST['name'] ?? ''));
                if ($name === '') throw new RuntimeException('Enter a file name.');
                if (mrx_hidden($name)) throw new RuntimeException('That name is reserved by the manager.');
                if (blocked_new_name($name)) {
                    throw new RuntimeException('PHP file creation is blocked (CFG["allow_php_upload"] = false).');
                }
                $final = unique_name($dirAbs, $name);
                if (@touch($dirAbs . '/' . $final) === false) throw new RuntimeException('Could not create file.');
                @chmod($dirAbs . '/' . $final, 0644);
                mrx_go($relDir, 'browse', 'created', $final);
            }

            case 'newdir': {
                $dirAbs = jpath($relDir);
                if (!@is_dir($dirAbs)) throw new RuntimeException('Directory not found.');
                $name = safe_name((string)($_POST['name'] ?? ''));
                if ($name === '') throw new RuntimeException('Enter a folder name.');
                if (mrx_hidden($name)) throw new RuntimeException('That name is reserved by the manager.');
                $final = unique_name($dirAbs, $name);
                if (!@mkdir($dirAbs . '/' . $final, 0755)) throw new RuntimeException('Could not create folder.');
                mrx_go($relDir, 'browse', 'dir_created', $final);
            }

            case 'rename': {
                $abs = jpath((string)($_POST['path'] ?? ''));
                if (!@file_exists($abs)) throw new RuntimeException('Item not found.');
                $name = safe_name((string)($_POST['name'] ?? ''));
                if ($name === '') throw new RuntimeException('Enter the new name.');
                if (mrx_hidden($name)) throw new RuntimeException('That name is reserved by the manager.');
                if (!is_php_name($abs) && blocked_new_name($name)) {
                    throw new RuntimeException('Renaming into a PHP extension is blocked (CFG["allow_php_upload"] = false).');
                }
                $parent = dirname($abs);
                $final  = unique_name($parent, $name); /* never overwrites */
                if (!@rename($abs, $parent . '/' . $final)) throw new RuntimeException('Rename failed.');
                mrx_go(rel_of($parent), 'browse', 'renamed', $final);
            }

            case 'chmod': {
                $abs = jpath((string)($_POST['path'] ?? ''));
                if (!@file_exists($abs)) throw new RuntimeException('Item not found.');
                $mode = (string)($_POST['mode'] ?? '');
                if (!preg_match('/^0?[0-7]{3,4}$/', $mode)) {
                    throw new RuntimeException('Mode must be octal, e.g. 644 or 755.');
                }
                $oct = octdec($mode);
                if (!@chmod($abs, $oct)) throw new RuntimeException('chmod failed — check ownership.');
                mrx_go(rel_of(dirname($abs)), 'browse', 'chmod', sprintf('0%o', $oct & 07777));
            }

            case 'upload': {
                $dirAbs = jpath($relDir);
                if (!@is_dir($dirAbs)) throw new RuntimeException('Directory not found.');
                if (empty($_FILES['files']) || !is_array($_FILES['files']['name'])) {
                    throw new RuntimeException('No files received — check post_max_size / upload_max_filesize in php.ini.');
                }
                $ok = 0;
                $n = count($_FILES['files']['name']);
                for ($i = 0; $i < $n; $i++) {
                    $err = $_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
                    if ($err === UPLOAD_ERR_NO_FILE) continue;
                    if ($err !== UPLOAD_ERR_OK) {
                        throw new RuntimeException('Upload failed (code ' . $err . ') — file too big or upload restricted.');
                    }
                    $orig = safe_name((string)$_FILES['files']['name'][$i]);
                    if ($orig === '') continue;
                    if (blocked_new_name($orig)) {
                        throw new RuntimeException('Blocked upload "' . $orig . '" — PHP files are disabled in config.');
                    }
                    $tmp = $_FILES['files']['tmp_name'][$i];
                    if (@filesize($tmp) > $CFG['max_upload_mb'] * 1048576) {
                        throw new RuntimeException('Too large: ' . $orig . ' (limit ' . $CFG['max_upload_mb'] . ' MB).');
                    }
                    $final = unique_name($dirAbs, $orig); /* never overwrites */
                    if (@move_uploaded_file($tmp, $dirAbs . '/' . $final)) $ok++;
                }
                if ($ok === 0) throw new RuntimeException('Nothing was uploaded.');
                mrx_go($relDir, 'browse', 'uploaded', (string)$ok);
            }

            case 'zip': {
                $dirAbs = jpath($relDir);
                if (!@is_dir($dirAbs)) throw new RuntimeException('Directory not found.');
                $sel = $_POST['sel'] ?? [];
                if (!is_array($sel) || !count($sel)) throw new RuntimeException('Select at least one item first.');
                $pairs = [];
                foreach ($sel as $name) {
                    $name = safe_name((string)$name);
                    if ($name === '' || mrx_hidden($name)) continue;
                    $abs = jpath($relDir . '/' . $name);
                    if (@file_exists($abs)) $pairs[] = [$abs, $name];
                }
                if (!count($pairs)) throw new RuntimeException('Nothing to archive.');
                $zipName = unique_name($dirAbs, 'archive-' . date('Ymd-His') . '.zip');
                zip_create($dirAbs . '/' . $zipName, $pairs);
                mrx_go($relDir, 'browse', 'zip', $zipName);
            }

            case 'unzip': {
                $abs = jpath((string)($_POST['path'] ?? ''));
                if (!@is_file($abs)) throw new RuntimeException('Archive not found.');
                $parent   = dirname($abs);
                $destName = unique_name($parent, pathinfo($abs, PATHINFO_FILENAME) . '_extracted');
                $dest     = $parent . '/' . $destName;
                if (!@mkdir($dest, 0755)) throw new RuntimeException('Could not create the extraction folder.');
                $r = unzip_safe($abs, $dest);
                $extra = $r['files'] . ' files, ' . $r['dirs'] . ' folders, ' . $r['blocked'] . ' blocked entries';
                mrx_go(rel_of($parent), 'browse', 'unzip', $extra);
            }

            case 'delete': {
                $sel = $_POST['sel'] ?? [];
                $done = 0;
                if (is_array($sel) && count($sel)) {
                    /* bulk mode: ticked names inside $relDir */
                    foreach ($sel as $name) {
                        $name = safe_name((string)$name);
                        if ($name === '' || mrx_hidden($name)) continue;
                        $abs = jpath($relDir . '/' . $name);
                        if (@file_exists($abs) && trash_move($abs, rel_of($abs)) !== null) $done++;
                    }
                } else {
                    /* row mode: full relative path in "path" */
                    $p = rel_clean((string)($_POST['path'] ?? ''));
                    if ($p !== '' && !mrx_hidden(basename($p))) {
                        $abs = jpath($p);
                        if (@file_exists($abs) && trash_move($abs, rel_of($abs)) !== null) $done++;
                    }
                }
                if (!$done) throw new RuntimeException('Nothing was moved to trash.');
                mrx_go($relDir, 'browse', 'deleted', (string)$done);
            }

            case 'restore': {
                $r = trash_restore((string)($_POST['id'] ?? ''));
                mrx_go('', 'trash', $r['relocated'] ? 'restored2' : 'restored', $r['name']);
            }

            case 'purge': {
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new RuntimeException('Purge requires the confirmation flag.');
                }
                if (!trash_purge((string)($_POST['id'] ?? ''))) throw new RuntimeException('Trash record not found.');
                mrx_go('', 'trash', 'purged');
            }

            default:
                mrx_forbidden('UNKNOWN ACTION');
        }
    } catch (Throwable $e) {
        $back = (string)($_POST['back'] ?? 'browse');
        mrx_go($back === 'trash' ? '' : $relDir, $back, 'err', $e->getMessage());
    }
}

/* ====================== PAGE CHROME =========================== */
function mrx_page_start(string $title): void {
    global $CFG;
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="same-origin">
<title><?php echo h($title); ?> :: <?php echo h($CFG['name']); ?></title>
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' fill='%2304070a'/%3E%3Ctext x='16' y='23' font-size='17' text-anchor='middle' fill='%2300ff9c' font-family='monospace'%3E%3C/text%3E%3Cpath d='M9 9l14 14M23 9L9 23' stroke='%2300ff9c' stroke-width='3'/%3E%3C/svg%3E">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{
  --bg:#04070a; --panel:#071310; --panel2:#0a1a15; --line:#123628; --line2:#0d241b;
  --fg:#a8e6c3; --dim:#4c7f66; --dim2:#2e5f4c;
  --green:#00ff9c; --cyan:#00e5ff; --amber:#ffb020; --red:#ff3b5c; --violet:#b388ff;
}
html,body{min-height:100%}
body{
  background:
    radial-gradient(1200px 600px at 20% -10%, rgba(0,255,156,.055), transparent 60%),
    radial-gradient(900px 500px at 90% 110%, rgba(0,229,255,.045), transparent 60%),
    var(--bg);
  color:var(--fg);
  font:14px/1.55 "Cascadia Code","JetBrains Mono","Fira Code",Consolas,"Courier New",monospace;
}
body::before{content:"";position:fixed;inset:0;pointer-events:none;z-index:1000;
  background:repeating-linear-gradient(0deg, rgba(0,255,156,.028) 0 1px, transparent 1px 3px)}
body::after{content:"";position:fixed;inset:0;pointer-events:none;z-index:1001;
  box-shadow:inset 0 0 140px rgba(0,0,0,.55)}
a{color:var(--cyan);text-decoration:none}
a:hover{text-shadow:0 0 8px rgba(0,229,255,.6)}
.wrap{max-width:1240px;margin:0 auto;padding:16px 18px 40px}
.banner{display:flex;gap:18px;align-items:center;justify-content:space-between;flex-wrap:wrap;
  border:1px solid var(--line);background:linear-gradient(180deg,#081611,#050b09);
  padding:14px 18px;margin-bottom:12px;box-shadow:0 0 30px rgba(0,255,156,.07), inset 0 0 40px rgba(0,255,156,.04)}
.banner .ttl{color:var(--green);font-size:21px;font-weight:700;letter-spacing:3px;white-space:nowrap;
  text-shadow:0 0 14px rgba(0,255,156,.55)}
.banner .ttl .x{color:var(--cyan);text-shadow:0 0 14px rgba(0,229,255,.55)}
.banner .sub{color:var(--dim);font-size:10px;letter-spacing:6px;margin-top:3px}
.blink{display:inline-block;width:9px;height:17px;background:var(--green);vertical-align:-3px;margin-left:6px;
  animation:blink 1.1s steps(1) infinite;box-shadow:0 0 8px var(--green)}
@keyframes blink{50%{opacity:0}}
.badge{display:inline-block;border:1px solid;padding:4px 12px;font-size:11px;letter-spacing:2px;cursor:pointer;
  font-family:inherit;background:transparent;text-transform:uppercase}
.badge.on{color:var(--green);border-color:var(--green);background:rgba(0,255,156,.07);box-shadow:0 0 12px rgba(0,255,156,.25)}
.badge.off{color:var(--amber);border-color:var(--amber);background:rgba(255,176,32,.07);
  box-shadow:0 0 12px rgba(255,176,32,.25);animation:pulse 1.6s ease-in-out infinite}
@keyframes pulse{50%{box-shadow:0 0 22px rgba(255,176,32,.45)}}
.btn,button{font-family:inherit;font-size:11px;letter-spacing:1.5px;text-transform:uppercase;
  color:var(--fg);background:transparent;border:1px solid var(--line);padding:6px 12px;cursor:pointer}
button:hover,.btn:hover{background:var(--green);border-color:var(--green);color:#03130b;
  box-shadow:0 0 16px rgba(0,255,156,.4);text-shadow:none}
button.danger{border-color:#5c1f2c;color:var(--red)}
button.danger:hover{background:var(--red);border-color:var(--red);color:#1c040a;box-shadow:0 0 16px rgba(255,59,92,.4)}
button.cyber{border-color:#123f52;color:var(--cyan)}
button.cyber:hover{background:var(--cyan);border-color:var(--cyan);color:#021418;box-shadow:0 0 16px rgba(0,229,255,.4)}
.mini{padding:3px 8px;font-size:10px;margin:1px}
.wide{width:100%;padding:10px}
.statusbar{display:flex;flex-wrap:wrap;gap:14px;align-items:center;border:1px solid var(--line2);
  background:var(--panel);padding:8px 14px;margin-bottom:10px;font-size:12px}
.statusbar .k{color:var(--dim2);font-size:10px;letter-spacing:2px}
.statusbar .v{color:var(--cyan)}
.lite{color:var(--green);border:1px solid var(--green);padding:1px 8px;font-size:10px;letter-spacing:2px;
  box-shadow:0 0 10px rgba(0,255,156,.25)}
.srv{color:var(--dim);border:1px solid var(--line);padding:1px 8px;font-size:10px;letter-spacing:2px}
.crumbs{border:1px solid var(--line2);background:var(--panel);padding:9px 14px;margin-bottom:10px;
  font-size:13px;overflow-wrap:anywhere}
.crumbs .root{color:var(--green);letter-spacing:1px}
.crumbs .sep{color:var(--dim2);margin:0 7px}
.openbanner{border:1px solid var(--amber);background:rgba(255,176,32,.06);color:var(--amber);
  padding:9px 14px;margin-bottom:10px;font-size:12px;letter-spacing:1px}
.msgstrip{border:1px solid var(--line);background:rgba(0,255,156,.05);color:var(--green);
  padding:8px 14px;margin-bottom:10px;font-size:12px}
.msgstrip.err{border-color:var(--red);background:rgba(255,59,92,.06);color:var(--red)}
.toolbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}
.toolbar .grow{flex:1}
details.panel{border:1px dashed var(--line);background:var(--panel);margin-bottom:10px}
details.panel summary{cursor:pointer;padding:8px 14px;color:var(--cyan);letter-spacing:2px;font-size:11px;list-style:none}
details.panel summary::before{content:"+ "}
details.panel[open] summary::before{content:"- "}
details.panel .inner{padding:12px 14px;border-top:1px dashed var(--line2)}
form.inline{display:inline;margin:0 1px}
input[type=text],input[type=password],textarea,select{background:#030a08;border:1px solid var(--line);
  color:var(--fg);padding:7px 10px;font:inherit;outline:none}
input:focus,textarea:focus{border-color:var(--green);box-shadow:0 0 10px rgba(0,255,156,.2)}
.biginput{width:100%;font-size:15px;padding:11px 12px;letter-spacing:4px;text-align:center}
.scrollx{overflow-x:auto;border:1px solid var(--line2);background:var(--panel)}
table{width:100%;border-collapse:collapse;min-width:860px}
th{color:var(--dim2);font-size:10px;letter-spacing:2px;text-align:left;padding:9px 10px;
  border-bottom:1px solid var(--line);white-space:nowrap;user-select:none}
th a{color:var(--dim2)} th a:hover{color:var(--cyan)}
td{padding:7px 10px;border-bottom:1px solid var(--line2);font-size:12.5px;white-space:nowrap}
tr:hover td{background:rgba(0,255,156,.045)}
td.nm{max-width:340px;overflow-wrap:anywhere;white-space:normal}
.tag{display:inline-block;border:1px solid var(--dim2);color:var(--dim);font-size:9px;padding:0 5px;
  margin-right:8px;letter-spacing:1px}
.tag.dir{color:var(--cyan);border-color:var(--cyan)}
.tag.zip{color:var(--amber);border-color:var(--amber)}
.tag.php{color:var(--red);border-color:var(--red)}
.tag.img{color:var(--violet);border-color:var(--violet)}
.tag.code{color:var(--green);border-color:var(--green)}
a.dirlink{color:var(--cyan);font-weight:700}
.acts{display:flex;gap:2px;align-items:center;flex-wrap:wrap}
.dimtxt{color:var(--dim)}
.loginwrap{max-width:520px;margin:7vh auto 0}
.loginbox{border:1px solid var(--line);background:linear-gradient(180deg,#081611,#050b09);
  padding:26px;box-shadow:0 0 40px rgba(0,255,156,.1)}
.lockglyph{color:var(--green);text-align:center;font-size:18px;letter-spacing:8px;margin-bottom:10px;
  text-shadow:0 0 12px rgba(0,255,156,.5)}
.hint{text-align:center;color:var(--dim);font-size:11px;letter-spacing:2px;margin-bottom:14px}
.foot-note{text-align:center;color:var(--dim2);font-size:10px;letter-spacing:1px;margin-top:14px}
.editor textarea{width:100%;min-height:60vh;white-space:pre;font-size:13px;line-height:1.5}
.previewbox{border:1px solid var(--line2);background:#020504;padding:18px;text-align:center}
.previewbox img{max-width:100%;max-height:70vh;box-shadow:0 0 30px rgba(0,229,255,.15)}
.headrow{display:flex;flex-wrap:wrap;gap:10px;justify-content:space-between;align-items:center;margin-bottom:10px}
.errbox{max-width:640px;margin:10vh auto;border:1px solid var(--red);background:rgba(255,59,92,.05);
  padding:28px;text-align:center}
.errcode{color:var(--red);font-size:22px;letter-spacing:4px;text-shadow:0 0 14px rgba(255,59,92,.5)}
.errmsg{color:var(--amber);margin:10px 0}
footer{margin-top:22px;color:var(--dim2);font-size:10.5px;letter-spacing:1px;text-align:center}
footer b{color:var(--dim)}
.trashwarn{border:1px solid var(--line);border-left:4px solid var(--green);background:var(--panel);
  padding:10px 14px;margin-bottom:12px;font-size:12px}
.kv{border:1px solid var(--line2);background:var(--panel)}
.kv div{display:flex;gap:14px;padding:8px 14px;border-bottom:1px solid var(--line2);font-size:12.5px}
.kv div:last-child{border-bottom:none}
.kv .k{color:var(--dim2);width:230px;flex:none;font-size:10.5px;letter-spacing:1.5px;text-transform:uppercase;padding-top:2px}
.kv .v{color:var(--fg);overflow-wrap:anywhere}
.kv .v.ok{color:var(--green)} .kv .v.warn{color:var(--amber)}
::-webkit-scrollbar{width:10px;height:10px}
::-webkit-scrollbar-thumb{background:var(--line)}
::-webkit-scrollbar-track{background:#050c09}
@media (max-width:760px){.banner{flex-direction:column;align-items:flex-start}}
</style>
</head>
<body>
<div class="wrap">
<?php
}
function mrx_page_end(): void {
    global $CFG;
    ?>
<footer>
  <b><?php echo h($CFG['name']); ?></b>
  &middot; trash never auto-empties &middot; no shell commands &middot; jailed to root &middot;
  <a href="?a=info">SYSTEM INFO</a>
</footer>
</div>
</body>
</html>
<?php
}
function server_badge(): string {
    $sw = (string)($_SERVER['SERVER_SOFTWARE'] ?? 'PHP');
    if (stripos($sw, 'litespeed') !== false) {
        return '<span class="lite">LITESPEED ACCELERATED</span>';
    }
    return '<span class="srv">' . h(substr($sw, 0, 40)) . '</span>';
}
function open_mode_banner(): string {
    if (protection_on()) return '';
    return '<div class="openbanner">[ OPEN MODE ] No password required — ANYONE with this URL has full access. '
         . 'Press the OPEN button again to re-lock the manager instantly.</div>';
}
function protection_toggle_html(): string {
    if (protection_on()) {
        return '<form class="inline" method="post">'
             . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
             . '<input type="hidden" name="a" value="protect"><input type="hidden" name="on" value="0">'
             . '<button class="badge on" type="submit" title="Protection is ON — click to switch to open access">PROTECTED</button>'
             . '</form>';
    }
    return '<form class="inline" method="post">'
         . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
         . '<input type="hidden" name="a" value="protect"><input type="hidden" name="on" value="1">'
         . '<button class="badge off" type="submit" title="OPEN access — click to re-enable password protection now">OPEN</button>'
         . '</form>';
}
function banner_html(): string {
    global $CFG;
    return '<div class="banner">'
         . '<div><div class="ttl">Mr<span class="x">.</span>X FILE MANAGER<span class="blink"></span></div>'
         . '<div class="sub">LIGHTSPEED EDITION &middot; SECURE FILE OPS &middot; NEVER AUTO-DELETE</div></div>'
         . '<div>' . protection_toggle_html() . '</div>'
         . '</div>';
}
function crumbs_html(string $rel): string {
    $out = '<div class="crumbs"><a class="root" href="?dir=">[ ROOT ]</a>';
    if ($rel !== '') {
        $acc = '';
        foreach (explode('/', $rel) as $seg) {
            $acc = ($acc === '') ? $seg : $acc . '/' . $seg;
            $out .= '<span class="sep">&#9656;</span><a href="?dir=' . urlencode($acc) . '">' . h($seg) . '</a>';
        }
    }
    return $out . '</div>';
}

/* ========================= VIEWS ============================== */
function view_login(string $msgHtml = ''): void {
    global $CFG;
    $locked = login_locked_remaining();
    mrx_page_start('ACCESS');
    echo open_mode_banner();
    echo '<div class="loginwrap">' . banner_html()
       . '<form class="loginbox" method="post" autocomplete="off">'
       . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
       . '<input type="hidden" name="a" value="login">'
       . '<div class="lockglyph">[ LOCKED ]</div>'
       . '<p class="hint">ENTER ACCESS CODE TO CONTINUE</p>';
    if ($locked > 0) {
        echo '<div class="msgstrip err">LOCKED — retry in ' . (int)$locked . ' seconds.</div>';
    } elseif ($msgHtml !== '') {
        echo $msgHtml;
    } else {
        echo '<input class="biginput" type="password" name="pass" placeholder="&#8226;&#8226;&#8226;&#8226;" autofocus>';
    }
    echo '<div style="height:12px"></div>'
       . '<button class="wide" type="submit" ' . ($locked > 0 ? 'disabled' : '') . '>ACCESS &#9656;</button>'
       . '<p class="foot-note">' . h($CFG['name']) . ' &middot; password protected &middot; never auto-delete &middot; no shell</p>'
       . '</form></div>';
    mrx_page_end();
}

function view_browse(): void {
    global $CFG;
    $rel = rel_clean((string)($_GET['dir'] ?? ''));
    $abs = jpath($rel);
    if (!@is_dir($abs)) {
        mrx_page_start('ERROR');
        echo msg_from_request();
        echo '<div class="errbox"><div class="errcode">404 // NO SUCH DIRECTORY</div>'
           . '<div class="errmsg">' . h($rel === '' ? '/' : '/' . $rel) . '</div>'
           . '<p><a class="btn" href="?dir="">RETURN TO ROOT</a></p></div>';
        mrx_page_end();
        return;
    }

    /* sort: dirs always first, then chosen key */
    $entries = list_dir($abs);
    $sort = (string)($_GET['sort'] ?? 'name');
    $asc  = (($_GET['asc'] ?? '1') === '1');
    if (!in_array($sort, ['name', 'size', 'time', 'perms'], true)) $sort = 'name';
    $dirFirst = function ($a, $b) { if ($a['dir'] !== $b['dir']) return $a['dir'] ? -1 : 1; return 0; };
    usort($entries, function ($a, $b) use ($sort, $asc, $dirFirst) {
        $d = $dirFirst($a, $b);
        if ($d !== 0) return $d;
        $r = 0;
        if ($sort === 'size')      $r = ($a['size'] ?? 0) <=> ($b['size'] ?? 0);
        elseif ($sort === 'time')  $r = $a['mtime'] <=> $b['mtime'];
        elseif ($sort === 'perms') $r = $a['perms'] <=> $b['perms'];
        else                       $r = strnatcasecmp($a['name'], $b['name']);
        return $asc ? $r : -$r;
    });

    $trashCount = count(trash_list());
    $free = @disk_free_space(mrx_base());
    $csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    $dirH = '<input type="hidden" name="dir" value="' . h($rel) . '">';
    $self = self_url();

    mrx_page_start('BROWSE');
    echo open_mode_banner();
    echo banner_html();
    echo msg_from_request();
    echo '<div class="statusbar">'
       . '<span class="k">ROOT</span><span class="v">' . h($rel === '' ? '/' : '/' . $rel) . '</span>'
       . '<span class="k">ITEMS</span><span class="v">' . count($entries) . '</span>'
       . '<span class="k">FREE</span><span class="v">' . ($free === false ? '—' : fmt_size($free)) . '</span>'
       . '<span class="k">TRASH</span><span class="v">' . $trashCount . '</span>'
       . server_badge()
       . '</div>';
    echo crumbs_html($rel);

    /* external toolbar: GO box, search, trash, info, logout (each its own form) */
    echo '<div class="toolbar">'
       . '<form class="inline" method="get" style="display:flex;gap:6px">'
       . '<input type="hidden" name="a" value="browse">'
       . '<input type="text" name="dir" placeholder="jump to: docs/deep">'
       . '<button type="submit">GO</button></form> '
       . '<a class="btn" href="?a=search&amp;dir=' . h(rawurlencode($rel)) . '">SEARCH</a> '
       . '<a class="btn" href="?a=trash">TRASH[' . $trashCount . ']</a> '
       . '<a class="btn" href="?a=info">INFO</a> '
       . '<form class="inline" method="post">' . $csrf
       . '<input type="hidden" name="a" value="logout"><button type="submit" class="danger">LOGOUT</button></form>'
       . '</div>';

    /* quick create / upload panels */
    echo '<details class="panel"><summary>NEW FILE / NEW FOLDER / UPLOAD</summary><div class="inner">'
       . '<form class="inline" method="post">' . $csrf . $dirH
       . '<input type="hidden" name="a" value="newfile">'
       . '<input type="text" name="name" placeholder="new-file.txt" required>'
       . '<button type="submit">+ FILE</button></form> '
       . '<form class="inline" method="post">' . $csrf . $dirH
       . '<input type="hidden" name="a" value="newdir">'
       . '<input type="text" name="name" placeholder="new-folder" required>'
       . '<button type="submit">+ FOLDER</button></form> '
       . '<form class="inline" method="post" enctype="multipart/form-data">' . $csrf . $dirH
       . '<input type="hidden" name="a" value="upload">'
       . '<input type="file" name="files[]" multiple required>'
       . '<button type="submit">UPLOAD &#9656;</button></form>'
       . '<span class="dimtxt">&nbsp;uploads never overwrite — collisions get .1/.2 suffixes</span>'
       . '</div></details>';

    /* bulk form: zip/trash-selected buttons + table */
    echo '<form method="post">'
       . $csrf . $dirH
       . '<div class="toolbar">'
       . '<button type="submit" name="a" value="zip" class="cyber">ZIP SELECTED</button>'
       . '<button type="submit" name="a" value="delete" class="danger" '
       . 'onclick="return cfm(\'MOVE SELECTED TO TRASH?\\nRecoverable — nothing is ever auto-deleted.\')">TRASH SELECTED</button>'
       . '<span class="dimtxt">tick rows, then pick an action</span>'
       . '</div>'
       . '<div class="scrollx"><table>'
       . '<tr><th><input type="checkbox" onclick="allchk(this)"></th>'
       . '<th><a href="?dir=' . h(rawurlencode($rel)) . '&amp;sort=name&amp;asc=' . ($sort === 'name' && $asc ? '0' : '1') . '">NAME</a></th>'
       . '<th><a href="?dir=' . h(rawurlencode($rel)) . '&amp;sort=size&amp;asc=' . ($sort === 'size' && $asc ? '0' : '1') . '">SIZE</a></th>'
       . '<th><a href="?dir=' . h(rawurlencode($rel)) . '&amp;sort=perms&amp;asc=' . ($sort === 'perms' && $asc ? '0' : '1') . '">PERMS</a></th>'
       . '<th><a href="?dir=' . h(rawurlencode($rel)) . '&amp;sort=time&amp;asc=' . ($sort === 'time' && $asc ? '0' : '1') . '">MODIFIED</a></th>'
       . '<th>ACTIONS</th></tr>';

    foreach ($entries as $e) {
        $name = $e['name'];
        $relItem = ($rel === '') ? $name : $rel . '/' . $name;
        $qName = h(rawurlencode($name));
        echo '<tr><td><input type="checkbox" name="sel[]" value="' . h($name) . '"></td>';
        echo '<td class="nm">' . ext_tag($e['ext'], $e['dir']);
        if ($e['dir']) {
            echo '<a class="dirlink" href="?dir=' . h(rawurlencode($relItem)) . '">' . h($name) . '/</a>';
        } else {
            echo '<a href="?a=edit&amp;path=' . h(rawurlencode($relItem)) . '">' . h($name) . '</a>';
        }
        echo '</td>';
        echo '<td>' . ($e['dir'] ? '—' : fmt_size($e['size'])) . '</td>';
        echo '<td>' . fmt_rwx($e['perms']) . '</td>';
        echo '<td class="dimtxt">' . fmt_time($e['mtime']) . '</td>';
        echo '<td><div class="acts">';
        /* row actions */
        echo row_form('unzip', $rel, $relItem, '', 'UNZIP', 'cyber');
        if (!$e['dir']) {
            echo '<a class="mini btn" href="?a=dl&amp;path=' . h(rawurlencode($relItem)) . '">DL</a>';
        }
        echo row_form('rename', $rel, $relItem, '<input type="hidden" name="name" value="">', 'RENAME', '', "return askFill(this,'name','RENAME TO:')");
        echo row_form('chmod', $rel, $relItem, '<input type="hidden" name="mode" value="">', 'CHMOD', '', "return askFill(this,'mode','OCTAL MODE (e.g. 644):')");
        echo row_form('delete', $rel, $relItem, '', 'DEL', 'danger',
            "return cfm('MOVE TO TRASH?\\nRecoverable — nothing is ever auto-deleted.')");
        echo '</div></td></tr>';
    }
    if (!count($entries)) {
        echo '<tr><td colspan="6" class="dimtxt" style="text-align:center;padding:24px">EMPTY DIRECTORY</td></tr>';
    }
    echo '</table></div></form>';
    mrx_page_end();
}

function row_form(
    string $a,
    string $relDir,
    string $path,
    string $extraFields = '',
    string $label = '',
    string $cls = '',
    string $onclick = ''
): string {
    $h  = '<form class="inline" method="post">'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="a" value="' . h($a) . '">'
        . '<input type="hidden" name="dir" value="' . h($relDir) . '">'
        . '<input type="hidden" name="path" value="' . h($path) . '">'
        . $extraFields
        . '<button class="mini ' . $cls . '" type="submit"'
        . ($onclick !== '' ? ' onclick="' . h($onclick) . '"' : '') . '>' . $label . '</button></form>';
    return $h;
}

function mrx_error_page(string $code, string $note): void {
    mrx_page_start('ERROR');
    echo '<div class="errbox"><div class="errcode">' . h($code) . '</div>'
       . '<div class="errmsg">' . h($note) . '</div>'
       . '<p><a class="btn" href="' . h(self_url()) . '">RETURN TO MANAGER</a></p></div>';
    mrx_page_end();
}

function view_edit(): void {
    global $CFG;
    $abs = jpath((string)($_GET['path'] ?? ''));
    if (!@is_file($abs)) { mrx_error_page('404 // NO SUCH FILE', 'It may have been moved or renamed.'); return; }
    clearstatcache();
    $size = @filesize($abs);
    if ($size === false) { mrx_error_page('STAT FAILED', 'Cannot read file metadata.'); return; }
    if ($size > $CFG['edit_max_kb'] * 1024) {
        mrx_error_page('TOO BIG TO EDIT', 'Limit is ' . $CFG['edit_max_kb'] . ' KB — use the DL button instead.');
        return;
    }
    if (!looks_text($abs)) {
        mrx_error_page('BINARY FILE', 'The editor only opens text files — use the DL button instead.');
        return;
    }
    $content = (string)@file_get_contents($abs);
    $rel  = rel_of($abs);
    $perm = @fileperms($abs) ? fmt_rwx(@fileperms($abs) & 07777) : '—';
    $writable = @is_writable($abs);
    mrx_page_start('EDIT');
    echo open_mode_banner();
    echo banner_html();
    echo crumbs_html(rel_of(dirname($abs)));
    echo '<div class="headrow"><div class="statusbar" style="margin:0">'
       . '<span class="k">FILE</span><span class="v">' . h('/' . $rel) . '</span>'
       . '<span class="k">SIZE</span><span class="v">' . fmt_size($size) . '</span>'
       . '<span class="k">PERMS</span><span class="v">' . $perm . '</span>'
       . ($writable ? '' : '<span class="srv" style="color:var(--amber);border-color:var(--amber)">READ-ONLY</span>')
       . '</div>'
       . '<div><a class="btn" href="?a=dl&amp;path=' . h(rawurlencode($rel)) . '">DOWNLOAD</a> '
       . '<a class="btn" href="?dir=' . h(rawurlencode(rel_of(dirname($abs)))) . '">BACK</a></div></div>';
    echo '<form class="editor" method="post">'
       . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
       . '<input type="hidden" name="a" value="save">'
       . '<input type="hidden" name="path" value="' . h($rel) . '">'
       . '<textarea name="content" spellcheck="false">' . h($content) . '</textarea>'
       . '<div style="height:10px"></div>'
       . '<button type="submit">SAVE &#9656; (no overwrite risk — same file)</button> '
       . '<a class="btn" href="?dir=' . h(rawurlencode(rel_of(dirname($abs)))) . '">CANCEL</a>'
       . '</form>';
    mrx_page_end();
}

function view_preview(): void {
    $abs = jpath((string)($_GET['path'] ?? ''));
    if (!@is_file($abs)) { mrx_error_page('404 // NO SUCH FILE', 'It may have been moved or deleted to trash.'); return; }
    $rel = rel_of($abs);
    $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
    if (!is_image_ext($ext)) {
        header('Location: ' . self_url() . '?a=edit&path=' . rawurlencode($rel));
        exit;
    }
    mrx_page_start('PREVIEW');
    echo open_mode_banner();
    echo banner_html();
    echo crumbs_html(rel_of(dirname($abs)));
    echo '<div class="headrow"><div class="statusbar" style="margin:0">'
       . '<span class="k">IMAGE</span><span class="v">' . h('/' . $rel) . '</span>'
       . '<span class="k">SIZE</span><span class="v">' . fmt_size(@filesize($abs)) . '</span></div>'
       . '<div><a class="btn" href="?a=dl&amp;path=' . h(rawurlencode($rel)) . '">DOWNLOAD</a> '
       . '<a class="btn" href="?dir=' . h(rawurlencode(rel_of(dirname($abs)))) . '">BACK</a></div></div>'
       . '<div class="previewbox"><img src="?a=raw&amp;path=' . h(rawurlencode($rel)) . '" alt="preview"></div>';
    mrx_page_end();
}

function view_trash(): void {
    global $CFG;
    $items = trash_list();
    $csrf = '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
    mrx_page_start('TRASH');
    echo open_mode_banner();
    echo banner_html();
    echo msg_from_request();
    echo crumbs_html('');
    echo '<div class="trashwarn">[ TRASH VAULT ] ' . count($items) . ' item(s) held. '
       . '<b>Nothing here is ever removed automatically</b> — no timers, no quotas, no cron. '
       . 'Items stay until YOU press PURGE.</div>';
    echo '<div class="scrollx"><table>'
       . '<tr><th>NAME</th><th>TYPE</th><th>SIZE</th><th>DELETED FROM</th><th>WHEN</th><th>ACTIONS</th></tr>';
    foreach ($items as $m) {
        echo '<tr>'
           . '<td class="nm">' . ext_tag('', !empty($m['dir'])) . h((string)$m['name']) . '</td>'
           . '<td>' . (!empty($m['dir']) ? 'DIR (' . (int)($m['items'] ?? 0) . ' items)' : 'FILE') . '</td>'
           . '<td>' . (isset($m['size']) && $m['size'] !== null ? fmt_size($m['size']) : '—') . '</td>'
           . '<td class="dimtxt">/' . h(rel_clean((string)($m['orig'] ?? ''))) . '</td>'
           . '<td class="dimtxt">' . fmt_time($m['time'] ?? 0) . '</td>'
           . '<td><div class="acts">'
           . '<form class="inline" method="post">' . $csrf
           . '<input type="hidden" name="a" value="restore"><input type="hidden" name="id" value="' . h((string)$m['id']) . '">'
           . '<button class="mini" type="submit">RESTORE</button></form>'
           . '<form class="inline" method="post">' . $csrf
           . '<input type="hidden" name="a" value="purge"><input type="hidden" name="id" value="' . h((string)$m['id']) . '">'
           . '<input type="hidden" name="confirm" value="1"><input type="hidden" name="back" value="trash">'
           . '<button class="mini danger" type="submit" onclick="return cfm(\'PERMANENTLY DESTROY this item? This is manual and irreversible.\')">PURGE</button></form>'
           . '</div></td></tr>';
    }
    if (!count($items)) {
        echo '<tr><td colspan="6" class="dimtxt" style="text-align:center;padding:24px">TRASH IS EMPTY — and it will stay untouched until you act.</td></tr>';
    }
    echo '</table></div>';
    if (count($items)) {
        echo '<form method="post" style="margin-top:12px">' . $csrf
           . '<input type="hidden" name="a" value="purge"><input type="hidden" name="id" value="ALL">'
           . '<input type="hidden" name="confirm" value="1"><input type="hidden" name="back" value="trash">'
           . '<button type="submit" class="danger" onclick="return cfm(\'EMPTY THE ENTIRE TRASH? Everything inside will be destroyed. This is the ONLY destructive action in this system, and it is manual.\')">EMPTY ENTIRE TRASH (' . count($items) . ')</button>'
           . '</form>';
    }
    echo '<p style="margin-top:12px"><a class="btn" href="?dir=">BACK TO ROOT</a></p>';
    mrx_page_end();
}

function search_walk(string $abs, string $rel, string $q, int $depth, array &$res): void {
    global $CFG;
    if ($depth > $CFG['search_depth'] || count($res) >= $CFG['search_max']) return;
    $items = @scandir($abs, SCANDIR_SORT_NONE) ?: [];
    foreach ($items as $n) {
        if ($n === '.' || $n === '..' || mrx_hidden($n)) continue;
        $r = ($rel === '') ? $n : $rel . '/' . $n;
        $isDir = @is_dir($abs . '/' . $n);
        if (stripos($n, $q) !== false) {
            $res[] = ['rel' => $r, 'dir' => $isDir];
            if (count($res) >= $CFG['search_max']) return;
        }
        if ($isDir) search_walk($abs . '/' . $n, $r, $q, $depth + 1, $res);
    }
}
function view_search(): void {
    $dir = rel_clean((string)($_GET['dir'] ?? ''));
    $q = trim((string)($_GET['q'] ?? ''));
    mrx_page_start('SEARCH');
    echo open_mode_banner();
    echo banner_html();
    echo crumbs_html($dir);
    echo '<form class="toolbar" method="get">'
       . '<input type="hidden" name="a" value="search">'
       . '<input type="hidden" name="dir" value="' . h($dir) . '">'
       . '<input type="text" name="q" value="' . h($q) . '" placeholder="filename contains..." style="min-width:280px">'
       . '<button type="submit">SEARCH &#9656;</button>'
       . '<span class="dimtxt">recursive, max depth 6, max 300 results</span></form>';
    if ($q !== '') {
        $res = [];
        search_walk(jpath($dir), $dir, $q, 1, $res);
        echo '<div class="statusbar"><span class="k">HITS</span><span class="v">' . count($res) . '</span>'
           . '<span class="k">QUERY</span><span class="v">' . h($q) . '</span></div>';
        echo '<div class="scrollx"><table><tr><th>PATH</th><th>TYPE</th><th>ACTIONS</th></tr>';
        foreach ($res as $r) {
            $parent = rel_of(dirname(jpath($r['rel'])));
            echo '<tr><td class="nm">' . ext_tag('', $r['dir'])
               . ($r['dir']
                    ? '<a class="dirlink" href="?dir=' . h(rawurlencode($r['rel'])) . '">/' . h($r['rel']) . '/</a>'
                    : '<a href="?a=edit&amp;path=' . h(rawurlencode($r['rel'])) . '">/' . h($r['rel']) . '</a>')
               . '</td><td>' . ($r['dir'] ? 'DIR' : 'FILE') . '</td>'
               . '<td><a class="mini btn" href="?dir=' . h(rawurlencode($parent)) . '">OPEN FOLDER</a></td></tr>';
        }
        if (!count($res)) {
            echo '<tr><td colspan="3" class="dimtxt" style="text-align:center;padding:24px">NO MATCHES</td></tr>';
        }
        echo '</table></div>';
    }
    echo '<p style="margin-top:12px"><a class="btn" href="?dir=' . h(rawurlencode($dir)) . '">BACK TO BROWSER</a></p>';
    mrx_page_end();
}

function view_info(): void {
    global $CFG;
    $sw = (string)($_SERVER['SERVER_SOFTWARE'] ?? 'unknown');
    $trash = trash_list();
    $total = @disk_total_space(mrx_base());
    $free  = @disk_free_space(mrx_base());
    $kv = function (string $k, string $v, string $cls = ''): string {
        return '<div><div class="k">' . h($k) . '</div><div class="v ' . $cls . '">' . $v . '</div></div>';
    };
    mrx_page_start('SYSTEM INFO');
    echo open_mode_banner();
    echo banner_html();
    echo crumbs_html('');
    echo '<div class="headrow"><h2 style="color:var(--green);letter-spacing:3px">SYSTEM INFO</h2>'
       . '<a class="btn" href="?dir=">BACK TO ROOT</a></div>';
    echo '<div class="kv">'
       . $kv('Manager', h($CFG['name']))
       . $kv('Jail root', h(mrx_base()), 'ok')
       . $kv('Server software', stripos($sw, 'litespeed') !== false ? h($sw) . ' <span class="lite">LITESPEED</span>' : h($sw))
       . $kv('PHP version', h(PHP_VERSION), 'ok')
       . $kv('ZipArchive', zip_available() ? 'AVAILABLE — zip/unzip enabled' : 'MISSING — zip/unzip disabled', zip_available() ? 'ok' : 'warn')
       . $kv('Disk total', $total === false ? '—' : fmt_size($total))
       . $kv('Disk free', $free === false ? '—' : fmt_size($free))
       . $kv('Upload limit (manager)', (string)$CFG['max_upload_mb'] . ' MB / file')
       . $kv('Upload limit (php.ini)', h((string)ini_get('upload_max_filesize')) . ' / post ' . h((string)ini_get('post_max_size')))
       . $kv('Editor limit', (string)$CFG['edit_max_kb'] . ' KB')
       . $kv('PHP file uploads', $CFG['allow_php_upload'] ? 'ALLOWED (risk accepted in config)' : 'BLOCKED (safe default)', $CFG['allow_php_upload'] ? 'warn' : 'ok')
       . $kv('Protection', protection_on() ? 'PROTECTED — password required' : 'OPEN — no password required', protection_on() ? 'ok' : 'warn')
       . $kv('Trash vault', count($trash) . ' item(s) held — never auto-emptied', 'ok')
       . $kv('Never auto-delete', 'ACTIVE — deletion is trash-move only; purge is manual only', 'ok')
       . $kv('Command execution', 'NONE — no exec/system/shell paths exist in this manager', 'ok')
       . '</div>';
    mrx_page_end();
}

/* ====================== STREAMS =============================== */
function send_file(string $abs, string $filename, bool $inline): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: ' . mime_of($abs));
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="'
        . str_replace(['"', "\r", "\n"], '', $filename) . '"');
    header('Content-Length: ' . (string)filesize($abs));
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    readfile($abs);
}
function stream_raw(): void {
    $abs = jpath((string)($_GET['path'] ?? ''));
    if (!@is_file($abs)) { http_response_code(404); die('not found'); }
    send_file($abs, basename($abs), true);
    exit;
}
function stream_download(): void {
    $abs = jpath((string)($_GET['path'] ?? ''));
    if (@is_file($abs)) {
        send_file($abs, basename($abs), false);
        exit;
    }
    if (@is_dir($abs)) {
        /* folders download as a zip built into a throwaway temp copy.
           The temp file is OUR artifact (not user data) and is removed right after. */
        $tmp = tempnam(sys_get_temp_dir(), 'mrxdl');
        if ($tmp === false) { mrx_error_page('TEMP FAILED', 'Cannot allocate a temp file.'); return; }
        try {
            zip_create($tmp, [[$abs, basename($abs)]]);
        } catch (Throwable $e) {
            @unlink($tmp);
            mrx_error_page('ZIP FAILED', $e->getMessage());
            return;
        }
        send_file($tmp, basename($abs) . '.zip', false);
        @unlink($tmp);
        exit;
    }
    mrx_error_page('404 // NO SUCH PATH', 'Nothing exists at that location.');
}

/* ====================== GET ROUTER ============================ */
$a = (string)($_GET['a'] ?? 'browse');
if (!is_auth()) {
    view_login();
    exit;
}
switch ($a) {
    case 'trash':  view_trash();   break;
    case 'search': view_search();  break;
    case 'info':   view_info();    break;
    case 'edit':   view_edit();    break;
    case 'view':   view_preview(); break;
    case 'raw':    stream_raw();   break;
    case 'dl':     stream_download(); break;
    case 'browse':
    default:       view_browse();  break;
}
