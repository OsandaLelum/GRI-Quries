<?php
/**
 * Platform store on SQL Server (the CommonData database that holds AccessUserMaster):
 *   <prefix>UserAccess  who may use the EUDR platform and with which role
 *   <prefix>AuditLog    every login, trace, report, admin change (hash-chained, tamper-evident)
 *   <prefix>ReportLog   register of every report generated, with its report number
 * PDO only (pdo_sqlsrv or pdo_odbc). For local preview (allow_demo, no SQL Server config)
 * it falls back to a SQLite file with sample users.
 */
final class Store
{
    /** @var PDO */
    private $pdo;
    private $cfg;
    private $mssql;
    private $demo = false;
    private $cols = null;
    private static $inst = null;

    public static function get(array $cfg): Store
    {
        if (self::$inst === null) self::$inst = new Store($cfg);
        return self::$inst;
    }

    private function __construct(array $cfg)
    {
        $this->cfg = $cfg;
        $file = null;
        foreach ($cfg['store_config_paths'] as $p) {
            if (is_file($p)) { $file = $p; break; }
        }
        $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        try {
            if ($file !== null) {
                $c = require $file;
                $this->pdo = new PDO($c['dsn'], $c['user'] ?? null, $c['pass'] ?? null, $opt);
            } elseif (!empty($cfg['allow_demo'])) {
                $this->pdo = new PDO('sqlite:' . $cfg['demo_store'], null, null, $opt);
                $this->demo = true;
            } else {
                throw new RuntimeException('SQL Server credentials file not found (Secure/sqlsrv.php).');
            }
        } catch (PDOException $e) {
            throw new RuntimeException('Platform database connection failed: ' . $e->getMessage());
        }
        $this->mssql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite';
        $this->ensureSchema();
    }

