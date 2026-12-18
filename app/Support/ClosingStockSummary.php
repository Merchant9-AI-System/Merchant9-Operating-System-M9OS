<?php

namespace App\Support;

use App\Models\Jemisys\InventoryPiece;

/**
 * Ringkasan closing stok setiap holder (cawangan) drpd cermin JEMiSys (jemisys_inventory_mirror) - meniru laporan "Stock Count By Holder"
 * (fail Stock - All ... (Summary).xls) mengikut peraturan skill summarize-closing-stock:
 *  - Holder = StoreCode, kod item = CategoryCode, Gold Wt = SUM(GoldWeight), Cost = SUM(DiamondCost) (Cost PERTAMA laporan, BUKAN Cost2).
 *    DiamondCost (bukan TotalCost) yang sepadan TEPAT dgn Cost laporan: disahkan pada SECURITY (stok statik) - 17 daripada 17 kategori sama,
 *    termasuk RL, C9, CP dan PCG yang TotalCost kosong atau berbeza;
 *    stok = piece dgn QtyOnHand > 0 (piece transit masih dikira di cawangan penghantar, spt JEMiSys).
 *  - SECURITY diabaikan sepenuhnya (dicatat sahaja).
 *  - Cawangan (bukan HQ): berat tolak kategori SILBAR (item SILBAR); Cost PENUH (kos SILBAR kekal).
 *  - HQ: berat DAN Cost tolak kategori BAR dan SPL (GB bukan BAR, kekal).
 * Kiraan dgn bcmath (Decimal): berat 3 tempat perpuluhan, Cost 4; jumlah dikira drpd nilai tidak dibundarkan.
 *
 * Consignment (untuk Own Stock = All Stock tolak consignment): piece dgn PurchInvoiceType = '3' (jenis invois pembelian consignment) - disahkan padan
 * tepat dgn baris Consignment Excel (DAMAI 59.32 g / RM15,968.33, TTDI, NILAI, PERLING, WM, HQ). consignment() mengira dgn peraturan pengecualian yg sama.
 *
 * Had jujur: cermin hanya memegang stok SEMASA (disegerak harian), bukan snapshot pada tarikh lepas - angka ini ialah stok pada masa segerak
 * terakhir (`as_of`). Lajur Cost2 belum ditiru.
 */
class ClosingStockSummary
{
    /** Jenis invois pembelian (PurchInvoiceType) bagi stok consignment. */
    public const CONSIGNMENT_PURCH_INVOICE_TYPE = '3';

    /** Holder diabaikan sepenuhnya daripada jadual dan jumlah. */
    public const IGNORED_HOLDERS = ['SECURITY'];

    public const HQ = 'HQ';

    /** Kategori ditolak daripada cawangan (bukan HQ): berat sahaja. */
    public const BRANCH_EXCLUDED_CATEGORIES = ['SILBAR'];

    /** Kategori ditolak daripada HQ: berat dan Cost. */
    public const HQ_EXCLUDED_CATEGORIES = ['BAR', 'SPL'];

    /** Susunan paparan (ikut laporan sumber); holder lain dalam laporan disusun selepasnya, mengikut abjad. */
    public const ORDER = ['DAMAI', 'TTDI', 'SGBESI', 'NILAI', 'WM', 'PERLING', 'WEB', 'HQ'];

    private const WEIGHT_SCALE = 3;

    private const COST_SCALE = 4;

    /**
     * @return array{as_of: string|null, holders: list<array<string, mixed>>, total: array{weight: string, cost: string, pieces: int}, ignored: list<array<string, mixed>>}
     */
    public static function summarize(): array
    {
        $rows = self::rows();

        $asOf = InventoryPiece::query()->toBase()->max('synced_at');

        return ['as_of' => $asOf === null ? null : (string) $asOf] + self::fromRows($rows);
    }

    /**
     * Stok consignment sahaja (PurchInvoiceType = '3'), dgn peraturan pengecualian yg sama spt summarize() - ditolak daripada All Stock untuk Own Stock.
     *
     * @return array{holders: list<array<string, mixed>>, total: array{weight: string, cost: string, pieces: int}, ignored: list<array<string, mixed>>}
     */
    public static function consignment(): array
    {
        return self::fromRows(self::rows(consignmentOnly: true));
    }

