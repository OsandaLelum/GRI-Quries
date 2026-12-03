<?php
/**
 * EUDR raw-rubber traceability SQL (Oracle 12c+/IFS Apps).
 *
 * Replaces the 11-level hand-unrolled query with ONE recursive walk:
 *   tyre serial --OOREC--> tyre shop order --BACFLUSH/SOISS--> consumed lot
 *   --OOREC--> shop order that produced that lot --> ... until the consumed part's
 *   product family is RRB (raw rubber) --ARRIVAL--> GRN / PO / supplier.
 *
 * What changed vs. the original and why:
 *  - 10 copy-pasted sub-selects (each a full GROUP BY over INVENTORY_TRANSACTION_HIST2 with
 *    PL/SQL calls per row) -> one aggregated consumption CTE + recursive WITH, any depth.
 *  - Shop_Ord_Api.Get_Part_No / Inventory_Part_Api.Get_Part_Product_Family per row ->
 *    plain joins to SHOP_ORD / INVENTORY_PART (no context switches).
 *  - SHOP_MATERIAL_ALLOC join removed: it only filtered, and duplicated quantities when a
 *    part sat on two allocation lines.
 *  - Lots matched on PART_NO + LOT_BATCH_NO (original T0->T2 used lot only = false links).
 *  - Last level was an INNER JOIN, silently dropping every branch shorter than 10 levels.
 *  - Order keys use ORDER_NO + RELEASE_NO + SEQUENCE_NO.
 *  - Walk runs once per tyre shop ORDER (not per serial); kg per tyre = order share.
 *  - Quantity is attributed down the tree: share(child order) = share(parent) * consumed / qty_complete,
 *    so "Consumed Qty (KG)" is the rubber in ONE tyre, not the whole mixing batch.
 *  - CYCLE clause stops rework loops (an order consuming its own lot).
 *
 * Dec 2026 (TVS / Vinoodh / Dilani requirements):
 *  - Tyre SKU description + net weight (PART_CATALOG_API / INVENTORY_PART_API, once per SKU).
 *  - Raw material description from PART_CATALOG_API.Get_Description.
 *  - Compound code + compound batch no: the lot(s) produced by the mixing order that consumed
 *    the raw-rubber lot. Rows are now tyre x RM lot x mixing order, so every RM/GRN line
 *    carries the compound batch it went into.
 *  - Queries::tree(): full genealogy of ONE tyre shop order for the compound visualisation.
 */
final class Queries
{
    private static function q(string $s): string
    {
        return "'" . str_replace("'", "''", $s) . "'";
    }

    /** Serials to trace, as CTE ship_serial(shipment_id, sku, serial_no). $n = number of id binds :id0..:idN */
    private static function start(array $c, string $mode, int $n): string
    {
        $ids = implode(', ', array_map(fn($i) => ":id$i", range(0, max(0, $n - 1))));
        $rc = $c['receipt_code'];
        if ($mode === 'order') {
            return "
ship_serial AS (
    SELECT DISTINCT CAST(NULL AS VARCHAR2(50)) AS shipment_id, h.part_no AS sku, h.serial_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = '$rc' AND h.source_ref1 IN ($ids) AND h.serial_no <> '*'
)";
        }
        if ($mode === 'serial') {
            return "
ship_serial AS (
    SELECT DISTINCT CAST(NULL AS VARCHAR2(50)) AS shipment_id, h.part_no AS sku, h.serial_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = '$rc' AND h.serial_no IN ($ids)
)";
        }
        $parts = [];
        if (in_array('reservation', $c['ship_sources'], true)) {
            $parts[] = "    SELECT TO_CHAR(r.shipment_id) AS shipment_id, r.part_no AS sku, r.serial_no
    FROM ifsapp.customer_order_reservation r
    WHERE r.shipment_id IN ($ids) AND r.serial_no <> '*'";
        }
        if (in_array('oeship', $c['ship_sources'], true)) {
            $parts[] = "    SELECT TO_CHAR(h.c_shipment_id) AS shipment_id, h.part_no AS sku, h.serial_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = 'OESHIP' AND h.c_shipment_id IN ($ids) AND h.serial_no <> '*'";
        }
        if (!$parts) throw new RuntimeException("config 'ship_sources' is empty");
        return "
ship_serial AS (
" . implode("\n    UNION\n", $parts) . "
)";
    }

    private const QTY = "COALESCE(NULLIF(so.qty_complete, 0), NULLIF(so.revised_qty_due, 0))";

