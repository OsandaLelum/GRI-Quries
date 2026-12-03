<?php
/** Thin oci8 wrapper: one connection, named binds, assoc rows, readable errors. */
final class Db
{
    private $conn;

    public static function available(): bool
    {
        return function_exists('oci_connect');
    }

    public function __construct(array $cfg)
    {
        $file = null;
        foreach ($cfg['db_config_paths'] as $p) {
            if (is_file($p)) { $file = $p; break; }
        }
        if ($file === null) {
            throw new RuntimeException('DB credentials file not found (Secure/db.php).');
        }
        $c = require $file;
        $this->conn = @oci_connect($c['user'], $c['pass'], $c['dsn'], 'AL32UTF8');
        if (!$this->conn) {
            $e = oci_error();
            throw new RuntimeException('Oracle connection failed: ' . ($e['message'] ?? 'unknown'));
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function fetchAll(string $sql, array $binds = []): array
    {
        $st = oci_parse($this->conn, $sql);
        if (!$st) {
            $e = oci_error($this->conn);
            throw new RuntimeException('Parse failed: ' . ($e['message'] ?? 'unknown'));
        }
        foreach ($binds as $k => $v) {
            $binds[$k] = (string)$v;
            oci_bind_by_name($st, ':' . $k, $binds[$k]);
        }
        if (!@oci_execute($st, OCI_NO_AUTO_COMMIT)) {
            $e = oci_error($st);
            throw new RuntimeException($e['message'] ?? 'Execute failed');
        }
        $rows = [];
        while (($r = oci_fetch_assoc($st)) !== false) {
            $rows[] = $r;
        }
        oci_free_statement($st);
        return $rows;
    }

    public function __destruct()
    {
        if ($this->conn) oci_close($this->conn);
    }
}
