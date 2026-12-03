<?php
/**
 * Sample rows in exactly the shape Queries::trace() / Queries::tree() return, so the dashboard,
 * exports and JSON can be previewed on a PC without oci8 / IFS access.
 */
final class Demo
{
    private const RM = [
        ['11130102000070', 'TSR 10 - EUDR',         '40012200'],
        ['11130102000071', 'TSR 20 - EUDR',         '40012200'],
        ['11130101000012', 'RSS 1 - EUDR',          '40012100'],
        ['11130103000005', 'LATEX CREPE - EUDR',    '40012930'],
    ];
    private const SKUS = [
        'PAB1001' => ['10.0/75-15.3 GRI GREEN XLR F12 14PR TL', 31.4],
        'PAB1004' => ['11.5/80-15.3 GRI GREEN XLR F12 14PR TL', 38.9],
        'PCB2210' => ['12.5/80-18 GRI GRIP XLR IND 12PR TL',    52.6],
        'PTB3307' => ['400/60-15.5 GRI GREEN XLR 55 14PR TL',   47.2],
        'PMB4120' => ['16.5/85-24 GRI GRIP XLR 12PR TL',        96.8],
        'PAB1018' => ['7.50-16 GRI GREEN EX F6 8PR TT',         19.7],
        'PCB2245' => ['10-16.5 GRI FIT XLR SK7 10PR TL',        27.3],
    ];
    private const COMPOUNDS = [
        ['MB-NR-1021', 'NR MASTER BATCH 1021'],
        ['MB-NR-1040', 'NR MASTER BATCH 1040'],
        ['MB-NR-2210', 'NR/BR MASTER BATCH 2210'],
    ];

    /** Fixed GRN pool so the sample register matches across shipments. */
    public static function grnPool(): array
    {
        mt_srand(4242);
        $pool = [];
        for ($i = 0; $i < 30; $i++) {
            $rm = self::RM[$i % 4];
            $sup = 1 + ($i * 7) % 9;
            $pool[] = [
                'grn'  => (string)(2510107500 + $i * 13),
                'rm'   => $rm,
                'lot'  => sprintf('00%08d', 38098254 + $i * 1571),
                'po'   => 'P' . (41250 + intdiv($i, 2)),
                'supp' => sprintf('SUP%03d', $sup),
                'name' => sprintf('Demo Rubber Supplier %02d', $sup),
                'date' => date('Y-m-d', strtotime('2026-06-01') + $i * 5 * 86400),
                'qty'  => mt_rand(8, 40) * 500,
                'vb'   => $i % 3 === 0 ? '' : sprintf('VB%06d', 510000 + $i * 37),
                'inRegister' => $i % 4 !== 3,          // 1 in 4 GRNs missing from the supplied register
            ];
        }
        return $pool;
    }

    public static function registerCsv(): string
    {
        $out = "GRN No,Posting Date,Qty KG,PO No,Supplier ID,Supplier Name\n";
        foreach (self::grnPool() as $g) {
            if (!$g['inRegister']) continue;
            $out .= "{$g['grn']},{$g['date']},{$g['qty']},{$g['po']},{$g['supp']},{$g['name']}\n";
        }
        return $out;
    }

    public static function trace(string $mode, array $ids): array
    {
        $pool = self::grnPool();
        $skuCodes = array_keys(self::SKUS);
        $rows = [];
        foreach ($ids as $id) {
            mt_srand(crc32($mode . $id));
            $skus = array_slice($skuCodes, mt_rand(0, 2), mt_rand(2, 5));
            $ship = $mode === 'shipment' ? $id : ($mode === 'po' ? (string)(19000 + crc32($id) % 90) : null);
            foreach ($skus as $k => $sku) {
                $order = (string)(122500 + mt_rand(1, 900));
                $nTyre = $mode === 'serial' ? 1 : mt_rand(6, 22);
                $day = strtotime('2026-09-01') + mt_rand(0, 60) * 86400;
                $lot = sprintf('3%s%07d%s', ['IMP', 'MCY', 'KTR'][$k % 3], mt_rand(2510000, 2519999), mt_rand(0, 1) ? 'D' : 'N');
                // raw-rubber leaves of this tyre order (same for every tyre of the order)
                $leaves = [];
                if (mt_rand(1, 20) > 1) {                           // ~5% of orders have no rubber trace
                    $perTyre = self::SKUS[$sku][1] * mt_rand(22, 34) / 100;   // kg natural rubber in one tyre
                    $n = mt_rand(2, 5);
                    $w = []; for ($i = 0; $i < $n; $i++) $w[] = mt_rand(5, 40);
                    $sum = array_sum($w);
                    foreach ($w as $i => $wi) {
                        $g = $pool[mt_rand(0, count($pool) - 1)];
                        $noGrn = mt_rand(1, 40) === 1;
                        $cmp = self::COMPOUNDS[mt_rand(0, 2)];
                        $mix = 'MG' . (26090000 + mt_rand(100, 9999));
                        $leaves[] = [$g, round($perTyre * $wi / $sum, 4), $noGrn, mt_rand(2, 4), $cmp, $mix,
                                     sprintf('%s-B%03d', substr($mix, 2), mt_rand(1, 40))];
                    }
                }
                for ($s = 0; $s < $nTyre; $s++) {
                    $serial = $mode === 'serial' ? $id : (string)(2628800000 + mt_rand(1000, 999999));
                    $base = [
                        'SHIP' => $ship, 'SKU' => $sku, 'SKUDESC' => self::SKUS[$sku][0], 'SKUWT' => self::SKUS[$sku][1],
                        'SERIAL' => $serial,
                        'PYEAR' => date('Y', $day), 'PDATE' => date('Y-m-d', $day), 'PLANT' => 'ST3',
                        'PLOT' => $lot, 'PQTY' => 1, 'TORDER' => $mode === 'order' ? $id : $order,
                        'TREL' => '*', 'TSEQ' => '*',
                    ];
                    if (!$leaves) {
                        $rows[] = $base + array_fill_keys(['RM', 'RMDESC', 'UOM', 'KG', 'RMLOT', 'CMP', 'CMPDESC', 'CMPBATCH', 'GRN', 'HSN',
                            'EUDRFLAG', 'VBATCH', 'PO', 'SUPP', 'SUPPNAME', 'GRNDATE', 'MORDER', 'LVL'], null);
                        continue;
                    }
                    foreach ($leaves as [$g, $kg, $noGrn, $lvl, $cmp, $mix, $batch]) {
                        $rows[] = $base + [
                            'RM' => $g['rm'][0], 'RMDESC' => $g['rm'][1], 'UOM' => 'kg', 'KG' => $kg,
                            'RMLOT' => $g['lot'], 'CMP' => $cmp[0], 'CMPDESC' => $cmp[1], 'CMPBATCH' => $batch,
                            'GRN' => $noGrn ? null : $g['grn'], 'HSN' => $g['rm'][2], 'EUDRFLAG' => 'Y',
                            'VBATCH' => $noGrn ? null : ($g['vb'] ?: null), 'PO' => $mode === 'po' ? $id : ($noGrn ? null : $g['po']),
                            'SUPP' => $noGrn ? null : $g['supp'], 'SUPPNAME' => $noGrn ? null : $g['name'],
                            'GRNDATE' => $noGrn ? null : $g['date'], 'MORDER' => $mix, 'LVL' => $lvl,
                        ];
                    }
                }
            }
        }
        return $rows;
    }