    /** CTEs cons + made: what every shop order consumed and which order produced each lot. */
    private static function base(array $c): string
    {
        $cons = implode(', ', array_map([self::class, 'q'], $c['consume_codes']));
        $rc   = $c['receipt_code'];

        return "
-- net material consumed per shop order / part / lot
cons AS (
    SELECT h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no,
           h.contract, h.part_no, h.lot_batch_no,
           SUM(CASE h.direction WHEN '-' THEN h.quantity ELSE -h.quantity END) AS qty
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code IN ($cons)
    GROUP BY h.source_ref1, h.source_ref2, h.source_ref3, h.contract, h.part_no, h.lot_batch_no
    HAVING SUM(CASE h.direction WHEN '-' THEN h.quantity ELSE -h.quantity END) > 0
),
-- which shop order produced a part + lot
made AS (
    SELECT h.part_no, h.lot_batch_no,
           h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = '$rc' AND h.lot_batch_no <> '*'
    GROUP BY h.part_no, h.lot_batch_no, h.source_ref1, h.source_ref2, h.source_ref3
)";
    }

    /** CTEs shared by the trace and the single-order tree: cons, made, walk. Needs a CTE "root" before it. */
    private static function walk(array $c): string
    {
        $rrb   = str_replace("'", "''", $c['rrb_family']);
        $depth = (int)$c['max_depth'];
        $qty   = self::QTY;

        return self::base($c) . ",
-- recursive genealogy walk; part_share = fraction of the order's output that ends in ONE tyre
walk (lvl, root_order, root_rel, root_seq, order_no, release_no, sequence_no, part_share) AS (
    SELECT 1, r.order_no, r.release_no, r.sequence_no, r.order_no, r.release_no, r.sequence_no,
           1 / $qty
    FROM root r
    JOIN ifsapp.shop_ord so
      ON so.order_no = r.order_no AND so.release_no = r.release_no AND so.sequence_no = r.sequence_no
    UNION ALL
    SELECT w.lvl + 1, w.root_order, w.root_rel, w.root_seq, m.order_no, m.release_no, m.sequence_no,
           w.part_share * c.qty / $qty
    FROM walk w
    JOIN cons c
      ON c.order_no = w.order_no AND c.release_no = w.release_no AND c.sequence_no = w.sequence_no
    JOIN ifsapp.inventory_part ip
      ON ip.contract = c.contract AND ip.part_no = c.part_no
    JOIN made m
      ON m.part_no = c.part_no AND m.lot_batch_no = c.lot_batch_no
    JOIN ifsapp.shop_ord so
      ON so.order_no = m.order_no AND so.release_no = m.release_no AND so.sequence_no = m.sequence_no
    WHERE w.lvl < $depth
      AND NVL(ip.part_product_family, '#') <> '$rrb'
)
CYCLE order_no, release_no, sequence_no SET is_cycle TO 'Y' DEFAULT 'N'";
    }