    public function isDemo(): bool { return $this->demo; }
    public function driver(): string { return (string)$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME); }

    private function t(string $name): string
    {
        $n = $this->cfg['store_prefix'] . $name;
        return $this->mssql ? "dbo.$n" : $n;
    }

    private function run(string $sql, array $p = []): PDOStatement
    {
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values($p));
        return $st;
    }

    /** First column of the first row, cursor closed (SQL Server allows one open result set per connection). */
    private function one(string $sql, array $p = [])
    {
        $st = $this->run($sql, $p);
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v;
    }

    /** Page a "SELECT ... ORDER BY ..." statement. */
    private function page(string $sql, int $limit, int $offset): string
    {
        $limit = max(1, $limit); $offset = max(0, $offset);
        return $this->mssql ? "$sql OFFSET $offset ROWS FETCH NEXT $limit ROWS ONLY" : "$sql LIMIT $limit OFFSET $offset";
    }

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }

    // ------------------------------------------------------------------ schema
    private function ensureSchema(): void
    {
        $marker = $this->cfg['cache_dir'] . '/.schema_' . md5($this->driver() . $this->cfg['store_prefix'] . ($this->demo ? $this->cfg['demo_store'] : '')) . '_v1';
        if (is_file($marker) && (!$this->demo || is_file($this->cfg['demo_store']) && filesize($this->cfg['demo_store']) > 0)) return;
        $id  = $this->mssql ? 'INT IDENTITY(1,1) PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $s   = $this->mssql ? 'NVARCHAR' : 'VARCHAR';
        $ddl = [
            'UserAccess' => "user_key $s(200) NOT NULL PRIMARY KEY, user_name $s(200) NULL, email $s(200) NULL,
                role VARCHAR(20) NOT NULL, active INT NOT NULL, note $s(400) NULL,
                granted_by $s(200) NULL, granted_at CHAR(19) NULL, updated_by $s(200) NULL, updated_at CHAR(19) NULL",
            'AuditLog' => "id $id, ts_utc CHAR(19) NOT NULL, user_key $s(200) NULL, user_name $s(200) NULL, role VARCHAR(20) NULL,
                ip VARCHAR(64) NULL, user_agent $s(300) NULL, session_ref VARCHAR(16) NULL,
                action VARCHAR(40) NOT NULL, target $s(400) NULL, detail $s(2000) NULL, result VARCHAR(10) NOT NULL,
                prev_hash CHAR(64) NULL, row_hash CHAR(64) NOT NULL",
            'ReportLog' => "id $id, report_no VARCHAR(40) NOT NULL, ts_utc CHAR(19) NOT NULL, user_key $s(200) NULL, user_name $s(200) NULL,
                report_type VARCHAR(30) NOT NULL, trace_mode VARCHAR(20) NULL, trace_ids $s(1000) NULL,
                tyres INT NULL, row_count INT NULL, rubber_kg DECIMAL(18,3) NULL, matched_pct DECIMAL(6,2) NULL,
                register_source $s(200) NULL, file_name $s(300) NULL, data_generated VARCHAR(40) NULL, data_source VARCHAR(10) NULL",
        ];
        foreach ($ddl as $name => $cols) {
            $t = $this->t($name);
            if ($this->mssql) {
                $this->pdo->exec("IF OBJECT_ID('$t', 'U') IS NULL CREATE TABLE $t ($cols)");
            } else {
                $this->pdo->exec("CREATE TABLE IF NOT EXISTS $t ($cols)");
            }
        }
        $a = $this->t('AuditLog'); $r = $this->t('ReportLog'); $px = $this->cfg['store_prefix'];
        if ($this->mssql) {
            $this->pdo->exec("IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_{$px}Audit_ts') CREATE INDEX IX_{$px}Audit_ts ON $a (ts_utc, action)");
            $this->pdo->exec("IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_{$px}Report_ts') CREATE INDEX IX_{$px}Report_ts ON $r (ts_utc)");
        } else {
            $this->pdo->exec("CREATE INDEX IF NOT EXISTS IX_{$px}Audit_ts ON $a (ts_utc, action)");
            $this->pdo->exec("CREATE INDEX IF NOT EXISTS IX_{$px}Report_ts ON $r (ts_utc)");
            // sample user master for local preview only
            $this->pdo->exec("CREATE TABLE IF NOT EXISTS AccessUserMaster (UserID VARCHAR(50) PRIMARY KEY, FullName VARCHAR(200), Email VARCHAR(200), PIN VARCHAR(20), IsActive INT)");
            if (!(int)$this->one("SELECT COUNT(*) FROM AccessUserMaster")) {
                $this->pdo->exec("INSERT INTO AccessUserMaster VALUES
                    ('demo.admin', 'Demo Admin', 'demo.admin@example.com', '1234', 1),
                    ('demo.user', 'Demo User', 'demo.user@example.com', '2345', 1),
                    ('demo.viewer', 'Demo Viewer', 'demo.viewer@example.com', '3456', 1),
                    ('demo.nobody', 'Demo No Access', 'demo.nobody@example.com', '4567', 1),
                    ('demo.left', 'Demo Inactive', 'demo.left@example.com', '5678', 0)");
                $now = self::now();
                $this->run("INSERT INTO " . $this->t('UserAccess') . " (user_key, user_name, email, role, active, granted_by, granted_at) VALUES
                    ('demo.user', 'Demo User', 'demo.user@example.com', 'user', 1, 'seed', ?),
                    ('demo.viewer', 'Demo Viewer', 'demo.viewer@example.com', 'viewer', 1, 'seed', ?)", [$now, $now]);
            }
        }
        @file_put_contents($marker, self::now());
    }

    // ------------------------------------------------------------------ user master (AccessUserMaster)
    private function masterTable(): string
    {
        $t = $this->cfg['auth']['table'];
        if (!preg_match('/^[A-Za-z0-9_]+(\.[A-Za-z0-9_]+){0,2}$/', $t)) throw new RuntimeException("config auth.table is not a valid table name");
        if (!$this->mssql) { $p = explode('.', $t); return end($p); }
        return $t;
    }

    private function qcol(string $c): string { return $this->mssql ? "[$c]" : "\"$c\""; }

    /** Map of logical column -> real column of the user master, from config or auto-detected. */
    public function masterColumns(): array
    {
        if ($this->cols !== null) return $this->cols;
        $t = $this->masterTable();
        if ($this->mssql) {
            $p = explode('.', $t);
            $table = array_pop($p); $schema = $p ? array_pop($p) : 'dbo'; $db = $p ? array_pop($p) . '.' : '';
            $names = $this->run("SELECT COLUMN_NAME FROM {$db}INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION",
                [$schema, $table])->fetchAll(PDO::FETCH_COLUMN);
        } else {
            $names = array_column($this->pdo->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        }
        if (!$names) throw new RuntimeException("User master table $t not found or not readable");
        $find = function (array $cands) use ($names) {
            $hit = [];
            foreach ($cands as $c) foreach ($names as $n) {
                if (strcasecmp(str_replace('_', '', $n), $c) === 0 && !in_array($n, $hit, true)) $hit[] = $n;
            }
            return $hit;
        };
        $set = $this->cfg['auth']['columns'];
        $check = function ($v) use ($names) {
            foreach ((array)$v as $c) if (!in_array($c, $names, true)) throw new RuntimeException("config auth.columns: column '$c' not in user master");
            return $v;
        };
        $login = $set['login'] ? $check((array)$set['login'])
            : $find(['UserID', 'UserName', 'LoginName', 'LoginID', 'UserCode', 'EmpNo', 'EmployeeNo', 'EmpID', 'EmployeeID', 'EPFNo', 'EPF', 'Email', 'EmailAddress']);
        $pin   = $set['pin'] ? $check($set['pin']) : ($find(['PIN', 'UserPIN', 'PinNo', 'PinCode', 'PinNumber', 'AccessPIN', 'Password', 'Pwd'])[0] ?? null);
        $name  = $set['name'] ? $check($set['name']) : ($find(['FullName', 'Name', 'DisplayName', 'EmployeeName', 'EmpName', 'UserName'])[0] ?? null);
        $email = $set['email'] ? $check($set['email']) : ($find(['Email', 'EmailAddress', 'Mail'])[0] ?? null);
        $act   = $set['active'] ? $check($set['active']) : ($find(['IsActive', 'Active', 'Enabled', 'Status', 'UserStatus'])[0] ?? null);
        if (!$login || !$pin) {
            throw new RuntimeException('Could not detect the login / PIN columns of the user master: found (' . implode(', ', $names)
                . '). Set auth.columns in config/config.php.');
        }
        return $this->cols = ['login' => $login, 'pin' => $pin, 'name' => $name, 'email' => $email, 'active' => $act, 'key' => $login[0]];
    }

    private static function isActive($v): bool
    {
        if ($v === null) return true;
        return !in_array(strtolower(trim((string)$v)), ['0', 'n', 'no', 'false', 'inactive', 'disabled', 'd', 'i', 'blocked', 'locked'], true);
    }

    private function masterRow(array $r, array $c, bool $withPin = false): array
    {
        $logins = [];
        foreach ($c['login'] as $col) { $v = strtolower(trim((string)($r[$col] ?? ''))); if ($v !== '') $logins[] = $v; }
        $out = [
            'key'    => strtolower(trim((string)($r[$c['key']] ?? ''))),
            'name'   => trim((string)($c['name'] ? ($r[$c['name']] ?? '') : '')) ?: trim((string)($r[$c['key']] ?? '')),
            'email'  => strtolower(trim((string)($c['email'] ? ($r[$c['email']] ?? '') : ''))),
            'active' => $c['active'] ? self::isActive($r[$c['active']] ?? null) : true,
            'logins' => $logins,
        ];
        if ($withPin) $out['pin'] = (string)($r[$c['pin']] ?? '');
        return $out;
    }

    private function masterSelect(array $c, bool $withPin): string
    {
        $cols = array_merge($c['login'], array_filter([$c['name'], $c['email'], $c['active'], $withPin ? $c['pin'] : null]));
        return implode(', ', array_map([$this, 'qcol'], array_values(array_unique($cols))));
    }

    /** Users of the master whose login column equals $login (case-insensitive). PIN included. */
    public function findMasterUsers(string $login): array
    {
        $c = $this->masterColumns();
        $w = []; $p = [];
        foreach ($c['login'] as $col) {
            $w[] = 'LOWER(CAST(' . $this->qcol($col) . ' AS ' . ($this->mssql ? 'NVARCHAR(200)' : 'VARCHAR(200)') . ')) = ?';
            $p[] = strtolower($login);
        }
        $rows = $this->run('SELECT ' . $this->masterSelect($c, true) . ' FROM ' . $this->masterTable() . ' WHERE ' . implode(' OR ', $w), $p)->fetchAll();
        return array_map(function ($r) use ($c) { return $this->masterRow($r, $c, true); }, $rows);
    }

    /** Admin list: master users matching $q (never returns PINs). */
    public function listMasterUsers(string $q, int $limit = 200): array
    {
        $c = $this->masterColumns();
        $cols = array_values(array_unique(array_merge($c['login'], array_filter([$c['name'], $c['email']]))));
        $where = ''; $p = [];
        if ($q !== '') {
            $w = [];
            foreach ($cols as $col) {
                $w[] = 'LOWER(CAST(' . $this->qcol($col) . ' AS ' . ($this->mssql ? 'NVARCHAR(200)' : 'VARCHAR(200)') . ')) LIKE ?';
                $p[] = '%' . strtolower($q) . '%';
            }
            $where = ' WHERE ' . implode(' OR ', $w);
        }
        $sql = 'SELECT ' . $this->masterSelect($c, false) . ' FROM ' . $this->masterTable() . $where . ' ORDER BY ' . $this->qcol($c['name'] ?: $c['key']);
        $rows = $this->run($this->page($sql, $limit, 0), $p)->fetchAll();
        return array_map(function ($r) use ($c) { return $this->masterRow($r, $c); }, $rows);
    }

    // ------------------------------------------------------------------ access
    public function access(string $key): ?array
    {
        $r = $this->run('SELECT * FROM ' . $this->t('UserAccess') . ' WHERE user_key = ?', [$key])->fetchAll();
        return $r ? $r[0] : null;
    }

    public function accessAll(): array
    {
        return $this->run('SELECT * FROM ' . $this->t('UserAccess') . ' ORDER BY user_name')->fetchAll();
    }

    public function saveAccess(string $key, string $name, string $email, string $role, bool $active, string $note, string $by): void
    {
        $t = $this->t('UserAccess'); $now = self::now();
        if ($this->access($key)) {
            $this->run("UPDATE $t SET user_name = ?, email = ?, role = ?, active = ?, note = ?, updated_by = ?, updated_at = ? WHERE user_key = ?",
                [$name, $email, $role, $active ? 1 : 0, $note, $by, $now, $key]);
        } else {
            $this->run("INSERT INTO $t (user_key, user_name, email, role, active, note, granted_by, granted_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$key, $name, $email, $role, $active ? 1 : 0, $note, $by, $now]);
        }
    }

    // ------------------------------------------------------------------ audit trail
    private static function rowHash(?string $prev, array $r): string
    {
        return hash('sha256', implode('|', [(string)$prev, $r['ts_utc'], $r['user_key'], $r['action'], $r['target'], $r['detail'], $r['result'], $r['ip']]));
    }

    private static function cut($v, int $n): string
    {
        $v = (string)$v;
        return function_exists('mb_substr') ? mb_substr($v, 0, $n) : substr($v, 0, $n);
    }

    public function audit(?array $user, string $action, string $target = '', array $detail = [], string $result = 'OK'): void
    {
        $json = $detail ? json_encode($detail) : '';
        if (strlen($json) > 1900) $json = json_encode(['truncated' => true, 'head' => substr($json, 0, 1700)]);
        $r = [
            'ts_utc' => self::now(), 'user_key' => self::cut($user['key'] ?? '', 200), 'user_name' => self::cut($user['name'] ?? '', 200),
            'role' => $user['role'] ?? '', 'ip' => self::cut($_SERVER['REMOTE_ADDR'] ?? '', 64),
            'user_agent' => self::cut($_SERVER['HTTP_USER_AGENT'] ?? '', 300),
            'session_ref' => session_id() ? substr(hash('sha256', session_id()), 0, 12) : '',
            'action' => $action, 'target' => self::cut($target, 400), 'detail' => $json, 'result' => $result,
        ];
        $t = $this->t('AuditLog');
        try {
            // serialise writers so the hash chain has exactly one predecessor per row
            if ($this->mssql) {
                $this->pdo->beginTransaction();
                $prev = $this->one("SELECT TOP 1 row_hash FROM $t WITH (TABLOCKX, HOLDLOCK) ORDER BY id DESC");
            } else {
                $this->pdo->exec('BEGIN IMMEDIATE');
                $prev = $this->one("SELECT row_hash FROM $t ORDER BY id DESC LIMIT 1");
            }
            $prev = ($prev === false || $prev === null) ? null : trim((string)$prev);
            $r['prev_hash'] = $prev;
            $r['row_hash'] = self::rowHash($prev, $r);
            $this->run("INSERT INTO $t (" . implode(', ', array_keys($r)) . ') VALUES (' . implode(', ', array_fill(0, count($r), '?')) . ')', $r);
            if ($this->mssql) $this->pdo->commit(); else $this->pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { if ($this->mssql) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); } else { $this->pdo->exec('ROLLBACK'); } } catch (Throwable $e2) { /* nothing open */ }
            throw new RuntimeException('Audit log write failed: ' . $e->getMessage());
        }
    }

    /** Failed logins since $sinceUtc for a login id, or for an IP when $byIp. */
    public function failedLogins(string $value, string $sinceUtc, bool $byIp = false): int
    {
        $col = $byIp ? 'ip' : 'target';
        return (int)$this->one('SELECT COUNT(*) FROM ' . $this->t('AuditLog') . " WHERE action = 'LOGIN_FAIL' AND ts_utc >= ? AND $col = ?",
            [$sinceUtc, $value]);
    }

    private function filter(array $f, array $map, array $like): array
    {
        $w = []; $p = [];
        if (!empty($f['from'])) { $w[] = 'ts_utc >= ?'; $p[] = $f['from']; }
        if (!empty($f['to']))   { $w[] = 'ts_utc <= ?'; $p[] = $f['to']; }
        foreach ($map as $k => $col) {
            if (isset($f[$k]) && $f[$k] !== '') { $w[] = "$col = ?"; $p[] = $f[$k]; }
        }
        if (isset($f['q']) && $f['q'] !== '') {
            $o = [];
            foreach ($like as $col) { $o[] = "LOWER($col) LIKE ?"; $p[] = '%' . strtolower($f['q']) . '%'; }
            $w[] = '(' . implode(' OR ', $o) . ')';
        }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    }

    public function auditList(array $f, int $limit, int $offset): array
    {
        [$where, $p] = $this->filter($f, ['user' => 'user_key', 'action' => 'action', 'result' => 'result'], ['user_key', 'user_name', 'target', 'detail', 'ip']);
        $t = $this->t('AuditLog');
        $total = (int)$this->one("SELECT COUNT(*) FROM $t$where", $p);
        $rows = $this->run($this->page("SELECT id, ts_utc, user_key, user_name, role, ip, user_agent, session_ref, action, target, detail, result FROM $t$where ORDER BY id DESC", $limit, $offset), $p)->fetchAll();
        return ['total' => $total, 'rows' => $rows];
    }

    public function auditActions(): array
    {
        return $this->run('SELECT DISTINCT action FROM ' . $this->t('AuditLog') . ' ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Re-compute the hash chain. Returns ['rows' => n, 'ok' => bool, 'brokenAt' => id|null]. */
    public function auditVerify(): array
    {
        $st = $this->pdo->query('SELECT id, ts_utc, user_key, action, target, detail, result, ip, prev_hash, row_hash FROM ' . $this->t('AuditLog') . ' ORDER BY id');
        $prev = null; $n = 0;
        while (($r = $st->fetch()) !== false) {
            $n++;
            foreach (['user_key', 'target', 'detail', 'ip'] as $k) $r[$k] = (string)$r[$k];
            $stored = $r['prev_hash'] === null || $r['prev_hash'] === '' ? null : trim($r['prev_hash']);
            if ($stored !== $prev || trim($r['row_hash']) !== self::rowHash($prev, $r)) {
                return ['rows' => $n, 'ok' => false, 'brokenAt' => (int)$r['id']];
            }
            $prev = trim($r['row_hash']);
        }
        return ['rows' => $n, 'ok' => true, 'brokenAt' => null];
    }

    public function lastLogins(): array
    {
        $rows = $this->run('SELECT user_key, MAX(ts_utc) AS ts FROM ' . $this->t('AuditLog') . " WHERE action = 'LOGIN_OK' GROUP BY user_key")->fetchAll();
        return array_column($rows, 'ts', 'user_key');
    }

    public function stats(string $sinceUtc): array
    {
        $a = $this->run('SELECT action, result, COUNT(*) AS n FROM ' . $this->t('AuditLog') . ' WHERE ts_utc >= ? GROUP BY action, result ORDER BY action', [$sinceUtc])->fetchAll();
        $r = $this->run('SELECT report_type, COUNT(*) AS n FROM ' . $this->t('ReportLog') . ' WHERE ts_utc >= ? GROUP BY report_type ORDER BY report_type', [$sinceUtc])->fetchAll();
        $u = (int)$this->one('SELECT COUNT(DISTINCT user_key) FROM ' . $this->t('AuditLog') . " WHERE ts_utc >= ? AND action = 'LOGIN_OK'", [$sinceUtc]);
        return ['actions' => $a, 'reports' => $r, 'activeUsers' => $u];
    }

    // ------------------------------------------------------------------ report register
    public function addReport(array $user, array $d): array
    {
        $t = $this->t('ReportLog'); $now = self::now();
        $tmp = 'TMP-' . bin2hex(random_bytes(8));
        $this->run("INSERT INTO $t (report_no, ts_utc, user_key, user_name, report_type, trace_mode, trace_ids, tyres, row_count, rubber_kg, matched_pct,
                register_source, file_name, data_generated, data_source) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$tmp, $now, $user['key'], $user['name'], $d['type'], $d['mode'], self::cut($d['ids'], 1000), $d['tyres'], $d['rows'], $d['rubberKg'], $d['matchedPct'],
             self::cut($d['register'], 200), self::cut($d['fileName'], 300), self::cut($d['dataGenerated'], 40), $d['dataSource']]);
        $id = (int)$this->one("SELECT id FROM $t WHERE report_no = ?", [$tmp]);
        $no = sprintf('%s-%s-%05d', $this->cfg['report_prefix'], gmdate('Ymd'), $id);
        $this->run("UPDATE $t SET report_no = ? WHERE id = ?", [$no, $id]);
        return ['reportNo' => $no, 'tsUtc' => $now];
    }

    public function reportList(array $f, int $limit, int $offset): array
    {
        [$where, $p] = $this->filter($f, ['user' => 'user_key', 'type' => 'report_type'], ['report_no', 'user_name', 'trace_ids', 'file_name']);
        $t = $this->t('ReportLog');
        $total = (int)$this->one("SELECT COUNT(*) FROM $t$where", $p);
        $rows = $this->run($this->page("SELECT * FROM $t$where ORDER BY id DESC", $limit, $offset), $p)->fetchAll();
        return ['total' => $total, 'rows' => $rows];
    }
}
