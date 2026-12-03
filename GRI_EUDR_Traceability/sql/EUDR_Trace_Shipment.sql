/* GRI - EUDR raw-rubber traceability, SHIPMENT level (Oracle / IFS Apps)
   Generated from lib/queries.php (Queries::trace) - do not edit by hand.
   No bind variables: set the shipment ID in the params CTE. Run with F8 in PL/SQL Developer.
   One row per tyre serial x raw-rubber (RRB) lot x mixing order; KG = natural rubber inside ONE tyre.
   CMP / CMPBATCH = compound code and batch no(s) made by the mixing order that consumed the rubber lot.
   SKUDESC / SKUWT = tyre description and net weight from PART_CATALOG_API / INVENTORY_PART_API. */
WITH
-- >>> SET SHIPMENT ID HERE (add: UNION ALL SELECT '15566' FROM dual) <<<
params AS (
    SELECT '15565' AS shipment_id FROM dual
),
ship_serial AS (
    SELECT TO_CHAR(r.shipment_id) AS shipment_id, r.part_no AS sku, r.serial_no
    FROM ifsapp.customer_order_reservation r
    WHERE r.shipment_id IN (SELECT shipment_id FROM params) AND r.serial_no <> '*'
    UNION
    SELECT TO_CHAR(h.c_shipment_id) AS shipment_id, h.part_no AS sku, h.serial_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = 'OESHIP' AND h.c_shipment_id IN (SELECT shipment_id FROM params) AND h.serial_no <> '*'
),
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
         AND h.transaction_code = 'OOREC' AND h.direction = '+'
    ) WHERE rn = 1
),
root AS (
    SELECT DISTINCT order_no, release_no, sequence_no FROM tyre
),
-- net material consumed per shop order / part / lot
cons AS (
    SELECT h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no,
           h.contract, h.part_no, h.lot_batch_no,
           SUM(CASE h.direction WHEN '-' THEN h.quantity ELSE -h.quantity END) AS qty
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code IN ('BACFLUSH', 'SOISS', 'SOUNISS')
    GROUP BY h.source_ref1, h.source_ref2, h.source_ref3, h.contract, h.part_no, h.lot_batch_no
    HAVING SUM(CASE h.direction WHEN '-' THEN h.quantity ELSE -h.quantity END) > 0
),
-- which shop order produced a part + lot
made AS (
    SELECT h.part_no, h.lot_batch_no,
           h.source_ref1 AS order_no, h.source_ref2 AS release_no, h.source_ref3 AS sequence_no
    FROM ifsapp.inventory_transaction_hist2 h
    WHERE h.transaction_code = 'OOREC' AND h.lot_batch_no <> '*'
    GROUP BY h.part_no, h.lot_batch_no, h.source_ref1, h.source_ref2, h.source_ref3
),
-- recursive genealogy walk; part_share = fraction of the order's output that ends in ONE tyre
walk (lvl, root_order, root_rel, root_seq, order_no, release_no, sequence_no, part_share) AS (
    SELECT 1, r.order_no, r.release_no, r.sequence_no, r.order_no, r.release_no, r.sequence_no,
           1 / COALESCE(NULLIF(so.qty_complete, 0), NULLIF(so.revised_qty_due, 0))
    FROM root r
    JOIN ifsapp.shop_ord so
      ON so.order_no = r.order_no AND so.release_no = r.release_no AND so.sequence_no = r.sequence_no
    UNION ALL
    SELECT w.lvl + 1, w.root_order, w.root_rel, w.root_seq, m.order_no, m.release_no, m.sequence_no,
           w.part_share * c.qty / COALESCE(NULLIF(so.qty_complete, 0), NULLIF(so.revised_qty_due, 0))
    FROM walk w
    JOIN cons c
      ON c.order_no = w.order_no AND c.release_no = w.release_no AND c.sequence_no = w.sequence_no
    JOIN ifsapp.inventory_part ip
      ON ip.contract = c.contract AND ip.part_no = c.part_no
    JOIN made m
      ON m.part_no = c.part_no AND m.lot_batch_no = c.lot_batch_no
    JOIN ifsapp.shop_ord so
      ON so.order_no = m.order_no AND so.release_no = m.release_no AND so.sequence_no = m.sequence_no
    WHERE w.lvl < 15
      AND NVL(ip.part_product_family, '#') <> 'RRB'
)
CYCLE order_no, release_no, sequence_no SET is_cycle TO 'Y' DEFAULT 'N',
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
    WHERE w.is_cycle = 'N' AND ip.part_product_family = 'RRB'
    GROUP BY w.root_order, w.root_rel, w.root_seq, w.order_no, w.release_no, w.sequence_no,
             c.contract, c.part_no, c.lot_batch_no
),
-- compound produced by the mixing order that consumed the raw rubber: code + batch no(s)
cmp AS (
    SELECT order_no, release_no, sequence_no,
           MIN(part_no) AS cmp_part,
           LISTAGG(CASE WHEN rn <= 15 THEN lot_batch_no END, ', ')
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
               ifsapp.inventory_part_api.Get_Weight_Net('GRI01', x.sku)) AS sku_weight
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
               a.source_ref1 || '-' || a.source_ref4 AS grn_no,
               NULL AS vendor_batch,
               ROW_NUMBER() OVER (PARTITION BY a.part_no, a.lot_batch_no
                                  ORDER BY a.date_created, a.transaction_id) AS rn
        FROM ifsapp.inventory_transaction_hist2 a
        WHERE a.transaction_code = 'ARRIVAL' AND a.direction = '+'
          AND (a.part_no, a.lot_batch_no) IN (SELECT rm_part, rm_lot FROM leaf)
    ) WHERE rn = 1
)
SELECT t.shipment_id                        AS "SHIP",
       t.sku                                AS "SKU",
       si2.sku_desc                         AS "SKUDESC",
       ROUND(si2.sku_weight, 3)             AS "SKUWT",
       t.serial_no                          AS "SERIAL",
       TO_CHAR(t.date_created, 'YYYY')             AS "PYEAR",
       TO_CHAR(t.date_created, 'YYYY-MM-DD')       AS "PDATE",
       NVL(sot.c_production_plant, REGEXP_SUBSTR(t.location_no, '^[^-]+'))                   AS "PLANT",
       t.tyre_lot                           AS "PLOT",
       1                                    AS "PQTY",
       l.rm_part                            AS "RM",
       NVL(pr.part_desc, ip.description)    AS "RMDESC",
       ip.unit_meas                         AS "UOM",
       ROUND(l.kg, 4)                       AS "KG",
       l.rm_lot                             AS "RMLOT",
       cp.cmp_part                          AS "CMP",
       pc.part_desc                         AS "CMPDESC",
       cp.cmp_batch || CASE WHEN cp.cmp_lots > 15
                            THEN ' (+' || (cp.cmp_lots - 15) || ' more)' END AS "CMPBATCH",
       g.grn_no                             AS "GRN",
       ip.customs_stat_no                   AS "HSN",
       ip.c_eudr_flag                       AS "EUDRFLAG",
       g.vendor_batch                       AS "VBATCH",
       g.po_no                              AS "PO",
       po.vendor_no                         AS "SUPP",
       si.name                              AS "SUPPNAME",
       TO_CHAR(g.arrival_date, 'YYYY-MM-DD') AS "GRNDATE",
       t.order_no                           AS "TORDER",
       t.release_no                         AS "TREL",
       t.sequence_no                        AS "TSEQ",
       l.mix_order                          AS "MORDER",
       l.lvl                                AS "LVL"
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
ORDER BY t.shipment_id, t.sku, t.serial_no, l.rm_part, l.rm_lot, l.mix_order
