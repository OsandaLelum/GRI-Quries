<?php
/**
 * GRI EUDR Traceability – configuration.
 * Everything site-specific lives here; lib/queries.php builds the SQL from it.
 */
return [
    // Same credentials file the Planning Dashboard uses. First existing path wins.
    // File must `return ['user'=>..,'pass'=>..,'dsn'=>..];`
    'db_config_paths' => [
        __DIR__ . '/../Secure/db.php',
        __DIR__ . '/../../Secure/db.php',
        __DIR__ . '/../../GRI_Planning_Dashboard/Secure/db.php',
    ],

    'timezone'   => 'Asia/Colombo',
    'cache_ttl'  => 600,      // seconds a traced shipment is reused (closed shipments do not change)
    'force_demo' => false,    // true = always serve generated sample data
    'allow_demo' => false,     // local preview: sample data when oci8 is missing or ?demo=1. Set false on the server.
    'max_ids'    => 50,       // max shipments / orders / serials per run
    'max_po_ids' => 5,        // max raw-material purchase orders per run (PO mode walks forward to every tyre)
    'cache_dir'  => __DIR__ . '/../cache',
    'cache_version' => 3,     // raise when the query output changes, so old cached results are not reused

    // ---- Login, roles, audit (lib/auth.php, lib/store.php) ----
    // Users sign in with their user master ID / e-mail + PIN. Roles are kept in <store_prefix>UserAccess
    // and managed in the admin panel (admin.html). Every login, trace, report and admin change is audited.
    'auth' => [
        'enabled'      => true,      // false = no login (local development only; everybody is admin)
        'session_name' => 'EUDRSESS',
        'idle_minutes' => 30,        // signed out after this long without activity
        'max_fails'    => 5,         // failed PINs per user before the lock-out
        'lock_minutes' => 15,
        'admins'       => ['osandal@gritires.com'],   // always admin (user id or e-mail); they grant everybody else
        'open_access'  => false,     // true = every active master user may sign in with 'default_role'
        'default_role' => 'viewer',  // viewer | user | admin
        'table'        => 'CommonData.dbo.AccessUserMaster',
        // Leave blank to auto-detect (Email / UserID / UserName..., PIN, FullName / Name, IsActive / Status).
        // Set the real column names here if the detection picks the wrong ones (admin panel > System shows them).
        'columns'      => ['login' => [], 'pin' => '', 'name' => '', 'email' => '', 'active' => ''],
        'pin_hash'     => 'auto',    // auto | plain | md5 | sha256 | password_hash
    ],
    // SQL Server connection for the user master + platform tables. First existing file wins.
    // File must `return ['dsn'=>..,'user'=>..,'pass'=>..];`  (see Secure/sqlsrv.example.php)
    'store_config_paths' => [
        __DIR__ . '/../Secure/sqlsrv.php',
        __DIR__ . '/../../Secure/sqlsrv.php',
    ],
    'store_prefix'  => 'EUDR_',                              // tables EUDR_UserAccess, EUDR_AuditLog, EUDR_ReportLog
    'demo_store'    => __DIR__ . '/../data/demo_store.sqlite', // only used when allow_demo is true and no sqlsrv.php exists
    'report_prefix' => 'EUDR',                               // report numbers: EUDR-20261203-00042
    'company_name'  => 'Global Rubber Industries (Pvt) Ltd',
    'logo'          => 'assets/gri-logo.png',

    // ---- Tyre SKU / part master ----
    'site'              => 'GRI01',   // contract for INVENTORY_PART_API.Get_Weight_Net when the part catalog weight is empty
    'max_compound_lots' => 15,        // compound batch numbers listed per mixing order before "(+n more)"

    // ---- Genealogy rules ----
    'rrb_family'  => 'RRB',   // inventory_part.part_product_family of raw rubber (leaf of the walk)
    'max_depth'   => 15,      // safety limit for the recursive walk (original query had 10 fixed levels)
    'consume_codes' => ['BACFLUSH', 'SOISS', 'SOUNISS'],  // net consumption, sign from DIRECTION
    'receipt_code'  => 'OOREC',                          // shop order receipt (who produced a lot / serial)
    'arrival_code'  => 'ARRIVAL',                        // purchase receipt of the raw-rubber lot (GRN)

    // Where the serials of a shipment are read from. All enabled sources are UNIONed.
    //  reservation : ifsapp.customer_order_reservation.shipment_id  (shipment not yet delivered)
    //  oeship      : OESHIP inventory transactions, C_SHIPMENT_ID = shipment id (delivered shipment)
    'ship_sources' => ['reservation', 'oeship'],

    // ---- Column expressions that differ between IFS builds (edit if a value is wrong) ----
    // a = ARRIVAL row of inventory_transaction_hist2 for the raw-rubber part + lot
    'grn_expr'          => "a.source_ref1 || '-' || a.source_ref4",   // GRN number shown/matched (PO-receipt)
    'vendor_batch_expr' => "NULL",                                    // supplier's batch, e.g. a CF$_ column
    // sot = tyre shop order (C_PRODUCTION_PLANT), fallback: tyre receipt location "ST3-FG-A" -> "ST3"
    'plant_expr'        => "NVL(sot.c_production_plant, REGEXP_SUBSTR(t.location_no, '^[^-]+'))",

    // ---- Production confirmation header (JSON / printed report) ----
    'company_code'  => '1000',
    'company_label' => 'GRI12',
    'plant_code'    => '1070',
    'plant_label'   => 'GRI Production Plant',

    // EUDR GRN register (the "supplied GRN" list). CSV header:
    // GRN No,Posting Date,Qty KG,PO No,Supplier ID,Supplier Name
    'grn_register' => __DIR__ . '/../data/eudr_grn_register.csv',
];