    /**
     * PO mode (binds :id0..): raw-rubber lots received on the purchase order(s) -> FORWARD through every order
     * that consumed them -> the tyre serials built from them. Same columns as the normal trace, but the
     * rubber rows are ONLY the lots of that PO; KG = kg of that PO's rubber inside one tyre.
     */
    private static function poStart(array $c, int $n): string
    {
        $ids   = implode(', ', array_map(fn($i) => ":id$i", range(0, max(0, $n - 1))));
        $rc    = $c['receipt_code'];
        $arr   = $c['arrival_code'];
        $depth = (int)$c['max_depth'];
        $qty   = self::QTY;

        return "
-- raw-material lots received on the purchase order(s)
po_lot AS (
    SELECT DISTINCT a.part_no, a.lot_batch_no
    FROM ifsapp.inventory_transaction_hist2 a
    WHERE a.transaction_code = '$arr' AND a.direction = '+' AND a.source_ref1 IN ($ids)
)," . self::base($c) . ",
-- forward walk: per_unit = kg of the PO lot inside ONE unit of the order's output
fwd (lvl, contract, rm_part, rm_lot, mix_order, mix_rel, mix_seq, order_no, release_no, sequence_no, per_unit) AS (
    SELECT 1, c.contract, c.part_no, c.lot_batch_no, c.order_no, c.release_no, c.sequence_no,
           c.order_no, c.release_no, c.sequence_no, c.qty / $qty
    FROM po_lot p
    JOIN cons c
      ON c.part_no = p.part_no AND c.lot_batch_no = p.lot_batch_no
    JOIN ifsapp.shop_ord so
      ON so.order_no = c.order_no AND so.release_no = c.release_no AND so.sequence_no = c.sequence_no
    UNION ALL
    SELECT f.lvl + 1, f.contract, f.rm_part, f.rm_lot, f.mix_order, f.mix_rel, f.mix_seq,
           c.order_no, c.release_no, c.sequence_no, f.per_unit * c.qty / $qty
    FROM fwd f
    JOIN made m
      ON m.order_no = f.order_no AND m.release_no = f.release_no AND m.sequence_no = f.sequence_no
    JOIN cons c
      ON c.part_no = m.part_no AND c.lot_batch_no = m.lot_batch_no
    JOIN ifsapp.shop_ord so
      ON so.order_no = c.order_no AND so.release_no = c.release_no AND so.sequence_no = c.sequence_no
    WHERE f.lvl < $depth
)
CYCLE order_no, release_no, sequence_no SET is_cycle TO 'Y' DEFAULT 'N',
-- tyre serials received from the orders the PO rubber reached (+ the shipment they left on, if shipped)
tyre AS (
    SELECT x.*,
           (SELECT TO_CHAR(MAX(s.c_shipment_id))
            FROM ifsapp.inventory_transaction_hist2 s
            WHERE s.transaction_code = 'OESHIP' AND s.part_no = x.sku AND s.serial_no = x.serial_no) AS shipment_id
    FROM (
        SELECT h.part_no AS sku, h.serial_no,
               h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no,
               h.lot_batch_no AS tyre_lot, h.location_no, h.date_created,
               ROW_NUMBER() OVER (PARTITION BY h.part_no, h.serial_no
                                  ORDER BY h.date_created DESC, h.transaction_id DESC) AS rn
        FROM ifsapp.inventory_transaction_hist2 h
        WHERE h.transaction_code = '$rc' AND h.direction = '+' AND h.serial_no <> '*'
          AND (h.source_ref1, h.source_ref2, h.source_ref3) IN
              (SELECT order_no, release_no, sequence_no FROM fwd WHERE is_cycle = 'N')
    ) x
    WHERE x.rn = 1
),
-- kg of each PO lot in ONE tyre of each tyre order, per mixing order that first consumed the lot
leaf AS (
    SELECT f.order_no AS root_order, f.release_no AS root_rel, f.sequence_no AS root_seq,
           f.mix_order, f.mix_rel, f.mix_seq, f.contract, f.rm_part, f.rm_lot,
           SUM(f.per_unit) AS kg, MAX(f.lvl) AS lvl
    FROM fwd f
    WHERE f.is_cycle = 'N'
      AND (f.order_no, f.release_no, f.sequence_no) IN (SELECT order_no, release_no, sequence_no FROM tyre)
    GROUP BY f.order_no, f.release_no, f.sequence_no, f.mix_order, f.mix_rel, f.mix_seq,
             f.contract, f.rm_part, f.rm_lot
),
";
    }

