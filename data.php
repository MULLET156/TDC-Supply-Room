<?php
/*
 * TDC Supply Room – data access, in one place.
 *
 * Every read and write of the database goes through the functions in this file:
 * the connection and tables, the JSON documents (products, log, orders and the rest),
 * product photos, sign-in sessions and rate limits, and the keys saved from Setup.
 * Nothing else in the app runs SQL. What is stored is listed in README.md ("What the app stores").
 * When the Supply Room becomes a TDC Office module (PLAN.md, phase 6), this is the file to replace.
 */

declare(strict_types=1);

/* ---------- keys pasted in Setup › Data collection ----------
 * Kept in their own table (sr_secrets), which the page's data calls can't read: the page only ever
 * learns whether a key is set and its last 4 characters. */
const SECRET_NAMES = ['SERVICES_OFF', 'APIFY_TOKEN', 'ANTHROPIC_API_KEY', 'OPENAI_API_KEY', 'GEMINI_API_KEY', 'AI_PROVIDER', 'MCP_KEY', 'SCRAPINGBEE_KEY', 'BRIGHTDATA_KEY', 'BRIGHTDATA_ZONE', 'PAGE_SERVICE', 'PAGE_PRIORITY', 'SEARCH_SERVICE', 'EXT_KEY', 'TILE_TOKEN'];
function secret_pdo(): ?PDO {
    if (isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) return $GLOBALS['pdo'];
    static $p = null; if ($p) return $p;
    if (!defined('DB_HOST') && cfg('DB_DRIVER') !== 'sqlite') return null;
    try { $p = connect(); } catch (Throwable $e) { return null; }
    return $p;
}
function secret_get(string $name): string {
    static $cache = null;
    if (isset($GLOBALS['tdc_secrets_dirty'])) { $cache = null; unset($GLOBALS['tdc_secrets_dirty']); }
    if ($cache === null) {
        $cache = []; $pdo = secret_pdo();
        if ($pdo) { try { foreach ($pdo->query('SELECT k, v FROM sr_secrets') as $r) $cache[$r['k']] = (string)$r['v']; } catch (Throwable $e) {} }
    }
    return $cache[$name] ?? '';
}
function secret_set(PDO $pdo, string $name, string $value): void {
    if (!in_array($name, SECRET_NAMES, true)) return;
    $pdo->prepare('DELETE FROM sr_secrets WHERE k = ?')->execute([$name]);
    if ($value !== '') $pdo->prepare('INSERT INTO sr_secrets (k, v) VALUES (?, ?)')->execute([$name, $value]);
    $GLOBALS['tdc_secrets_dirty'] = true;
}
function secret_source(string $name): string {
    if (defined($name) && trim((string)constant($name)) !== '') return 'config';
    return secret_get($name) !== '' ? 'setup' : '';
}

/* ---------- database ---------- */
// Shared hosting limits how many database connections can be open at once, so a
// busy moment is retried a few times before giving up.
function connect(): PDO {
    $pdo = null; $lastErr = null;
    for ($try = 0; $try < 6 && $pdo === null; $try++) {
        if ($try > 0) usleep(random_int(150000, 350000) * $try);
        try {
            if (cfg('DB_DRIVER') === 'sqlite') {
                $pdo = new PDO('sqlite:' . DB_SQLITE_PATH);
            } else {
                $pdo = new PDO(
                    'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                    DB_USER, DB_PASS,
                    [PDO::ATTR_EMULATE_PREPARES => false]
                );
            }
        } catch (Throwable $e) { $lastErr = $e; $pdo = null; }
    }
    if ($pdo === null) {
        $msg = $lastErr ? $lastErr->getMessage() : '';
        // 1040 too many connections / 1203 max_user_connections: busy, not misconfigured
        if (preg_match('/\b(1040|1203)\b|max_user_connections|Too many connections/i', $msg)) {
            fail(503, 'db_busy', 'The database is busy. Try again in a moment.');
        }
        fail(500, 'db_connect', 'Could not connect to the database. Check the DB_ settings in config.php.');
    }
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    try { ensure_schema($pdo); }
    catch (Throwable $e) { error_log('tdc schema: ' . $e->getMessage()); fail(500, 'db_schema', 'Could not set up the database tables.'); }
    return $pdo;
}
function is_sqlite(PDO $pdo): bool { return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }

function ensure_schema(PDO $pdo): void {
    $cs = is_sqlite($pdo) ? '' : ' DEFAULT CHARSET=utf8mb4';
    $blob = is_sqlite($pdo) ? 'BLOB' : 'LONGBLOB';
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_docs (
        col VARCHAR(32) NOT NULL,
        id VARCHAR(191) NOT NULL,
        data LONGTEXT NOT NULL,
        at_key VARCHAR(64) NULL,
        rev BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (col, id)
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_meta (
        k VARCHAR(32) NOT NULL PRIMARY KEY,
        v BIGINT NOT NULL DEFAULT 0
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_tokens (
        token_hash CHAR(64) NOT NULL PRIMARY KEY,
        pw_fp CHAR(16) NOT NULL,
        expires BIGINT NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_fails (
        ip VARCHAR(64) NOT NULL,
        ts BIGINT NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_secrets (
        k VARCHAR(64) NOT NULL PRIMARY KEY,
        v TEXT NOT NULL
    )$cs");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sr_blobs (
        id CHAR(32) NOT NULL PRIMARY KEY,
        mime VARCHAR(64) NOT NULL,
        bytes $blob NOT NULL,
        created BIGINT NOT NULL
    )$cs");
    // Indexes: ignore "already exists" so this stays safe to run every time.
    foreach (['CREATE INDEX sr_docs_at ON sr_docs (col, at_key)',
              'CREATE INDEX sr_fails_ip ON sr_fails (ip, ts)'] as $sql) {
        try { $pdo->exec($sql); } catch (Throwable $e) { /* exists */ }
    }
    $has = $pdo->query("SELECT COUNT(*) AS n FROM sr_meta WHERE k = 'rev'")->fetch();
    if ((int)$has['n'] === 0) $pdo->exec("INSERT INTO sr_meta (k, v) VALUES ('rev', 0)");
}

/* ---------- sign-in (page) ---------- */
function pw_fp(): string { return substr(hash('sha256', 'tdc-supply|' . OFFICE_PASSWORD), 0, 16); }
function client_ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64); }
function is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}
function set_cookie(string $value, int $expires): void {
    setcookie(COOKIE, $value, [
        'expires' => $expires, 'path' => '/', 'secure' => is_https(),
        'httponly' => true, 'samesite' => 'Strict',
    ]);
}
function signed_in(PDO $pdo): bool {
    $t = $_COOKIE[COOKIE] ?? '';
    if (!is_string($t) || !preg_match('/^[a-f0-9]{64}$/', $t)) return false;
    $row = session_get($pdo, hash('sha256', $t));
    // A changed office password signs every device out (pw_fp no longer matches).
    return $row && $row['pw_fp'] === pw_fp() && (int)$row['expires'] > time();
}

