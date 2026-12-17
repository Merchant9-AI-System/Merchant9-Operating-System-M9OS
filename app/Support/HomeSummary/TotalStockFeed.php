<?php

namespace App\Support\HomeSummary;

use App\Models\DailyStockSnapshot;
use Illuminate\Support\Facades\Cache;

/**
 * Panel "Total Stok Semua Branch" pd /home: stok emas (berat, gram) setiap cawangan dalam skop + barang dalam transit (hanya bila skop
 * ialah semua cawangan, kerana transit tak milik mana-mana cawangan tertentu). Takrif stok: rujuk StockSnapshotter. Dicache 30 minit
 * (query atas jadual cermin yang besar) dan dikongsi semua pengguna.
 */
class TotalStockFeed
{
    private const CACHE_MINUTES = 30;

    /** Transit lebih lama daripada ini dianggap tersangkut (bukan sedang dalam perjalanan). */
    public const STUCK_DAYS = 30;

    /**
     * @param  array<int, string>|null  $stores  null = semua
     * @return array<string, mixed>
     */
    public function forStores(?array $stores): array
    {
        $current = Cache::remember('home:total-stock:v1', now()->addMinutes(self::CACHE_MINUTES), fn () => StockSnapshotter::current());
        $scope = $stores === null ? null : StoreScope::stores($stores);

        $rows = collect($current)
            ->reject(fn (array $row, string $store) => $store === DailyStockSnapshot::TRANSIT)
            ->filter(fn (array $row, string $store) => $scope === null || in_array($store, $scope, true))
            ->map(fn (array $row, string $store) => ['store' => $store] + $row)
            ->sortByDesc('weight_g')
            ->values();

        $stored = (float) $rows->sum('weight_g');
        $transit = $scope === null ? (float) ($current[DailyStockSnapshot::TRANSIT]['weight_g'] ?? 0) : 0.0;
        $total = $stored + $transit;
        $transitRows = $scope === null ? $this->transitRows() : [];

        return [
            'scope_label' => StoreScope::label($stores),
            'total_g' => round($total, 2),
            'in_stores_g' => round($stored, 2),
            'transit_g' => round($transit, 2),
            'transit_rows' => $transitRows,
            'transit_stuck_g' => round((float) array_sum(array_map(fn (array $r) => $r['stuck'] ? $r['weight_g'] : 0.0, $transitRows)), 2),
            'pieces' => (int) $rows->sum('pieces'),
            'rows' => $rows->map(fn (array $row) => $row + ['share' => $total > 0 ? round($row['weight_g'] / $total * 100, 1) : 0.0])->all(),
        ];
    }

    /**
     * Butiran transit: jenis, laluan, bilangan, berat dan tempoh tertua; `stuck` = lebih daripada STUCK_DAYS (kemungkinan tak ditutup di JEMiSys).
     *
     * @return array<int, array{type: string, from: string, to: string, pieces: int, weight_g: float, oldest_days: int|null, stuck: bool}>
     */
    private function transitRows(): array
    {
        $rows = Cache::remember('home:total-stock:transit:v1', now()->addMinutes(self::CACHE_MINUTES), fn () => StockSnapshotter::transit());

        return array_map(fn (array $row) => $row + ['stuck' => ($row['oldest_days'] ?? 0) > self::STUCK_DAYS], $rows);
    }
}
