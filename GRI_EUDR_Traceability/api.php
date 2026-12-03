<?php
/**
 * JSON API (every action except me/login needs a signed-in user; POST needs the X-CSRF-Token header)
 *   GET  api.php?action=me                                  -> session state
 *   POST api.php?action=login   {id, pin}                   -> sign in with user master ID / e-mail + PIN
 *   POST api.php?action=logout
 *   GET  api.php?action=trace&mode=shipment|order|serial|po&ids=15623,15624[&fresh=1][&demo=1]
 *        mode=po&ids=R7402 -> every tyre that contains rubber received on that purchase order
 *   GET  api.php?action=tree&order=N2611160019&rel=*&seq=*  -> compound genealogy of one tyre shop order
 *   GET  api.php?action=grn                                 -> EUDR GRN register (CSV text)
 *   POST api.php?action=report  {type, ...}                 -> registers a generated report, returns its number   (role user)
 *   POST api.php?action=log     {event, ...}                -> client-side events for the audit trail
 *   GET  api.php?action=sql&mode=shipment&n=1               -> the generated SQL (for PL/SQL Developer)          (admin)
 *   admin.users | admin.access | admin.audit | admin.reports | admin.verify | admin.system | admin.cache | admin.register
 */
declare(strict_types=1);
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/queries.php';
require __DIR__ . '/lib/demo.php';
require __DIR__ . '/lib/store.php';
require __DIR__ . '/lib/auth.php';

$cfg = require __DIR__ . '/config/config.php';
date_default_timezone_set($cfg['timezone']);
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $body): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function csvOut(string $name, array $head, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $f = fopen('php://output', 'w');
    fwrite($f, "\xEF\xBB\xBF");
    fputcsv($f, $head);
    foreach ($rows as $r) {
        $line = [];
        foreach ($head as $h) {
            $v = (string)($r[$h] ?? '');
            // neutralise spreadsheet formulas in user-controlled text
            $line[] = ($v !== '' && strpos('=+-@', $v[0]) !== false) ? "'" . $v : $v;
        }
        fputcsv($f, $line);
    }
    exit;
}

function body(): array
{
    $in = json_decode((string)file_get_contents('php://input'), true);
    return is_array($in) ? $in : [];
}

