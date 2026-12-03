<?php
// SQL Server (CommonData) connection for the EUDR login, access table, audit log and report register.
// Copy to sqlsrv.php on the server and fill in. Never commit or e-mail sqlsrv.php.
// The login needs: SELECT on dbo.AccessUserMaster, and SELECT/INSERT/UPDATE on the three EUDR_ tables
// (create them once with sql/EUDR_Platform_SQLServer.sql, or give CREATE TABLE and they are created on first use).
return [
    // PHP "pdo_sqlsrv" extension (Microsoft Drivers for PHP):
    'dsn'  => 'sqlsrv:Server=SQL-SERVER-HOST;Database=CommonData;TrustServerCertificate=1',
    // or PHP "pdo_odbc" (ships with PHP for Windows) + "ODBC Driver 17/18 for SQL Server":
    // 'dsn' => 'odbc:Driver={ODBC Driver 17 for SQL Server};Server=SQL-SERVER-HOST;Database=CommonData;TrustServerCertificate=yes',
    'user' => 'EUDR_APP_USER',
    'pass' => '********',
];
