<?php

namespace App\Support;

use App\Models\Jemisys\InventoryPiece;
use App\Models\WacLimitRevision;
use Illuminate\Support\Carbon;

/**
 * Blok "WAC (Own Stock)" (Excel Stock - All ... (Summary) Sheet2; kaedah finance "Pengiraan WAC 16 Dis 2026"):
 *  - Pool = pembukaan 2025 + Purchase jewellery 2026. Asas (config dashboard.wac) = angka finance hingga `purchase_as_of` (31 Okt);
 *    pembelian SELEPAS tarikh itu dikira terus daripada JEMiSys TblJobSheet (BoPurchase: jewellery sahaja, tolak Gold Bar, C9 dan "upah sahaja").
 *  - Average price = ROUND(pool RM / pool gram, 2). WAC = berat stok x Average price.
 *  - Non Weight = Cost (DiamondCost) baris kategori berat 0 + PCG + SILBAR; HQ tolak BAR dan SPL; SECURITY diabaikan.
 *  - Total Closing = WAC + Non Weight; `max_total` = had maksimum Total WAC (bukan sasaran minimum): berat maksimum = (had - Non Weight) / Average price.
 *
 * Had jujur: berat stok = jumlah ClosingStockSummary (SEMUA stok - cermin tiada bendera consignment, jadi "Own Stock" tak boleh diasingkan); stok ialah
 * stok semasa cermin, bukan akhir bulan. Jobsheet "upah sahaja" (kos emas belum masuk) ditunda dan akan masuk pool bila kosnya masuk. Kiraan bcmath.
 */
class WacEstimate
{
    /** Kategori yang sentiasa Non-Weight walau ada berat kecil / bernilai. */
    public const NON_WEIGHT_CATEGORIES = ['PCG', 'SILBAR'];

    /**
     * @param  array<string, mixed>|null  $closing  hasil ClosingStockSummary::summarize() (null = kira sekarang)
     * @param  array<string, array{jobsheets: int, weight: string, cost: string}>|null  $purchase  hasil BoPurchase (null = kira daripada JEMiSys, selepas `purchase_as_of` hingga hari ini)
     * @param  array<string, string>|null  $nonWeight  holder => Cost Non-Weight (null = kira drpd cermin; diberi utk pandangan Own Stock)
     * @return array<string, mixed>
     */
    public static function compute(?array $closing = null, ?array $purchase = null, ?array $nonWeight = null): array
    {
        $closing ??= ClosingStockSummary::summarize();
        $cfg = config('dashboard.wac');

        $asOf = (string) $cfg['purchase_as_of'];
        $from = Carbon::parse($asOf)->addDay()->toDateString();
        $to = now('Asia/Kuala_Lumpur')->toDateString();
        $purchase ??= BoPurchase::between($from, $to);
        $jewellery = $purchase[BoPurchase::JEWELLERY];

        return self::calculate(
            openingWeight: self::num($cfg['opening_weight']),
            openingCost: self::num($cfg['opening_cost']),
            purchaseWeight: self::num($cfg['purchase_weight']),
            purchaseCost: self::num($cfg['purchase_cost']),
            deltaWeight: self::num($jewellery['weight']),
            deltaCost: self::num($jewellery['cost']),
            stockWeight: $closing['total']['weight'],
            nonWeight: $nonWeight ?? self::nonWeightByHolder(),
            maxTotal: WacLimitRevision::currentMaxTotal(),
        ) + [
            'stock_as_of' => $closing['as_of'] ?? null,
            'purchase_as_of' => $asOf,
            'delta_from' => $from,
            'delta_to' => $to,
            'delta_jobsheets' => $jewellery['jobsheets'],
            'purchase_detail' => $purchase,
        ];
    }