    /**
     * Pengiraan tulen (tanpa pangkalan data) drpd baris holder x kategori.
     *
     * @param  list<array{holder: string, category: string, pieces: int, weight: string|int|float, cost: string|int|float}>  $rows
     * @return array{holders: list<array<string, mixed>>, total: array{weight: string, cost: string, pieces: int}, ignored: list<array<string, mixed>>}
     */
    public static function fromRows(array $rows): array
    {
        $byHolder = [];

        foreach ($rows as $row) {
            $holder = strtoupper(trim($row['holder']));

            if ($holder === '') {
                continue;
            }

            $byHolder[$holder][] = [
                'category' => strtoupper(trim($row['category'])),
                'pieces' => (int) $row['pieces'],
                'weight' => self::num($row['weight']),
                'cost' => self::num($row['cost']),
            ];
        }

        $holders = [];
        $ignored = [];

        foreach ($byHolder as $holder => $items) {
            $gross = self::sum($items);

            if (in_array($holder, self::IGNORED_HOLDERS, true)) {
                $ignored[] = ['holder' => $holder, 'weight' => self::fmt($gross['weight'], self::WEIGHT_SCALE), 'cost' => self::fmt($gross['cost'], 2), 'pieces' => $gross['pieces']];

                continue;
            }

            $isHq = $holder === self::HQ;
            $excludedCategories = $isHq ? self::HQ_EXCLUDED_CATEGORIES : self::BRANCH_EXCLUDED_CATEGORIES;
            $excluded = array_values(array_filter($items, fn (array $i) => in_array($i['category'], $excludedCategories, true)));
            $excludedSum = self::sum($excluded);

            $weight = bcsub($gross['weight'], $excludedSum['weight'], self::WEIGHT_SCALE);
            // Cawangan: Cost penuh (kos SILBAR kekal). HQ: Cost BAR dan SPL turut ditolak.
            $cost = $isHq ? bcsub($gross['cost'], $excludedSum['cost'], self::COST_SCALE) : $gross['cost'];

            $holders[] = [
                'holder' => $holder,
                'weight' => $weight,
                'cost' => $cost,
                'pieces' => $gross['pieces'] - ($isHq ? $excludedSum['pieces'] : 0),
                'gross_weight' => $gross['weight'],
                'gross_cost' => $gross['cost'],
                'excluded' => array_map(fn (array $i) => ['category' => $i['category'], 'pieces' => $i['pieces'], 'weight' => $i['weight'], 'cost' => $i['cost']], $excluded),
                'excluded_weight' => $excludedSum['weight'],
                'excluded_cost' => $isHq ? $excludedSum['cost'] : '0',
            ];
        }

        $order = array_flip(self::ORDER);
        usort($holders, fn (array $a, array $b) => [$order[$a['holder']] ?? PHP_INT_MAX, $a['holder']] <=> [$order[$b['holder']] ?? PHP_INT_MAX, $b['holder']]);

        $totalWeight = '0';
        $totalCost = '0';
        $totalPieces = 0;

        foreach ($holders as $h) {
            $totalWeight = bcadd($totalWeight, $h['weight'], self::WEIGHT_SCALE);
            $totalCost = bcadd($totalCost, $h['cost'], self::COST_SCALE);
            $totalPieces += $h['pieces'];
        }

        return ['holders' => $holders, 'total' => ['weight' => $totalWeight, 'cost' => $totalCost, 'pieces' => $totalPieces], 'ignored' => $ignored];
    }

    /**
     * Baris holder x kategori drpd cermin (stok = QtyOnHand > 0).
     *
     * @return list<array{holder: string, category: string, pieces: int, weight: string, cost: string}>
     */
    private static function rows(bool $consignmentOnly = false): array
    {
        return InventoryPiece::query()
            ->where('QtyOnHand', '>', 0)
            ->when($consignmentOnly, fn ($q) => $q->whereRaw('RTRIM(PurchInvoiceType) = ?', [self::CONSIGNMENT_PURCH_INVOICE_TYPE]))
            ->selectRaw('UPPER(RTRIM(StoreCode)) AS holder, UPPER(RTRIM(CategoryCode)) AS category, COUNT(*) AS pieces, SUM(GoldWeight) AS weight, SUM(DiamondCost) AS cost')
            ->groupByRaw('UPPER(RTRIM(StoreCode)), UPPER(RTRIM(CategoryCode))')
            ->toBase()
            ->get()
            ->map(fn ($r) => ['holder' => (string) $r->holder, 'category' => (string) $r->category, 'pieces' => (int) $r->pieces, 'weight' => (string) ($r->weight ?? '0'), 'cost' => (string) ($r->cost ?? '0')])
            ->all();
    }

    /** Format nombor tegas (2 tempat perpuluhan dibundar separuh-naik, pemisah ribu) utk paparan. */
    public static function format(string $value, int $decimals = 2): string
    {
        return number_format((float) self::fmt($value, $decimals), $decimals);
    }

    /** @param  list<array{pieces: int, weight: string, cost: string}>  $items */
    private static function sum(array $items): array
    {
        $weight = '0';
        $cost = '0';
        $pieces = 0;

        foreach ($items as $i) {
            $weight = bcadd($weight, $i['weight'], self::WEIGHT_SCALE);
            $cost = bcadd($cost, $i['cost'], self::COST_SCALE);
            $pieces += $i['pieces'];
        }

        return ['weight' => $weight, 'cost' => $cost, 'pieces' => $pieces];
    }

    private static function num(string|int|float $value): string
    {
        $string = is_float($value) ? number_format($value, 6, '.', '') : trim((string) $value);

        return is_numeric($string) ? $string : '0';
    }

    /** Bundar separuh-naik ke $scale tempat perpuluhan (bcmath hanya memotong). */
    private static function fmt(string $value, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return bcadd($value, bccomp($value, '0', 10) >= 0 ? $half : '-'.$half, $scale);
    }
}
