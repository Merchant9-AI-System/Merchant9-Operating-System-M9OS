<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Purchase BO (pembelian jewellery) drpd JEMiSys (TblJobSheet) untuk pool WAC - kaedah finance ("Pengiraan WAC 16 Dis 2026"):
 *  - Satu jobsheet = satu baris pembelian; tarikh = InvoiceDate; jobsheet dibatalkan (Status 'C') diabaikan.
 *  - Berat = GoldWeight, RM = LocalAmount.
 *  - GOLD BAR: jobsheet vendor Go Capital (ACE), Eliz Precious Metals (EPM) dan Abdul Razak (AG) - tidak masuk pool.
 *  - C9: jobsheet tiada berat - Non-Weight, tidak masuk pool.
 *  - UPAH SAHAJA (ditunda): jewellery dgn RM/g kurang RM100 (kos emas belum masuk) - berat DAN RM dikeluarkan sehingga kos masuk.
 *  - JEWELLERY: selebihnya - masuk pool.
 * Disahkan: November 2026 menghasilkan tepat 149 jobsheet / 86,290.86 g / RM41,248,824.54 (jewellery), Gold Bar 45,900 g / RM23,059,667.90 dan C9
 * RM344,057.50 - sama dgn angka finance.
 *
 * Kiraan bcmath. Pertanyaan dihadkan tarikh + WITH (NOLOCK) + had masa (nota keselamatan JEMiSys); hanya lajur kepala jobsheet (puluhan hingga
 * ratusan baris sebulan).
 */
class BoPurchase
{
    public const GOLD_BAR = 'gold_bar';

    public const C9 = 'c9';

    public const LABOUR_ONLY = 'labour_only';

    public const JEWELLERY = 'jewellery';

    /** Vendor Gold Bar: Go Capital, Eliz Precious Metals, Abdul Razak. */
    public const GOLD_BAR_VENDORS = ['ACE', 'EPM', 'AG'];

    /** Jewellery dgn RM/g di bawah ini dianggap "upah sahaja" (kos emas belum masuk). */
    public const LABOUR_ONLY_BELOW_PER_GRAM = '100';

    private const CONNECTION = 'jemisys';

    /**
     * Ringkasan pembelian InvoiceDate dlm [$from, $to] (inklusif, Y-m-d).
     *
     * @return array<string, array{jobsheets: int, weight: string, cost: string}>
     */
    public static function between(string $from, string $to): array
    {
        $rows = SqlServerQueryTimeout::run(self::CONNECTION, fn () => DB::connection(self::CONNECTION)->select(
            "SELECT RTRIM(VendorCode) AS vendor, GoldWeight AS weight, LocalAmount AS amount
             FROM TblJobSheet WITH (NOLOCK)
             WHERE InvoiceDate >= ? AND InvoiceDate < DATEADD(day, 1, CAST(? AS date)) AND RTRIM(Status) <> 'C'",
            [$from, $to],
        ), SqlServerQueryTimeout::HEAVY_SECONDS);

        return self::summarize(array_map(fn ($r) => ['vendor' => (string) $r->vendor, 'weight' => (string) ($r->weight ?? '0'), 'amount' => (string) ($r->amount ?? '0')], $rows));
    }

    /**
     * Pengelasan satu jobsheet.
     *
     * @param  string|int|float  $weight
     * @param  string|int|float  $amount
     */
    public static function classify(string $vendor, $weight, $amount): string
    {
        $weight = self::num($weight);
        $amount = self::num($amount);

        if (in_array(strtoupper(trim($vendor)), self::GOLD_BAR_VENDORS, true)) {
            return self::GOLD_BAR;
        }

        if (bccomp($weight, '0', 4) === 0) {
            return self::C9;
        }

        // RM/g < ambang  <=>  RM < ambang x berat (elak pembahagian).
        return bccomp($amount, bcmul(self::LABOUR_ONLY_BELOW_PER_GRAM, $weight, 6), 6) < 0 ? self::LABOUR_ONLY : self::JEWELLERY;
    }

    /**
     * Pengiraan tulen drpd baris jobsheet.
     *
     * @param  list<array{vendor: string, weight: string|int|float, amount: string|int|float}>  $jobsheets
     * @return array<string, array{jobsheets: int, weight: string, cost: string}>
     */
    public static function summarize(array $jobsheets): array
    {
        $totals = [];

        foreach ([self::JEWELLERY, self::GOLD_BAR, self::C9, self::LABOUR_ONLY] as $class) {
            $totals[$class] = ['jobsheets' => 0, 'weight' => '0', 'cost' => '0'];
        }

        foreach ($jobsheets as $js) {
            $class = self::classify($js['vendor'], $js['weight'], $js['amount']);
            $weight = self::num($js['weight']);
            $amount = self::num($js['amount']);

            // Baris tanpa berat dan tanpa RM (cth. rekod IN kosong) bukan pembelian.
            if (bccomp($weight, '0', 4) === 0 && bccomp($amount, '0', 4) === 0) {
                continue;
            }

            $totals[$class]['jobsheets']++;
            $totals[$class]['weight'] = bcadd($totals[$class]['weight'], $weight, 4);
            $totals[$class]['cost'] = bcadd($totals[$class]['cost'], $amount, 4);
        }

        return $totals;
    }

    /**
     * Jumlahkan beberapa ringkasan tempoh (hasil between()/summarize()) kepada satu.
     *
     * @param  array<string, array{jobsheets: int, weight: string, cost: string}>  ...$periods
     * @return array<string, array{jobsheets: int, weight: string, cost: string}>
     */
    public static function merge(array ...$periods): array
    {
        $totals = self::summarize([]);

        foreach ($periods as $period) {
            foreach ($totals as $class => $total) {
                $row = $period[$class] ?? ['jobsheets' => 0, 'weight' => '0', 'cost' => '0'];
                $totals[$class] = [
                    'jobsheets' => $total['jobsheets'] + (int) $row['jobsheets'],
                    'weight' => bcadd($total['weight'], self::num($row['weight']), 4),
                    'cost' => bcadd($total['cost'], self::num($row['cost']), 4),
                ];
            }
        }

        return $totals;
    }

    private static function num(mixed $value): string
    {
        $string = is_float($value) ? number_format($value, 6, '.', '') : trim((string) $value);

        return is_numeric($string) ? $string : '0';
    }
}