/** 'YYYY-MM-DD' in the site time zone -> UTC 'Y-m-d H:i:s' (start or end of that day). */
function dayUtc(?string $d, bool $end): ?string
{
    if (!$d || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return null;
    $t = strtotime($d . ($end ? ' 23:59:59' : ' 00:00:00'));
    return $t === false ? null : gmdate('Y-m-d H:i:s', $t);
}

$action = (string)($_GET['action'] ?? 'trace');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$mode   = (string)($_GET['mode'] ?? 'shipment');
$auth   = new Auth($cfg);
$user   = null;

try {
    // ------------------------------------------------------------------ session
    if ($action === 'me') {
        $user = $auth->user();
        out(200, [
            'authEnabled' => $auth->enabled(),
            'user' => $user ? ['key' => $user['key'], 'name' => $user['name'], 'email' => $user['email'], 'role' => $user['role']] : null,
            'csrf' => $user ? $auth->csrf() : null,
            'demoLogin' => $auth->enabled() && !$user && $auth->store()->isDemo(),
            'company' => $cfg['company_name'],
        ]);
    }
    if ($action === 'login') {
        if ($method !== 'POST') out(405, ['error' => 'POST only']);
        if (!$auth->enabled()) out(400, ['error' => 'Login is disabled in config']);
        $in = body();
        $u = $auth->login((string)($in['id'] ?? ''), (string)($in['pin'] ?? ''));
        out(200, ['user' => ['key' => $u['key'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role']], 'csrf' => $auth->csrf()]);
    }

    $user = $auth->user();
    if (!$user) out(401, ['error' => 'Please sign in.', 'login' => true]);
    if ($method === 'POST') $auth->checkCsrf();
    $post = function () use ($method) { if ($method !== 'POST') out(405, ['error' => 'POST only']); };
    $need = function (string $role) use ($auth, $user, $action) {
        if (!$auth->can($user, $role)) {
            $auth->audit($user, 'ACCESS_DENIED', $action, ['needs' => $role], 'DENIED');
            out(403, ['error' => "Your role ({$user['role']}) cannot do this."]);
        }
    };

    if ($action === 'logout') { $post(); $auth->logout(); out(200, ['ok' => true]); }

    // The session is not written to after this point: release its lock so a 4-minute trace
    // does not block the same user's other requests.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    // ------------------------------------------------------------------ report register + client events
    if ($action === 'report') {
        $post(); $need('user');
        $in = body();
        $types = ['XLSX', 'CSV', 'JSON', 'PDF_ALL', 'PDF_CONFIRMATION', 'JSON_CONFIRMATION', 'PDF_COMPOUND'];
        if (!in_array($in['type'] ?? '', $types, true)) out(400, ['error' => 'Unknown report type']);
        $d = [
            'type' => $in['type'], 'mode' => substr((string)($in['mode'] ?? ''), 0, 20),
            'ids' => is_array($in['ids'] ?? null) ? implode(',', array_map('strval', $in['ids'])) : (string)($in['ids'] ?? ''),
            'tyres' => (int)($in['tyres'] ?? 0), 'rows' => (int)($in['rows'] ?? 0),
            'rubberKg' => round((float)($in['rubberKg'] ?? 0), 3), 'matchedPct' => round((float)($in['matchedPct'] ?? 0), 2),
            'register' => (string)($in['register'] ?? ''), 'fileName' => (string)($in['fileName'] ?? ''),
            'dataGenerated' => (string)($in['dataGenerated'] ?? ''), 'dataSource' => !empty($in['demo']) ? 'DEMO' : 'IFS',
        ];
        try {
            $r = $auth->store()->addReport($user, $d);
        } catch (Throwable $e) {
            if ($auth->enabled()) throw $e;
            $r = ['reportNo' => $cfg['report_prefix'] . '-' . date('Ymd-His'), 'tsUtc' => Store::now()];   // local mode without a store
        }
        $auth->audit($user, 'REPORT_GENERATED', $r['reportNo'], $d + ['serial' => substr((string)($in['serial'] ?? ''), 0, 60)]);
        out(200, $r + ['generatedBy' => $user['name'], 'generatedAt' => date('Y-m-d H:i')]);
    }

    if ($action === 'log') {
        $post();
        $in = body();
        $events = ['REGISTER_LOADED_LOCAL', 'CONFIRMATION_VIEWED', 'COMPOUND_TREE_VIEWED_CACHED'];
        if (!in_array($in['event'] ?? '', $events, true)) out(400, ['error' => 'Unknown event']);
        $detail = [];
        foreach ((array)($in['detail'] ?? []) as $k => $v) {
            if (is_scalar($v) && count($detail) < 12) $detail[substr((string)$k, 0, 30)] = substr((string)$v, 0, 200);
        }
        $auth->audit($user, $in['event'], substr((string)($in['target'] ?? ''), 0, 200), $detail);
        out(200, ['ok' => true]);
    }

    // ------------------------------------------------------------------ admin
    if (strpos($action, 'admin.') === 0) {
        $need('admin');
        $st = $auth->store();

        if ($action === 'admin.users') {
            $q = trim((string)($_GET['q'] ?? ''));
            $acc = []; foreach ($st->accessAll() as $a) $acc[$a['user_key']] = $a;
            $last = $st->lastLogins();
            $boot = array_map('strtolower', $cfg['auth']['admins']);
            if ($st->isDemo()) $boot[] = 'demo.admin';
            $rows = []; $seen = [];
            foreach ($st->listMasterUsers($q, 300) as $m) {
                $a = $acc[$m['key']] ?? null; $seen[$m['key']] = true;
                $isBoot = (bool)array_intersect($boot, array_merge([$m['key'], $m['email']], $m['logins']));
                $rows[] = ['key' => $m['key'], 'name' => $m['name'], 'email' => $m['email'], 'masterActive' => $m['active'], 'inMaster' => true,
                    'role' => $isBoot ? 'admin' : ($a['role'] ?? null), 'accessActive' => $isBoot ? true : ($a ? (int)$a['active'] === 1 : false),
                    'fixed' => $isBoot, 'note' => $a['note'] ?? '', 'grantedBy' => $a['granted_by'] ?? '', 'grantedAt' => $a['granted_at'] ?? '',
                    'updatedBy' => $a['updated_by'] ?? '', 'updatedAt' => $a['updated_at'] ?? '', 'lastLogin' => $last[$m['key']] ?? null];
            }
            foreach ($acc as $k => $a) {          // access rows whose user is not in the listed master page
                if (isset($seen[$k])) continue;
                if ($q !== '' && stripos($k . ' ' . $a['user_name'] . ' ' . $a['email'], $q) === false) continue;
                $rows[] = ['key' => $k, 'name' => $a['user_name'], 'email' => $a['email'], 'masterActive' => null, 'inMaster' => null,
                    'role' => $a['role'], 'accessActive' => (int)$a['active'] === 1, 'fixed' => false, 'note' => $a['note'] ?? '',
                    'grantedBy' => $a['granted_by'] ?? '', 'grantedAt' => $a['granted_at'] ?? '', 'updatedBy' => $a['updated_by'] ?? '',
                    'updatedAt' => $a['updated_at'] ?? '', 'lastLogin' => $last[$k] ?? null];
            }
            out(200, ['rows' => $rows, 'openAccess' => !empty($cfg['auth']['open_access']), 'defaultRole' => $cfg['auth']['default_role']]);
        }

        if ($action === 'admin.access') {
            $post();
            $in = body();
            $key = strtolower(trim((string)($in['key'] ?? '')));
            $role = (string)($in['role'] ?? '');
            if ($key === '' || strlen($key) > 200 || !isset(Auth::RANK[$role])) out(400, ['error' => 'User and role are required']);
            $active = !empty($in['active']);
            if ($key === $user['key'] && (!$active || $role !== 'admin')) out(400, ['error' => 'You cannot remove your own admin access.']);
            $before = $st->access($key);
            $st->saveAccess($key, substr((string)($in['name'] ?? ''), 0, 200), substr((string)($in['email'] ?? ''), 0, 200), $role, $active,
                substr((string)($in['note'] ?? ''), 0, 400), $user['key']);
            $auth->audit($user, !$before ? 'ACCESS_GRANTED' : ($active ? 'ACCESS_CHANGED' : 'ACCESS_REVOKED'), $key, [
                'role' => $role, 'active' => $active,
                'before' => $before ? ['role' => $before['role'], 'active' => (int)$before['active'] === 1] : null,
                'note' => substr((string)($in['note'] ?? ''), 0, 200),
            ]);
            out(200, ['ok' => true]);
        }

        if ($action === 'admin.audit' || $action === 'admin.reports') {
            $isAudit = $action === 'admin.audit';
            $f = ['from' => dayUtc($_GET['from'] ?? null, false), 'to' => dayUtc($_GET['to'] ?? null, true),
                  'user' => strtolower(trim((string)($_GET['user'] ?? ''))), 'q' => trim((string)($_GET['q'] ?? ''))];
            if ($isAudit) { $f['action'] = (string)($_GET['act'] ?? ''); $f['result'] = (string)($_GET['result'] ?? ''); }
            else $f['type'] = (string)($_GET['type'] ?? '');
            if (($_GET['format'] ?? '') === 'csv') {
                $res = $isAudit ? $st->auditList($f, 50000, 0) : $st->reportList($f, 50000, 0);
                $auth->audit($user, $isAudit ? 'AUDIT_LOG_EXPORTED' : 'REPORT_REGISTER_EXPORTED', '', array_filter($f) + ['rows' => count($res['rows'])]);
                $head = $res['rows'] ? array_keys($res['rows'][0]) : ['id'];
                csvOut(($isAudit ? 'EUDR_audit_log_' : 'EUDR_report_register_') . date('Ymd_His') . '.csv', $head, $res['rows']);
            }
            $size = 100; $pg = max(0, (int)($_GET['page'] ?? 0));
            $res = $isAudit ? $st->auditList($f, $size, $pg * $size) : $st->reportList($f, $size, $pg * $size);
            out(200, $res + ['page' => $pg, 'pageSize' => $size] + ($isAudit ? ['actions' => $st->auditActions()] : []));
        }

        if ($action === 'admin.verify') {
            $r = $st->auditVerify();
            $auth->audit($user, 'AUDIT_CHAIN_VERIFIED', '', $r, $r['ok'] ? 'OK' : 'FAIL');
            out(200, $r);
        }

        if ($action === 'admin.system') {
            $files = glob($cfg['cache_dir'] . '/*.json') ?: [];
            $ifsFile = null; foreach ($cfg['db_config_paths'] as $p) if (is_file($p)) { $ifsFile = $p; break; }
            $reg = $cfg['grn_register'];
            $cols = null; $colErr = null;
            try { $cols = $st->masterColumns(); unset($cols['key']); } catch (Throwable $e) { $colErr = $e->getMessage(); }
            out(200, [
                'php' => PHP_VERSION, 'oci8' => Db::available(), 'ifsCredentials' => $ifsFile !== null,
                'storeDriver' => $st->driver(), 'storeDemo' => $st->isDemo(), 'allowDemo' => !empty($cfg['allow_demo']), 'forceDemo' => !empty($cfg['force_demo']),
                'userMaster' => $cfg['auth']['table'], 'userMasterColumns' => $cols, 'userMasterError' => $colErr,
                'openAccess' => !empty($cfg['auth']['open_access']), 'fixedAdmins' => $cfg['auth']['admins'],
                'idleMinutes' => $cfg['auth']['idle_minutes'], 'maxFails' => $cfg['auth']['max_fails'], 'lockMinutes' => $cfg['auth']['lock_minutes'],
                'cacheWritable' => is_writable($cfg['cache_dir']), 'cacheFiles' => count($files), 'cacheBytes' => array_sum(array_map('filesize', $files)),
                'cacheTtl' => $cfg['cache_ttl'],
                'register' => is_file($reg) ? ['file' => basename($reg), 'modified' => date('Y-m-d H:i', (int)filemtime($reg)),
                    'rows' => max(0, count(file($reg, FILE_SKIP_EMPTY_LINES)) - 1)] : null,
                'site' => $cfg['site'], 'timezone' => $cfg['timezone'],
                'stats30' => $st->stats(gmdate('Y-m-d H:i:s', time() - 30 * 86400)),
            ]);
        }

        if ($action === 'admin.cache') {
            $post();
            $n = 0;
            foreach (glob($cfg['cache_dir'] . '/*.json') ?: [] as $f) { if (@unlink($f)) $n++; }
            $auth->audit($user, 'CACHE_CLEARED', '', ['files' => $n]);
            out(200, ['ok' => true, 'files' => $n]);
        }

        if ($action === 'admin.register') {
            $post();
            $csv = (string)(body()['csv'] ?? '');
            if (strlen($csv) > 5 * 1024 * 1024) out(400, ['error' => 'File larger than 5 MB']);
            $first = strtolower((string)strtok($csv, "\n"));
            if ($csv === '' || strpos($first, 'grn') === false) out(400, ['error' => 'The first line must be the header with a "GRN No" column']);
            $file = $cfg['grn_register'];
            if (is_file($file)) @copy($file, preg_replace('/\.csv$/i', '', $file) . '.' . date('Ymd_His') . '.bak.csv');
            if (@file_put_contents($file, $csv) === false) out(500, ['error' => 'Could not write ' . basename($file) . ' (folder permissions)']);
            $rows = max(0, count(array_filter(explode("\n", $csv), 'trim')) - 1);
            $auth->audit($user, 'REGISTER_SAVED', basename($file), ['rows' => $rows, 'sha256' => hash('sha256', $csv), 'source' => substr((string)(body()['source'] ?? ''), 0, 150)]);
            out(200, ['ok' => true, 'rows' => $rows]);
        }
        out(400, ['error' => 'Unknown admin action']);
    }

    // ------------------------------------------------------------------ IFS data
    if (!in_array($mode, ['shipment', 'order', 'serial', 'po'], true)) out(400, ['error' => 'Unknown mode']);
    // Demo data only where allowed (local preview). On the server a missing oci8 is an error, never fake data.
    $allowDemo = !empty($cfg['allow_demo']);
    $demo = !empty($cfg['force_demo']) || ($allowDemo && (!empty($_GET['demo']) || !Db::available()));
    if (!$demo && !Db::available()) out(500, ['error' => 'PHP oci8 extension is not installed on this server']);
    @set_time_limit(300);   // deep genealogy walks can take a while on large shipments

    if ($action === 'sql') {
        $need('admin');
        $auth->audit($user, 'SQL_VIEWED', $mode);
        header('Content-Type: text/plain; charset=utf-8');
        echo ($_GET['what'] ?? '') === 'tree' ? Queries::tree($cfg)
            : Queries::trace($cfg, $mode, max(1, min((int)($_GET['n'] ?? 1), $mode === 'po' ? $cfg['max_po_ids'] : $cfg['max_ids'])));
        exit;
    }

    if ($action === 'grn') {
        $file = $cfg['grn_register'];
        if (is_file($file)) out(200, ['source' => basename($file), 'csv' => file_get_contents($file)]);
        if ($demo) out(200, ['source' => 'demo register', 'csv' => Demo::registerCsv()]);
        out(200, ['source' => null, 'csv' => '']);
    }

    if ($action === 'tree') {
        $o = (string)($_GET['order'] ?? ''); $r = (string)($_GET['rel'] ?? '*'); $s = (string)($_GET['seq'] ?? '*');
        foreach ([$o, $r, $s] as $v) {
            if (!preg_match('/^[A-Za-z0-9._\-\/*]{1,50}$/', $v)) out(400, ['error' => 'Invalid shop order']);
        }
        $t0 = microtime(true);
        $cacheFile = $cfg['cache_dir'] . '/tree_' . md5(json_encode([$cfg['cache_version'], $o, $r, $s, $demo])) . '.json';
        if (empty($_GET['fresh']) && is_file($cacheFile) && time() - filemtime($cacheFile) < $cfg['cache_ttl']) {
            $body = json_decode((string)file_get_contents($cacheFile), true);
            $body['cached'] = true;
        } else {
            $edges = $demo ? Demo::tree($o) : (new Db($cfg))->fetchAll(Queries::tree($cfg), ['o' => $o, 'r' => $r, 's' => $s]);
            $body = ['order' => $o, 'demo' => $demo, 'generated' => date('c'), 'seconds' => round(microtime(true) - $t0, 2),
                     'rrbFamily' => $cfg['rrb_family'], 'edges' => $edges, 'cached' => false];
            @file_put_contents($cacheFile, json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        $auth->audit($user, 'COMPOUND_TREE_VIEWED', $o, ['edges' => count($body['edges']), 'cached' => $body['cached'], 'demo' => $demo]);
        out(200, $body);
    }

    if ($action !== 'trace') out(400, ['error' => 'Unknown action']);

    // ---- validate ids: split on comma / whitespace, dedupe, whitelist characters
    $ids = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', (string)($_GET['ids'] ?? '')))));
    $label = $mode === 'po' ? 'purchase order' : $mode;
    $max = $mode === 'po' ? $cfg['max_po_ids'] : $cfg['max_ids'];
    if (!$ids) out(400, ['error' => 'Enter at least one ' . $label . ' number']);
    if (count($ids) > $max) out(400, ['error' => "Max $max per run"]);
    foreach ($ids as $id) {
        $ok = $mode === 'shipment' ? ctype_digit($id) : preg_match('/^[A-Za-z0-9._\-\/]{1,50}$/', $id);
        if (!$ok) out(400, ['error' => "Invalid $label number: " . substr($id, 0, 50)]);
    }

    $t0 = microtime(true);
    $key = md5(json_encode([$cfg['cache_version'], $mode, $ids, $demo]));
    $cacheFile = $cfg['cache_dir'] . "/$key.json";
    if (empty($_GET['fresh']) && is_file($cacheFile) && time() - filemtime($cacheFile) < $cfg['cache_ttl']) {
        $body = json_decode((string)file_get_contents($cacheFile), true);
        $body['cached'] = true;
    } else {
        if ($demo) {
            $rows = Demo::trace($mode, $ids);
        } else {
            $binds = [];
            foreach ($ids as $i => $id) $binds["id$i"] = $id;
            $rows = (new Db($cfg))->fetchAll(Queries::trace($cfg, $mode, count($ids)), $binds);
        }
        $body = [
            'mode'      => $mode,
            'ids'       => $ids,
            'demo'      => $demo,
            'generated' => date('c'),
            'seconds'   => round(microtime(true) - $t0, 2),
            'header'    => [
                'companyCode' => $cfg['company_code'], 'companyLabel' => $cfg['company_label'],
                'plantCode'   => $cfg['plant_code'],   'plantLabel'   => $cfg['plant_label'],
                'companyName' => $cfg['company_name'],
            ],
            'rows'      => $rows,
            'cached'    => false,
        ];
        @file_put_contents($cacheFile, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $auth->audit($user, 'TRACE_RUN', $mode . ' ' . implode(',', $ids), [
        'rows' => count($body['rows']), 'seconds' => $body['seconds'], 'cached' => $body['cached'], 'demo' => $demo, 'fresh' => !empty($_GET['fresh']),
    ]);
    out(200, $body);
} catch (AuthError $e) {
    out($e->status, ['error' => $e->getMessage(), 'login' => $e->status === 401]);
} catch (Throwable $e) {
    try {
        if ($user && !in_array($action, ['me', 'login'], true)) $auth->audit($user, 'ERROR', $action, ['message' => substr($e->getMessage(), 0, 300)], 'FAIL');
    } catch (Throwable $e2) { /* the audit store itself may be the failure */ }
    $msg = $e->getMessage();
    if (!$user) {                       // not signed in: keep driver / server details in the PHP error log only
        error_log('EUDR platform: ' . $msg);
        $msg = preg_replace('/:.*$/s', '', $msg) . (strpos($msg, ':') !== false ? ' (details in the PHP error log).' : '');
    }
    out(500, ['error' => $msg]);
}