    public static function trace(array $c, string $mode, int $n): string
    {
        $rc   = $c['receipt_code'];
        $arr  = $c['arrival_code'];
        $rrb  = str_replace("'", "''", $c['rrb_family']);
        $site = self::q($c['site']);
        $maxLots = (int)$c['max_compound_lots'];

        $front = $mode === 'po' ? "WITH" . self::poStart($c, $n) : "WITH" . self::start($c, $mode, $n) . ",
-- tyre serial -> shop order that built it (latest receipt wins)
tyre AS (
    SELECT * FROM (
        SELECT s.shipment_id, s.sku, s.serial_no,
               h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no,
               h.lot_batch_no AS tyre_lot, h.location_no, h.date_created,
               ROW_NUMBER() OVER (PARTITION BY s.shipment_id, s.sku, s.serial_no
                                  ORDER BY h.date_created DESC, h.transaction_id DESC) AS rn
        FROM ship_serial s
        JOIN ifsapp.inventory_transaction_hist2 h
          ON h.part_no = s.sku AND h.serial_no = s.serial_no
         AND h.transaction_code = '$rc' AND h.direction = '+'
    ) WHERE rn = 1
),
root AS (
    SELECT DISTINCT order_no, release_no, sequence_no FROM tyre
)," . self::walk($c) . ",
-- raw rubber (RRB) consumed anywhere in the tree, kg per ONE tyre, per mixing order that consumed it
leaf AS (
    SELECT w.root_order, w.root_rel, w.root_seq,
           w.order_no AS mix_order, w.release_no AS mix_rel, w.sequence_no AS mix_seq,
           c.contract, c.part_no AS rm_part, c.lot_batch_no AS rm_lot,
           SUM(w.part_share * c.qty) AS kg, MAX(w.lvl) AS lvl
    FROM walk w
    JOIN cons c
      ON c.order_no = w.order_no AND c.release_no = w.release_no AND c.sequence_no = w.sequence_no
    JOIN ifsapp.inventory_part ip
      ON ip.contract = c.contract AND ip.part_no = c.part_no
    WHERE w.is_cycle = 'N' AND ip.part_product_family = '$rrb'
    GROUP BY w.root_order, w.root_rel, w.root_seq, w.order_no, w.release_no, w.sequence_no,
             c.contract, c.part_no, c.lot_batch_no
),
";

        return $front . "-- compound produced by the mixing order that consumed the raw rubber: code + batch no(s)
cmp AS (
    SELECT order_no, release_no, sequence_no,
           MIN(part_no) AS cmp_part,
           LISTAGG(CASE WHEN rn <= $maxLots THEN lot_batch_no END, ', ')
               WITHIN GROUP (ORDER BY lot_batch_no) AS cmp_batch,
           COUNT(*) AS cmp_lots
    FROM (
        SELECT m.order_no, m.release_no, m.sequence_no, m.part_no, m.lot_batch_no,
               ROW_NUMBER() OVER (PARTITION BY m.order_no, m.release_no, m.sequence_no
                                  ORDER BY m.lot_batch_no) AS rn
        FROM made m
        WHERE (m.order_no, m.release_no, m.sequence_no) IN (SELECT mix_order, mix_rel, mix_seq FROM leaf)
    )
    GROUP BY order_no, release_no, sequence_no
),
-- descriptions / weights looked up ONCE per part (PL/SQL calls are expensive per row)
sku_info AS (
    SELECT x.sku,
           ifsapp.part_catalog_api.Get_Description(x.sku) AS sku_desc,
           NVL(NULLIF(ifsapp.part_catalog_api.Get_Weight_Net(x.sku), 0),
               ifsapp.inventory_part_api.Get_Weight_Net($site, x.sku)) AS sku_weight
    FROM (SELECT DISTINCT sku FROM tyre) x
),
part_info AS (
    SELECT x.part_no, ifsapp.part_catalog_api.Get_Description(x.part_no) AS part_desc
    FROM (SELECT rm_part AS part_no FROM leaf UNION SELECT cmp_part FROM cmp) x
),
-- purchase receipt (GRN) of each raw-rubber lot: first arrival
grn AS (
    SELECT * FROM (
        SELECT a.part_no, a.lot_batch_no,
               a.source_ref1 AS po_no, a.date_created AS arrival_date,
               {$c['grn_expr']} AS grn_no,
               {$c['vendor_batch_expr']} AS vendor_batch,
               ROW_NUMBER() OVER (PARTITION BY a.part_no, a.lot_batch_no
                                  ORDER BY a.date_created, a.transaction_id) AS rn
        FROM ifsapp.inventory_transaction_hist2 a
        WHERE a.transaction_code = '$arr' AND a.direction = '+'
          AND (a.part_no, a.lot_batch_no) IN (SELECT rm_part, rm_lot FROM leaf)
    ) WHERE rn = 1
)
SELECT t.shipment_id                        AS \"SHIP\",
       t.sku                                AS \"SKU\",
       si2.sku_desc                         AS \"SKUDESC\",
       ROUND(si2.sku_weight, 3)             AS \"SKUWT\",
       t.serial_no                          AS \"SERIAL\",
       TO_CHAR(t.date_created, 'YYYY')             AS \"PYEAR\",
       TO_CHAR(t.date_created, 'YYYY-MM-DD')       AS \"PDATE\",
       {$c['plant_expr']}                   AS \"PLANT\",
       t.tyre_lot                           AS \"PLOT\",
       1                                    AS \"PQTY\",
       l.rm_part                            AS \"RM\",
       NVL(pr.part_desc, ip.description)    AS \"RMDESC\",
       ip.unit_meas                         AS \"UOM\",
       ROUND(l.kg, 4)                       AS \"KG\",
       l.rm_lot                             AS \"RMLOT\",
       cp.cmp_part                          AS \"CMP\",
       pc.part_desc                         AS \"CMPDESC\",
       cp.cmp_batch || CASE WHEN cp.cmp_lots > $maxLots
                            THEN ' (+' || (cp.cmp_lots - $maxLots) || ' more)' END AS \"CMPBATCH\",
       g.grn_no                             AS \"GRN\",
       ip.customs_stat_no                   AS \"HSN\",
       ip.c_eudr_flag                       AS \"EUDRFLAG\",
       g.vendor_batch                       AS \"VBATCH\",
       g.po_no                              AS \"PO\",
       po.vendor_no                         AS \"SUPP\",
       si.name                              AS \"SUPPNAME\",
       TO_CHAR(g.arrival_date, 'YYYY-MM-DD') AS \"GRNDATE\",
       t.order_no                           AS \"TORDER\",
       t.release_no                         AS \"TREL\",
       t.sequence_no                        AS \"TSEQ\",
       l.mix_order                          AS \"MORDER\",
       l.lvl                                AS \"LVL\"
FROM tyre t
LEFT JOIN sku_info si2
       ON si2.sku = t.sku
LEFT JOIN ifsapp.shop_ord sot
       ON sot.order_no = t.order_no AND sot.release_no = t.release_no AND sot.sequence_no = t.sequence_no
LEFT JOIN leaf l
       ON l.root_order = t.order_no AND l.root_rel = t.release_no AND l.root_seq = t.sequence_no
LEFT JOIN ifsapp.inventory_part ip
       ON ip.contract = l.contract AND ip.part_no = l.rm_part
LEFT JOIN part_info pr
       ON pr.part_no = l.rm_part
LEFT JOIN cmp cp
       ON cp.order_no = l.mix_order AND cp.release_no = l.mix_rel AND cp.sequence_no = l.mix_seq
LEFT JOIN part_info pc
       ON pc.part_no = cp.cmp_part
LEFT JOIN grn g
       ON g.part_no = l.rm_part AND g.lot_batch_no = l.rm_lot
LEFT JOIN ifsapp.purchase_order po
       ON po.order_no = g.po_no
LEFT JOIN ifsapp.supplier_info si
       ON si.supplier_id = po.vendor_no
ORDER BY t.shipment_id, t.sku, t.serial_no, l.rm_part, l.rm_lot, l.mix_order";
    }