    /**
     * Pengiraan tulen (tanpa pangkalan data).
     *
     * @param  array<string, string>  $nonWeight  holder => Cost Non-Weight
     * @return array<string, mixed>
     */
    public static function calculate(string $openingWeight, string $openingCost, string $purchaseWeight, string $purchaseCost, string $deltaWeight, string $deltaCost, string $stockWeight, array $nonWeight, string $maxTotal): array
    {
        $poolWeight = bcadd(bcadd($openingWeight, $purchaseWeight, 3), $deltaWeight, 3);
        $poolCost = bcadd(bcadd($openingCost, $purchaseCost, 4), $deltaCost, 4);
        $average = bccomp($poolWeight, '0', 3) > 0 ? self::round(bcdiv($poolCost, $poolWeight, 10), 2) : '0.00';
        $wac = self::round(bcmul($stockWeight, $average, 6), 2);

        $nonWeightTotal = '0';

        foreach ($nonWeight as $cost) {
            $nonWeightTotal = bcadd($nonWeightTotal, $cost, 4);
        }

        $nonWeightTotal = self::round($nonWeightTotal, 2);
        $total = bcadd($wac, $nonWeightTotal, 2);

        return [
            'opening' => ['weight' => $openingWeight, 'cost' => $openingCost],
            'purchase_excel' => ['weight' => $purchaseWeight, 'cost' => $purchaseCost],
            'purchase_delta' => ['weight' => self::round($deltaWeight, 2), 'cost' => self::round($deltaCost, 2)],
            'pool' => ['weight' => $poolWeight, 'cost' => self::round($poolCost, 2)],
            'average_price' => $average,
            'stock_weight' => $stockWeight,
            'wac' => $wac,
            'non_weight' => $nonWeightTotal,
            'non_weight_by_holder' => $nonWeight,
            'total_closing' => $total,
            'max_total' => $maxTotal,
            // Positif = melebihi had; negatif = ruang yang masih ada.
            'over_limit_by' => bcsub($total, $maxTotal, 2),
            'max_stock_weight' => bccomp($average, '0', 2) > 0 ? self::round(bcdiv(bcsub($maxTotal, $nonWeightTotal, 2), $average, 6), 2) : '0.00',
        ];
    }

    /**
     * Cost Non-Weight setiap holder, mengikut BARIS KATEGORI (spt laporan Excel): kategori yang jumlah beratnya 0 (C9, CP, CD, BOX...) ditambah
     * PCG dan SILBAR (sentiasa Non-Weight walau ada berat); HQ tolak BAR dan SPL; SECURITY diabaikan. Sepadan tepat dgn Excel (cth. DAMAI 30 Nov:
     * C9 + CP + PCG + SILBAR = RM500,139.64).
     *
     * @param  bool  $consignmentOnly  hanya stok consignment (PurchInvoiceType = 3) - ditolak untuk Own Stock
     * @return array<string, string> holder => Cost
     */
    public static function nonWeightByHolder(bool $consignmentOnly = false): array
    {
        $rows = InventoryPiece::query()
            ->where('QtyOnHand', '>', 0)
            ->when($consignmentOnly, fn ($q) => $q->whereRaw('RTRIM(PurchInvoiceType) = ?', [ClosingStockSummary::CONSIGNMENT_PURCH_INVOICE_TYPE]))
            ->selectRaw('UPPER(RTRIM(StoreCode)) AS holder, UPPER(RTRIM(CategoryCode)) AS category, SUM(GoldWeight) AS weight, SUM(DiamondCost) AS cost')
            ->groupByRaw('UPPER(RTRIM(StoreCode)), UPPER(RTRIM(CategoryCode))')
            ->toBase()
            ->get();

        $byHolder = [];

        foreach ($rows as $row) {
            $holder = (string) $row->holder;
            $category = (string) $row->category;

            if ($holder === '' || in_array($holder, ClosingStockSummary::IGNORED_HOLDERS, true)) {
                continue;
            }

            if ($holder === ClosingStockSummary::HQ && in_array($category, ClosingStockSummary::HQ_EXCLUDED_CATEGORIES, true)) {
                continue;
            }

            $noWeight = bccomp(self::num($row->weight ?? 0), '0.0005', 4) < 0;

            if ($noWeight || in_array($category, self::NON_WEIGHT_CATEGORIES, true)) {
                $byHolder[$holder] = bcadd($byHolder[$holder] ?? '0', self::num($row->cost ?? 0), 4);
            }
        }

        return $byHolder;
    }

    private static function num(mixed $value): string
    {
        $string = is_float($value) ? number_format($value, 6, '.', '') : trim((string) $value);

        return is_numeric($string) ? $string : '0';
    }

    /** Bundar separuh-naik (bcmath hanya memotong). */
    private static function round(string $value, int $scale): string
    {
        $half = '0.'.str_repeat('0', $scale).'5';

        return bcadd($value, bccomp($value, '0', 10) >= 0 ? $half : '-'.$half, $scale);
    }
}
