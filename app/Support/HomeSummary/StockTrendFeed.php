<?php

namespace App\Support\HomeSummary;

use App\Models\DailyStockSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Panel "Jualan vs Stok Harian": satu baris setiap hari - berat emas dijual (cermin, ikut SalesDate), berat emas masuk stok (stock in - StockSnapshotter::stockInByDay) dan stok hujung hari (gram).
 *
 * Stok datang drpd jadual daily_stock_snapshots (rujuk StockSnapshotter): snapshot sebenar mengikut cawangan; bagi hari sebelum
 * snapshot wujud, anggaran (is_estimate): jumlah syarikat bagi semua cawangan, atau jumlah anggaran cawangan dalam skop. Skop terpilih menggunakan anggaran setiap cawangan (kaitan keping dgn cawangan SEMASA - kurang tepat bagi cawangan yang banyak memindah keluar).
 */
class StockTrendFeed
{
    public const DAYS = [30, 60, 90];

    private const CACHE_MINUTES = 30;

    public static function normalizeDays(mixed $days): int
    {
        return in_array((int) $days, self::DAYS, true) ? (int) $days : self::DAYS[0];
    }

    /**
     * @param  array<int, string>|null  $stores  null = semua
     * @return array<string, mixed>
     */
    public function forStores(?array $stores, int $days): array
    {
        $scope = $stores === null ? null : StoreScope::stores($stores);
        $to = Carbon::now('Asia/Kuala_Lumpur')->startOfDay()->subDay();   // hari lengkap terakhir = semalam
        $from = $to->copy()->subDays($days - 1);

        return Cache::remember(
            'home:stock-trend:v3:'.$days.':'.md5(json_encode($scope)).':'.$to->toDateString(),
            now()->addMinutes(self::CACHE_MINUTES),
            fn () => $this->build($scope, $from, $to, $stores),
        );
    }

    /**
     * @param  array<int, string>|null  $scope
     * @param  array<int, string>|null  $stores
     * @return array<string, mixed>
     */
    private function build(?array $scope, Carbon $from, Carbon $to, ?array $stores): array
    {
        $sales = StockSnapshotter::soldByDay($from, $to, $scope);
        $stockIn = StockSnapshotter::stockInByDayAndType($from, $to, $scope);
        $stock = $this->stockByDay($scope, $from, $to);

        $rows = [];

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $rows[] = [
                'date' => $key,
                'label' => $day->format('d/m'),
                'sold_g' => round((float) ($sales[$key] ?? 0), 2),
                'in_g' => $stockIn[$key]['total'] ?? 0.0,
                'in_supplier_g' => $stockIn[$key]['supplier'] ?? 0.0,
                'in_other_g' => $stockIn[$key]['other'] ?? 0.0,
                'in_transfer_g' => $stockIn[$key]['transfer'] ?? 0.0,
                'stock_g' => $stock[$key]['g'] ?? null,
                'estimate' => $stock[$key]['estimate'] ?? false,
            ];
        }

        $withStock = array_values(array_filter($rows, fn (array $r) => $r['stock_g'] !== null));
        $first = $withStock[0]['stock_g'] ?? null;
        $last = $withStock === [] ? null : $withStock[count($withStock) - 1]['stock_g'];
        $soldTotal = array_sum(array_column($rows, 'sold_g'));

        return [
            'scope_label' => StoreScope::label($stores),
            'days' => count($rows),
            'from' => $from->format('d/m/Y'),
            'to' => $to->format('d/m/Y'),
            'rows' => $rows,
            'sold_total_g' => round($soldTotal, 2),
            'in_total_g' => round(array_sum(array_column($rows, 'in_g')), 2),
            // Pecahan jenis stok masuk (jumlah tempoh): supplier / bukan supplier / transfer masuk (cawangan sahaja).
            'in_types' => [
                ['key' => 'supplier', 'label' => 'Supplier', 'g' => round(array_sum(array_column($rows, 'in_supplier_g')), 2)],
                ['key' => 'other', 'label' => 'Bukan supplier', 'g' => round(array_sum(array_column($rows, 'in_other_g')), 2)],
                ['key' => 'transfer', 'label' => 'Transfer masuk', 'g' => round(array_sum(array_column($rows, 'in_transfer_g')), 2)],
            ],
            // company = pembelian baharu syarikat (semua cawangan); branch = semua penerimaan di cawangan dalam skop (termasuk transfer masuk).
            'in_basis' => $scope === null ? 'company' : 'branch',
            'sold_avg_g' => count($rows) > 0 ? round($soldTotal / count($rows), 2) : 0.0,
            'stock_latest_g' => $last,
            'stock_change_g' => $first !== null && $last !== null ? round($last - $first, 2) : null,
            'has_estimate' => collect($rows)->contains('estimate', true),
            // Tarikh pertama stok SEBENAR (snapshot harian) dalam julat; hari sebelumnya ialah anggaran. null = semua anggaran / tiada data.
            'real_from' => ($realFrom = collect($rows)->first(fn (array $r) => $r['stock_g'] !== null && ! $r['estimate'])) === null ? null : $realFrom['date'],
            'estimate_to' => ($estimateTo = collect($rows)->last(fn (array $r) => $r['estimate'])) === null ? null : $estimateTo['date'],
        ];
    }

    /**
     * @param  array<int, string>|null  $scope
     * @return array<string, array{g: float, estimate: bool}>
     */
    private function stockByDay(?array $scope, Carbon $from, Carbon $to): array
    {
        $rows = DailyStockSnapshot::query()
            ->whereBetween('snapshot_date', [$from->toDateString(), $to->toDateString()])
            ->get()
            ->groupBy(fn (DailyStockSnapshot $s) => $s->snapshot_date->toDateString());

        $result = [];

        foreach ($rows as $day => $snapshots) {
            $inScope = fn (DailyStockSnapshot $s) => $scope === null || in_array($s->store_code, $scope, true);
            $real = $snapshots->where('is_estimate', false)->filter($inScope);

            if ($real->isNotEmpty()) {
                $result[$day] = ['g' => round((float) $real->sum('weight_g'), 2), 'estimate' => false];

                continue;
            }

            // Anggaran: jumlah syarikat ('ALL') bagi semua cawangan; jumlah anggaran setiap cawangan dalam skop bagi skop terpilih.
            $estimates = $scope === null
                ? $snapshots->where('store_code', DailyStockSnapshot::COMPANY)
                : $snapshots->where('is_estimate', true)->filter($inScope);

            if ($estimates->isNotEmpty()) {
                $result[$day] = ['g' => round((float) $estimates->sum('weight_g'), 2), 'estimate' => true];
            }
        }

        return $result;
    }
}