    /**
     * Full genealogy of ONE tyre shop order (binds :o, :r, :s): every material each order in the
     * tree consumed, quantity per ONE tyre, and the order that produced the consumed lot.
     * The dashboard builds the compound tree from these edges.
     */
    public static function tree(array $c): string
    {
        $rrb = str_replace("'", "''", $c['rrb_family']);

        return "WITH
root AS (
    SELECT so.order_no, so.release_no, so.sequence_no
    FROM ifsapp.shop_ord so
    WHERE so.order_no = :o AND so.release_no = :r AND so.sequence_no = :s
)," . self::walk($c) . ",
-- one row per shop order in the tree (an order can be reached through several lots)
node AS (
    SELECT order_no, release_no, sequence_no, MIN(lvl) AS lvl, SUM(part_share) AS part_share
    FROM walk
    WHERE is_cycle = 'N'
    GROUP BY order_no, release_no, sequence_no
),
src AS (
    SELECT part_no, lot_batch_no, MIN(order_no) AS order_no
    FROM made
    GROUP BY part_no, lot_batch_no
)
SELECT n.lvl                                 AS \"LVL\",
       n.order_no                            AS \"ORD\",
       so.part_no                            AS \"OUTPART\",
       ifsapp.part_catalog_api.Get_Description(so.part_no) AS \"OUTDESC\",
       c.part_no                             AS \"PART\",
       NVL(ifsapp.part_catalog_api.Get_Description(c.part_no), ip.description) AS \"PARTDESC\",
       c.lot_batch_no                        AS \"LOT\",
       ROUND(n.part_share * c.qty, 5)        AS \"QTY\",
       ip.unit_meas                          AS \"UOM\",
       ip.part_product_family                AS \"FAMILY\",
       CASE WHEN ip.part_product_family = '$rrb' THEN 'Y' ELSE 'N' END AS \"ISRUBBER\",
       s.order_no                            AS \"SRCORD\"
FROM node n
JOIN ifsapp.shop_ord so
  ON so.order_no = n.order_no AND so.release_no = n.release_no AND so.sequence_no = n.sequence_no
JOIN cons c
  ON c.order_no = n.order_no AND c.release_no = n.release_no AND c.sequence_no = n.sequence_no
JOIN ifsapp.inventory_part ip
  ON ip.contract = c.contract AND ip.part_no = c.part_no
LEFT JOIN src s
  ON s.part_no = c.part_no AND s.lot_batch_no = c.lot_batch_no
 AND NVL(ip.part_product_family, '#') <> '$rrb'
ORDER BY n.lvl, n.order_no, c.part_no, c.lot_batch_no";
    }
}
