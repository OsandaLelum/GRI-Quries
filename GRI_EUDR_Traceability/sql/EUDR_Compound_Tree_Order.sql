/* GRI - EUDR compound genealogy of ONE tyre shop order (Oracle / IFS Apps)
   Generated from lib/queries.php (Queries::tree) - do not edit by hand.
   One row per material consumed by every shop order in the tyre's tree; QTY = quantity inside ONE tyre.
   SRCORD = shop order that produced the consumed lot (follow it down to the raw rubber). */
WITH
-- >>> SET THE TYRE SHOP ORDER HERE <<<
params AS (
    SELECT 'N2611160019' AS order_no, '*' AS release_no, '*' AS sequence_no FROM dual
),
root AS (
    SELECT so.order_no, so.release_no, so.sequence_no
    FROM ifsapp.shop_ord so
    WHERE so.order_no = (SELECT order_no FROM params) AND so.release_no = (SELECT release_no FROM params) AND so.sequence_no = (SELECT sequence_no FROM params)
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
SELECT n.lvl                                 AS "LVL",
       n.order_no                            AS "ORD",
       so.part_no                            AS "OUTPART",
       ifsapp.part_catalog_api.Get_Description(so.part_no) AS "OUTDESC",
       c.part_no                             AS "PART",
       NVL(ifsapp.part_catalog_api.Get_Description(c.part_no), ip.description) AS "PARTDESC",
       c.lot_batch_no                        AS "LOT",
       ROUND(n.part_share * c.qty, 5)        AS "QTY",
       ip.unit_meas                          AS "UOM",
       ip.part_product_family                AS "FAMILY",
       CASE WHEN ip.part_product_family = 'RRB' THEN 'Y' ELSE 'N' END AS "ISRUBBER",
       s.order_no                            AS "SRCORD"
FROM node n
JOIN ifsapp.shop_ord so
  ON so.order_no = n.order_no AND so.release_no = n.release_no AND so.sequence_no = n.sequence_no
JOIN cons c
  ON c.order_no = n.order_no AND c.release_no = n.release_no AND c.sequence_no = n.sequence_no
JOIN ifsapp.inventory_part ip
  ON ip.contract = c.contract AND ip.part_no = c.part_no
LEFT JOIN src s
  ON s.part_no = c.part_no AND s.lot_batch_no = c.lot_batch_no
 AND NVL(ip.part_product_family, '#') <> 'RRB'
ORDER BY n.lvl, n.order_no, c.part_no, c.lot_batch_no
