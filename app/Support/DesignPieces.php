<?php

namespace App\Support;

use App\Enums\JemisysInventoryStatus;
use App\Models\BranchDemandRequestLine;
use App\Models\Jemisys\InventoryPiece;
use Illuminate\Database\Eloquent\Builder;

/**
 * Data piece sebuah design untuk sheet Request / Order / Transfer di /home (cermin JEMiSys):
 *  - freeAt()      = piece BEBAS di cawangan (boleh diberi / diminta): ada stok, bukan transit / loan transit, tidak Reserve / Booked / Loan,
 *                    dikumpul ikut saiz + berat tepat (2 tempat perpuluhan).
 *  - soldSizes()   = saiz di sebuah cawangan beserta stok dan jualan 3 bulan (saiz yang habis tetapi masih laku = calon Order dan "padan" Request).
 *  - activeSizes() = saiz yang sudah ada baris permintaan aktif bagi design + cawangan itu (supaya tidak dipilih dua kali).
 */
class DesignPieces
{
    /** Kunci padanan berat: nombor 2 tempat perpuluhan ("" jika tiada). */
    public static function weightKey(mixed $weight): string
    {
        return is_numeric($weight) ? number_format((float) $weight, 2, '.', '') : '';
    }

    /**
     * @param  array<int, string>  $stores
     * @return array<string, list<array{size: string, weight: string, stock: int}>> kod cawangan => piece bebas (saiz menaik, kemudian berat)
     */
    public static function freeAt(string $code, array $stores): array
    {
        $stores = array_values(array_unique(array_map(fn (string $s) => strtoupper(trim($s)), $stores)));

        if ($stores === []) {
            return [];
        }

        $rows = self::base($code)
            ->whereIn('Status', [JemisysInventoryStatus::Available->value])
            ->where('Reserve', 0)->where('Booked', 0)->where('Loan', 0)
            ->whereRaw('UPPER(RTRIM(StoreCode)) IN ('.implode(',', array_fill(0, count($stores), '?')).')', $stores)
            ->selectRaw('UPPER(RTRIM(StoreCode)) AS store, JewelSize AS raw_size, GoldWeight AS weight, SUM(QtyOnHand) AS qty')
            ->groupByRaw('UPPER(RTRIM(StoreCode)), JewelSize, GoldWeight')
            ->toBase()
            ->get();

        $out = array_fill_keys($stores, []);

        foreach ($rows->groupBy('store') as $store => $storeRows) {
            $out[(string) $store] = $storeRows
                ->groupBy(fn ($r) => RestockAnalysisCalculator::sizeLabel($r->raw_size).'|'.self::weightKey($r->weight))
                ->map(fn ($group) => [
                    'size' => RestockAnalysisCalculator::sizeLabel($group->first()->raw_size),
                    'weight' => self::weightKey($group->first()->weight),
                    'stock' => (int) $group->sum('qty'),
                ])
                ->filter(fn (array $p) => $p['stock'] > 0)
                ->sortBy([
                    fn (array $a, array $b) => (is_numeric($a['size']) ? (float) $a['size'] : INF) <=> (is_numeric($b['size']) ? (float) $b['size'] : INF),
                    ['weight', 'asc'],
                ])
                ->values()
                ->all();
        }

        return $out;
    }

    /**
     * Piece yang diminta tetapi TIDAK (lagi) bebas di cawangan itu, sebagai teks ("15 (2.54g)").
     *
     * @param  list<array{size: string, weight: string|null, qty: int}>  $wanted
     * @return list<string>
     */
    public static function unavailable(string $code, string $store, array $wanted): array
    {
        $free = collect(self::freeAt($code, [$store])[strtoupper(trim($store))] ?? [])
            ->mapWithKeys(fn (array $p) => [mb_strtolower($p['size']).'|'.$p['weight'] => $p['stock']]);

        $missing = [];
        $need = [];

        foreach ($wanted as $piece) {
            $key = mb_strtolower(RestockAnalysisCalculator::sizeLabel($piece['size'])).'|'.self::weightKey($piece['weight']);
            $need[$key] = ($need[$key] ?? 0) + $piece['qty'];
        }

        foreach ($need as $key => $qty) {
            if (($free[$key] ?? 0) < $qty) {
                [$size, $weight] = explode('|', $key, 2);
                $missing[] = $size.($weight !== '' ? " ({$weight}g)" : '');
            }
        }

        return $missing;
    }

    /**
     * @return list<array{size: string, stock: int, sold_3m: int}> saiz di cawangan itu yang ada stok ATAU ada jualan 3 bulan
     */
    public static function soldSizes(string $code, string $store): array
    {
        return self::base($code, false)
            ->whereRaw('UPPER(RTRIM(StoreCode)) = ?', [strtoupper(trim($store))])
            ->selectRaw('JewelSize AS raw_size, SUM(QtyOnHand) AS stock, SUM(CASE WHEN SalesDate >= ? THEN 1 ELSE 0 END) AS sold_3m', [now()->subMonths(RestockAnalysisCalculator::TREND_MONTHS)])
            ->groupBy('JewelSize')
            ->toBase()
            ->get()
            ->groupBy(fn ($r) => RestockAnalysisCalculator::sizeLabel($r->raw_size))
            ->map(fn ($group, $size) => ['size' => (string) $size, 'stock' => (int) $group->sum('stock'), 'sold_3m' => (int) $group->sum('sold_3m')])
            ->filter(fn (array $r) => $r['size'] !== '(tiada)' && ($r['stock'] > 0 || $r['sold_3m'] > 0))
            ->sortBy(fn (array $r) => is_numeric($r['size']) ? (float) $r['size'] : INF)
            ->values()
            ->all();
    }

    /** @return list<string> saiz (huruf kecil) yang sudah ada baris permintaan aktif bagi design + cawangan itu */
    public static function activeSizes(string $code, string $store): array
    {
        return BranchDemandRequestLine::query()
            ->where('internal_code', $code)
            ->where('line_status', '!=', BranchDemandRequestLine::STATUS_REJECTED)
            ->whereNotIn('fulfillment_status', BranchDemandRequestLine::FULFILLMENT_TERMINAL)
            ->whereHas('request', fn ($query) => $query->whereRaw('TRIM(store_code) = ?', [trim($store)]))
            ->pluck('size')
            ->filter()
            ->map(fn ($s) => mb_strtolower(RestockAnalysisCalculator::sizeLabel($s)))
            ->unique()
            ->values()
            ->all();
    }

    /** @return Builder<InventoryPiece> */
    private static function base(string $code, bool $withStockOnly = true): Builder
    {
        $query = InventoryPiece::query()->realVendor()->whereIn('InternalCode', [$code, $code.' ']);

        return $withStockOnly ? $query->where('QtyOnHand', '>', 0) : $query;
    }
}
