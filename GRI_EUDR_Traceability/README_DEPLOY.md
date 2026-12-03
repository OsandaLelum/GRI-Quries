# Deploy – GRI EUDR Traceability (live IFS)

## 1. Upload
Copy the `GRI_EUDR_Traceability` folder to the web root, next to `GRI_Planning_Dashboard`
(e.g. `htdocs/GRI_EUDR_Traceability`).

## 2. Server requirements
- PHP 7.4+ with the **oci8** extension (same as the Planning Dashboard).
- PHP **pdo_sqlsrv** or **pdo_odbc** (+ "ODBC Driver 17/18 for SQL Server") for the login, audit log and report register.
- Apache with `AllowOverride` on, so the `.htaccess` files block `config/ lib/ sql/ cache/ data/ Secure/`.
  On IIS/nginx, block those folders in the site config instead.
- The web-server user can **write** to `cache/` and `data/`.

## 3. IFS credentials
The app reads the first file that exists:
1. `GRI_EUDR_Traceability/Secure/db.php`
2. `<web root>/Secure/db.php`
3. `GRI_Planning_Dashboard/Secure/db.php` (reuses the existing one – nothing to do)

Only when none exists: copy `Secure/db.example.php` to `Secure/db.php` and fill it in. Use a **read-only** IFS user.

## 4. Login, roles and audit (SQL Server – CommonData)
1. Copy `Secure/sqlsrv.example.php` to `Secure/sqlsrv.php` and fill in the SQL Server login.
2. Run `sql/EUDR_Platform_SQLServer.sql` once (creates `EUDR_UserAccess`, `EUDR_AuditLog`, `EUDR_ReportLog`),
   or give the login CREATE TABLE and they are created on first use.
3. Users sign in with their `CommonData.dbo.AccessUserMaster` user ID or e-mail + PIN.
   The login / PIN / name / active columns are auto-detected; **Admin > System** shows which were picked.
   If one is wrong, set `auth.columns` in `config/config.php`.
4. `auth.admins` in `config/config.php` lists the users who are always admin (first one in: osandal@gritires.com).
   They open **Admin** (`admin.html`) and grant everybody else: Viewer (view), User (+ reports), Admin (+ admin panel).

Without `Secure/sqlsrv.php` nobody can sign in (the sign-in page says so). `auth.enabled => false` switches the login
off for local development only.

## 5. EUDR GRN register (optional)
Save the supplied GRN list as `data/eudr_grn_register.csv` (header as in `eudr_grn_register.TEMPLATE.csv`),
or load a CSV in the page and, as admin, press **Save for everyone**.

## 6. Test
Open `http://<server>/GRI_EUDR_Traceability/?mode=shipment&ids=15565`, sign in → badge must show **IFS LIVE**.
- "oci8 extension is not installed" → enable oci8 in php.ini, restart the web server.
- "DB credentials file not found" → step 3. "SQL Server credentials file not found" → step 4.
- Slow first run: results are cached 10 min per shipment (`Fresh` ignores the cache).
- A new column gives an ORA-00904 "invalid identifier" error → run `sql/EUDR_Trace_Shipment.sql` in PL/SQL Developer to see which.

## Files
| Path | Purpose |
|---|---|
| `index.html`, `assets/app.js` | dashboard, compound genealogy, reports |
| `admin.html`, `assets/admin.js` | admin panel: users & access, audit log, reports generated, system |
| `assets/gri-logo.png` | logo on the pages and printed reports (replace with a larger file for sharper print) |
| `api.php` | JSON API (login, trace, compound tree, GRN register, report register, admin) |
| `lib/queries.php` | the traceability + compound tree SQL |
| `lib/auth.php`, `lib/store.php` | login against AccessUserMaster, roles, audit trail, report register |
| `config/config.php` | site settings; `allow_demo` is **false** on the server |
| `sql/EUDR_Trace_Shipment.sql`, `sql/EUDR_Trace_PO.sql`, `sql/EUDR_Compound_Tree_Order.sql` | PL/SQL Developer versions (no binds) |
| `sql/EUDR_Platform_SQLServer.sql` | SQL Server tables for access, audit and reports |
