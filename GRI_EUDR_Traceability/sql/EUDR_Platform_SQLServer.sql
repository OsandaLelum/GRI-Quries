/* GRI - EUDR platform tables (SQL Server, CommonData database).
   Run once. The platform also creates them on first use if its login has CREATE TABLE.
   The platform login needs: SELECT on dbo.AccessUserMaster; SELECT, INSERT, UPDATE on EUDR_UserAccess;
   SELECT, INSERT on EUDR_AuditLog (no UPDATE / DELETE - the log is append-only and hash-chained);
   SELECT, INSERT, UPDATE on EUDR_ReportLog. */
USE CommonData;
GO
IF OBJECT_ID('dbo.EUDR_UserAccess', 'U') IS NULL
CREATE TABLE dbo.EUDR_UserAccess (
    user_key   NVARCHAR(200) NOT NULL PRIMARY KEY,   -- lower-case user id from AccessUserMaster
    user_name  NVARCHAR(200) NULL,
    email      NVARCHAR(200) NULL,
    role       VARCHAR(20)   NOT NULL,               -- viewer | user | admin
    active     INT           NOT NULL,               -- 1 = may sign in
    note       NVARCHAR(400) NULL,
    granted_by NVARCHAR(200) NULL, granted_at CHAR(19) NULL,   -- UTC, yyyy-mm-dd hh:mi:ss
    updated_by NVARCHAR(200) NULL, updated_at CHAR(19) NULL
);
GO
IF OBJECT_ID('dbo.EUDR_AuditLog', 'U') IS NULL
CREATE TABLE dbo.EUDR_AuditLog (
    id          INT IDENTITY(1,1) PRIMARY KEY,
    ts_utc      CHAR(19)       NOT NULL,             -- UTC
    user_key    NVARCHAR(200)  NULL,
    user_name   NVARCHAR(200)  NULL,
    role        VARCHAR(20)    NULL,
    ip          VARCHAR(64)    NULL,
    user_agent  NVARCHAR(300)  NULL,
    session_ref VARCHAR(16)    NULL,
    action      VARCHAR(40)    NOT NULL,             -- LOGIN_OK, LOGIN_FAIL, TRACE_RUN, REPORT_GENERATED, ACCESS_GRANTED ...
    target      NVARCHAR(400)  NULL,
    detail      NVARCHAR(2000) NULL,                 -- JSON
    result      VARCHAR(10)    NOT NULL,             -- OK | FAIL | DENIED
    prev_hash   CHAR(64)       NULL,
    row_hash    CHAR(64)       NOT NULL              -- sha256 chain: any edited or deleted row breaks "Verify"
);
GO
IF OBJECT_ID('dbo.EUDR_ReportLog', 'U') IS NULL
CREATE TABLE dbo.EUDR_ReportLog (
    id              INT IDENTITY(1,1) PRIMARY KEY,
    report_no       VARCHAR(40)    NOT NULL,         -- EUDR-yyyymmdd-nnnnn, printed on the report
    ts_utc          CHAR(19)       NOT NULL,
    user_key        NVARCHAR(200)  NULL,
    user_name       NVARCHAR(200)  NULL,
    report_type     VARCHAR(30)    NOT NULL,         -- XLSX, CSV, JSON, PDF_ALL, PDF_CONFIRMATION, JSON_CONFIRMATION, PDF_COMPOUND
    trace_mode      VARCHAR(20)    NULL,
    trace_ids       NVARCHAR(1000) NULL,
    tyres           INT            NULL,
    row_count       INT            NULL,
    rubber_kg       DECIMAL(18,3)  NULL,
    matched_pct     DECIMAL(6,2)   NULL,
    register_source NVARCHAR(200)  NULL,
    file_name       NVARCHAR(300)  NULL,
    data_generated  VARCHAR(40)    NULL,
    data_source     VARCHAR(10)    NULL
);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_EUDR_Audit_ts')  CREATE INDEX IX_EUDR_Audit_ts  ON dbo.EUDR_AuditLog (ts_utc, action);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IX_EUDR_Report_ts') CREATE INDEX IX_EUDR_Report_ts ON dbo.EUDR_ReportLog (ts_utc);
GO