/* ---------- documents ---------- */
function col_ok($c): string {
    if (!is_string($c) || !in_array($c, COLLECTIONS, true)) fail(400, 'invalid_argument', 'Unknown collection.');
    return $c;
}
function id_ok($id): string {
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9_\-.~:@+]{1,191}$/', $id) || $id === '.' || $id === '..') {
        fail(400, 'invalid_argument', 'Bad document id.');
    }
    return $id;
}
function data_ok($d): array {
    if (!is_array($d) || (count($d) > 0 && array_is_list($d))) fail(400, 'invalid_argument', 'Document must be an object.');
    return $d;
}
function enc(array $d): string {
    $j = json_encode((object)$d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($j === false || strlen($j) > MAX_DOC) fail(400, 'invalid_argument', 'Document too large.');
    return $j;
}
// "at" (a time stamp, number or text) is the one field that can be sorted and filtered.
function at_key(array $d): ?string {
    if (!isset($d['at'])) return null;
    if (is_int($d['at']) || is_float($d['at'])) return sprintf('%020d', (int)$d['at']);
    if (is_string($d['at'])) return substr($d['at'], 0, 64);
    return null;
}
function at_arg($v): string { return (is_int($v) || is_float($v)) ? sprintf('%020d', (int)$v) : (string)$v; }
function bump(PDO $pdo): int {
    $pdo->exec("UPDATE sr_meta SET v = v + 1 WHERE k = 'rev'");
    return (int)$pdo->query("SELECT v FROM sr_meta WHERE k = 'rev'")->fetch()['v'];
}
function current_rev(PDO $pdo): int { return (int)$pdo->query("SELECT v FROM sr_meta WHERE k = 'rev'")->fetch()['v']; }
function load(PDO $pdo, string $col, string $id): ?array {
    $st = $pdo->prepare('SELECT data FROM sr_docs WHERE col = ? AND id = ?');
    $st->execute([$col, $id]);
    $r = $st->fetch();
    return $r ? (json_decode($r['data'], true) ?: []) : null;
}
function save_raw(PDO $pdo, string $col, string $id, array $d): int {
    $rev = bump($pdo);
    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM sr_docs WHERE col = ? AND id = ?');
    $st->execute([$col, $id]);
    if ((int)$st->fetch()['n'] > 0) {
        $pdo->prepare('UPDATE sr_docs SET data = ?, at_key = ?, rev = ? WHERE col = ? AND id = ?')->execute([enc($d), at_key($d), $rev, $col, $id]);
    } else {
        $pdo->prepare('INSERT INTO sr_docs (col, id, data, at_key, rev) VALUES (?, ?, ?, ?, ?)')->execute([$col, $id, enc($d), at_key($d), $rev]);
    }
    return $rev;
}
function save(PDO $pdo, string $col, string $id, array $d): int {
    if ($col === 'supinfo') $d = keep_supplier_password($pdo, $id, $d);
    if ($pdo->inTransaction()) return save_raw($pdo, $col, $id, $d);
    $pdo->beginTransaction();
    try { $rev = save_raw($pdo, $col, $id, $d); $pdo->commit(); return $rev; }
    catch (Throwable $e) { $pdo->rollBack(); throw $e; }
}
function remove(PDO $pdo, string $col, string $id): int {
    $rev = bump($pdo);
    $pdo->prepare('DELETE FROM sr_docs WHERE col = ? AND id = ?')->execute([$col, $id]);
    return $rev;
}
function new_id(): string { return substr(bin2hex(random_bytes(10)), 0, 20); }
function all_docs(PDO $pdo, string $col): array {
    $st = $pdo->prepare('SELECT id, data FROM sr_docs WHERE col = ? ORDER BY id');
    $st->execute([$col]);
    $res = [];
    foreach ($st->fetchAll() as $row) $res[$row['id']] = json_decode($row['data'], true) ?: [];
    return $res;
}

/* ---------- supplier website passwords ----------
 * Saved with each supplier's details (supinfo), but never sent out with them: pages get
 * pwSet (true) and pwEnd (the last 2 characters). The whole password is only sent by
 * supplier_password(), when someone taps Show or Copy in Setup. */
function for_page(string $col, array $d): array {
    if ($col !== 'supinfo' || !array_key_exists('password', $d)) return $d;
    $pw = (string)$d['password']; unset($d['password']);
    if ($pw !== '') { $d['pwSet'] = true; $d['pwEnd'] = mb_substr($pw, -2); }
    return $d;
}
/* A save without a password field keeps the saved password (pages never have it to send back). */
function keep_supplier_password(PDO $pdo, string $id, array $d): array {
    unset($d['pwSet'], $d['pwEnd']);
    if (!array_key_exists('password', $d)) {
        $old = load($pdo, 'supinfo', $id);
        if ($old !== null && (string)($old['password'] ?? '') !== '') $d['password'] = (string)$old['password'];
    }
    return $d;
}
function supplier_password(PDO $pdo, string $id): string {
    $d = load($pdo, 'supinfo', $id);
    return (string)($d['password'] ?? '');
}

function read_get(PDO $pdo, array $r): array {
    $col = col_ok($r['col'] ?? null); $id = id_ok($r['id'] ?? null);
    $d = load($pdo, $col, $id);
    return ['exists' => $d !== null, 'data' => $d === null ? null : (object)for_page($col, $d)];
}
function read_query(PDO $pdo, array $r): array {
    $col = col_ok($r['col'] ?? null);
    $sql = 'SELECT id, data FROM sr_docs WHERE col = ?'; $args = [$col];
    foreach (($r['where'] ?? []) as $w) {
        if (!is_array($w) || count($w) !== 3 || $w[0] !== 'at') fail(400, 'invalid_argument', 'Unsupported filter.');
        $ops = ['<' => '<', '<=' => '<=', '>' => '>', '>=' => '>=', '==' => '='];
        if (!isset($ops[$w[1]])) fail(400, 'invalid_argument', 'Unsupported filter.');
        $sql .= ' AND at_key IS NOT NULL AND at_key ' . $ops[$w[1]] . ' ?'; $args[] = at_arg($w[2]);
    }
    $ob = $r['orderBy'] ?? null;
    if ($ob !== null) {
        if (!is_array($ob) || ($ob[0] ?? '') !== 'at') fail(400, 'invalid_argument', 'Unsupported order.');
        $sql .= ' ORDER BY at_key ' . ((($ob[1] ?? 'asc') === 'desc') ? 'DESC' : 'ASC') . ', id';
    } else {
        $sql .= ' ORDER BY id';
    }
    $lim = max(1, min(2000, (int)($r['limit'] ?? 2000)));
    $sql .= ' LIMIT ' . $lim;
    $st = $pdo->prepare($sql); $st->execute($args);
    $docs = [];
    foreach ($st->fetchAll() as $row) $docs[] = ['id' => $row['id'], 'data' => (object)for_page($col, json_decode($row['data'], true) ?: [])];
    return ['docs' => $docs];
}

/* ---------- photos ---------- */
const IMG_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
function blob_put(PDO $pdo, string $bytes, string $mime, ?string $id = null): string {
    if ($bytes === '' || strlen($bytes) > MAX_BLOB) fail(400, 'invalid_argument', 'That photo is too large (6 MB at most).');
    $mime = strtolower(trim(explode(';', $mime)[0]));
    if (!in_array($mime, IMG_TYPES, true)) $mime = sniff_mime($bytes) ?? '';
    if (!in_array($mime, IMG_TYPES, true)) fail(400, 'invalid_argument', 'Only JPEG, PNG, WebP or GIF pictures can be saved.');
    if ($id === null || !preg_match('/^[a-f0-9]{32}$/', $id)) $id = bin2hex(random_bytes(16));
    $pdo->prepare('DELETE FROM sr_blobs WHERE id = ?')->execute([$id]);
    $st = $pdo->prepare('INSERT INTO sr_blobs (id, mime, bytes, created) VALUES (?, ?, ?, ?)');
    $st->bindValue(1, $id); $st->bindValue(2, $mime); $st->bindValue(3, $bytes, PDO::PARAM_LOB); $st->bindValue(4, time());
    $st->execute();
    return $id;
}

/* ---------- sign-in sessions and limits ---------- */
function session_get(PDO $pdo, string $tokenHash): ?array {
    $st = $pdo->prepare('SELECT pw_fp, expires FROM sr_tokens WHERE token_hash = ?');
    $st->execute([$tokenHash]);
    return $st->fetch() ?: null;
}
function session_add(PDO $pdo, string $tokenHash, string $pwFp, int $expires): void {
    $pdo->prepare('DELETE FROM sr_tokens WHERE expires < ?')->execute([time()]);
    $pdo->prepare('INSERT INTO sr_tokens (token_hash, pw_fp, expires) VALUES (?, ?, ?)')->execute([$tokenHash, $pwFp, $expires]);
}
function session_remove(PDO $pdo, string $tokenHash): void {
    $pdo->prepare('DELETE FROM sr_tokens WHERE token_hash = ?')->execute([$tokenHash]);
}
/* Failed sign-ins per address, and other "how many in the last N seconds" limits (the Dashboard tiles use key "tdc-tiles"). */
function hits_count(PDO $pdo, string $key, int $window): int {
    $now = time();
    $pdo->prepare('DELETE FROM sr_fails WHERE ts < ?')->execute([$now - max($window, FAIL_WINDOW)]);
    $st = $pdo->prepare('SELECT COUNT(*) AS n FROM sr_fails WHERE ip = ? AND ts >= ?');
    $st->execute([$key, $now - $window]);
    return (int)$st->fetch()['n'];
}
function hits_add(PDO $pdo, string $key): void {
    $pdo->prepare('INSERT INTO sr_fails (ip, ts) VALUES (?, ?)')->execute([$key, time()]);
}

/* ---------- photos ---------- */
function blob_get(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare('SELECT mime, bytes FROM sr_blobs WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) return null;
    return ['mime' => (string)$row['mime'], 'bytes' => is_resource($row['bytes']) ? stream_get_contents($row['bytes']) : (string)$row['bytes']];
}
function blob_delete(PDO $pdo, string $id): void {
    if (preg_match('/^[a-f0-9]{32}$/', $id)) $pdo->prepare('DELETE FROM sr_blobs WHERE id = ?')->execute([$id]);
}
function blob_ids(PDO $pdo): array {
    return array_column($pdo->query('SELECT id FROM sr_blobs')->fetchAll(), 'id');
}