    /** Sample genealogy edges for one tyre shop order (same columns as Queries::tree()). */
    public static function tree(string $order): array
    {
        mt_srand(crc32('tree' . $order));
        $pool = self::grnPool();
        $e = [];
        $edge = function (int $lvl, string $ord, array $out, array $part, string $lot, float $qty, string $uom, string $fam, ?string $src) use (&$e) {
            $e[] = ['LVL' => $lvl, 'ORD' => $ord, 'OUTPART' => $out[0], 'OUTDESC' => $out[1], 'PART' => $part[0], 'PARTDESC' => $part[1],
                    'LOT' => $lot, 'QTY' => round($qty, 5), 'UOM' => $uom, 'FAMILY' => $fam, 'ISRUBBER' => $fam === 'RRB' ? 'Y' : 'N', 'SRCORD' => $src];
        };
        $tyre = ['PAB1001', 'GREEN TYRE / CURED TYRE'];
        $parts = [
            ['TR-1021', 'TREAD EXTRUDATE 1021', 9.6], ['SW-1040', 'SIDEWALL EXTRUDATE 1040', 5.1], ['PLY-2210', 'CALENDERED PLY 2210', 3.4],
        ];
        $edge(1, $order, $tyre, ['BD-0450', 'BEAD ASSEMBLY 450'], 'BD2609-114', 2, 'pcs', 'BEAD', null);
        foreach ($parts as $i => $p) {
            $o2 = 'EX' . (26090100 + $i * 7 + mt_rand(1, 5));
            $edge(1, $order, $tyre, $p, sprintf('%s-L%03d', substr($o2, 2), mt_rand(1, 90)), $p[2], 'kg', 'SFG', $o2);
            $fm = ['FM-' . substr($p[0], 3), 'FINAL MIX COMPOUND ' . substr($p[0], 3)];
            $o3 = 'MF' . (26090300 + $i * 11 + mt_rand(1, 9));
            $edge(2, $o2, $p, $fm, sprintf('%s-B%03d', substr($o3, 2), mt_rand(1, 40)), $p[2] * 1.01, 'kg', 'CMP', $o3);
            if ($i === 2) $edge(2, $o2, $p, ['FAB-NY-1400', 'NYLON CORD FABRIC 1400D'], 'F2608-22', 0.6, 'kg', 'FABRIC', null);
            $mb = self::COMPOUNDS[$i];
            $o4 = 'MG' . (26090500 + $i * 13 + mt_rand(1, 9));
            $edge(3, $o3, $fm, $mb, sprintf('%s-B%03d', substr($o4, 2), mt_rand(1, 40)), $p[2] * 0.96, 'kg', 'CMP', $o4);
            $edge(3, $o3, $fm, ['CH-SUL-01', 'SULPHUR'], 'S2607-9', $p[2] * 0.012, 'kg', 'CHEM', null);
            $edge(3, $o3, $fm, ['CH-ACC-07', 'ACCELERATOR CBS'], 'A2607-3', $p[2] * 0.008, 'kg', 'CHEM', null);
            for ($k = 0; $k < 2; $k++) {
                $g = $pool[mt_rand(0, count($pool) - 1)];
                $edge(4, $o4, $mb, [$g['rm'][0], $g['rm'][1]], $g['lot'], $p[2] * (0.30 - $k * 0.08), 'kg', 'RRB', null);
            }
            $edge(4, $o4, $mb, ['CB-N330', 'CARBON BLACK N330'], 'CB2608-41', $p[2] * 0.27, 'kg', 'CB', null);
            $edge(4, $o4, $mb, ['OIL-AR-02', 'AROMATIC PROCESS OIL'], 'O2608-5', $p[2] * 0.05, 'kg', 'OIL', null);
        }
        return $e;
    }
}
