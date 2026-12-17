<?php

namespace App\Support\HomeSummary;

use App\Enums\JemisysInventoryStatus;
use App\Models\DailyStockSnapshot;
use App\Models\Jemisys\InventoryPiece;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stok emas (berat, gram) daripada cermin JEMiSys - semasa, snapshot harian dan anggaran sejarah.
 *
 * Takrif sama dgn modul stok lain: stok = QtyOnHand > 0 tolak keping Transit/Loan Transit/Loan Return Transit (dikira di cawangan
 * asal dlm cermin tetapi sudah keluar fizikal; dilaporkan berasingan sbg 'TRANSIT'). Kategori bar (config dashboard.home_summary.excluded_categories)
 * dikecualikan. Berat = GoldWeight x QtyOnHand.
 *
 * Cermin tak menyimpan sejarah stok, jadi: capture() menyimpan snapshot hujung hari (dijadualkan selepas segerak cermin), dan
 * estimate() membina semula JUMLAH SYARIKAT utk hari sebelum snapshot wujud: stok hari D = keping dgn PurchDate <= D yang masih ada
 * sekarang atau dijual selepas D. Ia anggaran - transfer tiada tarikh (jadi tiada pecahan cawangan), dan pemulangan / stock-out lama
 * tak dapat dikesan.
 */
class StockSnapshotter
{
    /** @return array<int, string> kod kategori dikecualikan (huruf besar). */
    private static function excludedCategories(): array
    {
        return array_map('strtoupper', (array) config('dashboard.home_summary.excluded_categories', []));
    }

    /** @return array<int, string> */
    private static function transitStatuses(): array
    {
        return [JemisysInventoryStatus::Transit->value, JemisysInventoryStatus::LoanTransit->value, JemisysInventoryStatus::LoanReturnTransit->value];
    }

    /** @return array<int, string> */
    private static function soldStatuses(): array
    {
        return [JemisysInventoryStatus::Sold->value, JemisysInventoryStatus::SoldClosed->value];
    }

    private static function pieces(): Builder
    {
        $excluded = self::excludedCategories();
        $query = DB::table((new InventoryPiece)->getTable());

        if ($excluded !== []) {
            $query->whereRaw('UPPER(TRIM(COALESCE(CategoryCode, ""))) NOT IN ('.implode(',', array_fill(0, count($excluded), '?')).')', $excluded);
        }

        return $query;
    }

    /**
     * Stok semasa mengikut cawangan (+ 'TRANSIT'): kod => {weight_g, pieces}.
     *
     * @return array<string, array{weight_g: float, pieces: int}>
     */
    public static function current(): array
    {
        $statuses = self::transitStatuses();
        $in = implode(',', array_fill(0, count($statuses), '?'));

        $rows = self::pieces()
            ->where('QtyOnHand', '>', 0)
            ->selectRaw("CASE WHEN TRIM(Status) IN ($in) THEN ? ELSE UPPER(RTRIM(StoreCode)) END AS store, SUM(GoldWeight * QtyOnHand) AS weight_g, SUM(QtyOnHand) AS pieces", [...$statuses, DailyStockSnapshot::TRANSIT])
            ->groupBy('store')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(string) $row->store] = ['weight_g' => round((float) $row->weight_g, 2), 'pieces' => (int) $row->pieces];
        }

        return $result;
    }

    /**
     * Butiran barang dalam transit (Status 5/7/8): satu baris setiap jenis + cawangan asal + destinasi. `oldest_days` = hari sejak
     * kemas kini terakhir (LoanDate bagi pinjaman, jika tiada ModifiedDate) - anggaran tempoh dalam transit; nilai besar biasanya
     * keping yang sebenarnya tersangkut (transit tidak ditutup di JEMiSys).
     *
     * @return array<int, array{type: string, from: string, to: string, pieces: int, weight_g: float, oldest_days: int|null}>
     */
    public static function transit(): array
    {
        $statuses = self::transitStatuses();

        return self::pieces()
            ->where('QtyOnHand', '>', 0)
            ->whereRaw('TRIM(Status) IN ('.implode(',', array_fill(0, count($statuses), '?')).')', $statuses)
            ->selectRaw("TRIM(Status) AS status, UPPER(RTRIM(StoreCode)) AS from_store, UPPER(RTRIM(COALESCE(NULLIF(RTRIM(TransferToStore), ''), LoanToStore, ''))) AS to_store, SUM(QtyOnHand) AS pieces, SUM(GoldWeight * QtyOnHand) AS weight_g, MAX(DATEDIFF(NOW(), COALESCE(LoanDate, ModifiedDate))) AS oldest_days")
            ->groupByRaw("TRIM(Status), UPPER(RTRIM(StoreCode)), UPPER(RTRIM(COALESCE(NULLIF(RTRIM(TransferToStore), ''), LoanToStore, '')))")
            ->orderByDesc('weight_g')
            ->get()
            ->map(fn ($row) => [
                'type' => match ((string) $row->status) {
                    JemisysInventoryStatus::LoanTransit->value => 'loan',
                    JemisysInventoryStatus::LoanReturnTransit->value => 'loan_return',
                    default => 'transfer',
                },
                'from' => (string) $row->from_store,
                'to' => (string) $row->to_store,
                'pieces' => (int) $row->pieces,
                'weight_g' => round((float) $row->weight_g, 2),
                'oldest_days' => $row->oldest_days === null ? null : max(0, (int) $row->oldest_days),
            ])
            ->all();
    }

    /**
     * Berat emas keping yang dijual (Status 0/9) mengikut hari jualan, bagi cawangan dalam skop (null = semua).
     *
     * @param  array<int, string>|null  $stores  kod huruf besar
     * @return array<string, float> 'Y-m-d' => gram
     */
    public static function soldByDay(Carbon $from, Carbon $to, ?array $stores = null): array
    {
        $sold = self::soldStatuses();

        $query = self::pieces()
            ->whereRaw('TRIM(Status) IN ('.implode(',', array_fill(0, count($sold), '?')).')', $sold)
            ->whereBetween('SalesDate', [$from->copy()->startOfDay()->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()]);

        if ($stores !== null) {
            $query->whereIn(DB::raw('UPPER(RTRIM(StoreCode))'), $stores);
        }

        return $query->selectRaw('DATE(SalesDate) AS day, SUM(GoldWeight) AS g')->groupByRaw('DATE(SalesDate)')->pluck('g', 'day')
            ->map(fn ($g) => round((float) $g, 2))->all();
    }

    /**
     * Berat emas yang MASUK stok mengikut hari ("stock in"). Skop null (semua cawangan) = barang baharu masuk syarikat: tarikh pembelian
     * (PurchDate) - transfer antara cawangan tak dikira kerana hanya memindahkan stok dalam syarikat. Skop cawangan = semua penerimaan di
     * cawangan itu: tarikh diterima (ReceivedDate, jika tiada PurchDate) termasuk transfer masuk. Keping yang sudah dijual masih ada dlm
     * cermin, jadi sejarah lengkap (kecuali keping yang dipadam / dipindah cawangan sebelum dijual).
     *
     * @param  array<int, string>|null  $stores  kod huruf besar; null = semua cawangan
     * @return array<string, float> 'Y-m-d' => gram
     */
    public static function stockInByDay(Carbon $from, Carbon $to, ?array $stores = null): array
    {
        return array_map(fn (array $row) => $row['total'], self::stockInByDayAndType($from, $to, $stores));
    }

    /**
     * Seperti stockInByDay() tetapi dipecah mengikut jenis:
     *  - supplier: dibeli daripada supplier (VendorCode sebenar);
     *  - other: bukan daripada supplier (VendorCode kosong / '.') - cth. keping masuk semula, buyback atau kemasukan manual;
     *  - transfer: (skop cawangan sahaja) diterima di cawangan SELEPAS hari ia dibeli = dipindah masuk daripada cawangan lain / HQ.
     *
     * @param  array<int, string>|null  $stores
     * @return array<string, array{total: float, supplier: float, other: float, transfer: float}>
     */
    public static function stockInByDayAndType(Carbon $from, Carbon $to, ?array $stores = null): array
    {
        $date = $stores === null ? 'PurchDate' : 'COALESCE(ReceivedDate, PurchDate)';
        $other = "TRIM(COALESCE(VendorCode, '')) IN ('', '.')";
        $transfer = $stores === null ? '0' : "(NOT ($other) AND ReceivedDate IS NOT NULL AND PurchDate IS NOT NULL AND DATE(ReceivedDate) > DATE(PurchDate))";

        $query = self::pieces()
            ->whereRaw("$date IS NOT NULL")
            ->whereRaw("$date BETWEEN ? AND ?", [$from->copy()->startOfDay()->toDateTimeString(), $to->copy()->endOfDay()->toDateTimeString()]);

        if ($stores !== null) {
            $query->whereIn(DB::raw('UPPER(RTRIM(StoreCode))'), $stores);
        }

        return $query
            ->selectRaw("DATE($date) AS day, SUM(GoldWeight) AS total, SUM(CASE WHEN $other THEN GoldWeight ELSE 0 END) AS other, SUM(CASE WHEN $transfer THEN GoldWeight ELSE 0 END) AS transfer")
            ->groupByRaw("DATE($date)")
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->day => [
                'total' => round((float) $row->total, 2),
                'supplier' => round((float) $row->total - (float) $row->other - (float) $row->transfer, 2),
                'other' => round((float) $row->other, 2),
                'transfer' => round((float) $row->transfer, 2),
            ]])
            ->all();
    }

    /** Simpan snapshot stok SEMASA bagi tarikh `$date` (menggantikan snapshot sebenar hari itu; anggaran 'ALL' hari itu dipadam). */
    public static function capture(Carbon $date): int
    {
        $day = $date->toDateString();
        $rows = self::current();

        DB::transaction(function () use ($day, $rows): void {
            DailyStockSnapshot::query()->whereDate('snapshot_date', $day)->delete();

            foreach ($rows as $store => $row) {
                DailyStockSnapshot::query()->create(['snapshot_date' => $day, 'store_code' => $store, 'weight_g' => $row['weight_g'], 'pieces' => $row['pieces'], 'is_estimate' => false]);
            }
        });

        return count($rows);
    }

    /**
     * Anggaran stok JUMLAH SYARIKAT hujung hari bagi setiap hari dalam julat (termasuk barang transit).
     *
     * @return array<string, float> 'Y-m-d' => gram
     */
    public static function estimate(Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        $sold = self::soldStatuses();
        $soldIn = implode(',', array_fill(0, count($sold), '?'));

        // Keping yang layak: masih ada sekarang (QtyOnHand > 0) atau sudah dijual (Status 0/9 + SalesDate).
        $eligible = fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('QtyOnHand', '>', 0)->orWhere(fn (Builder $s) => $s->whereRaw("TRIM(Status) IN ($soldIn)", $sold)->whereNotNull('SalesDate')));

        $base = (float) $eligible(self::pieces())
            ->whereNotNull('PurchDate')->where('PurchDate', '<', $from->toDateString())
            ->where(fn (Builder $w) => $w->where('QtyOnHand', '>', 0)->orWhere('SalesDate', '>=', $from->toDateString()))
            ->sum('GoldWeight');

        $purchases = $eligible(self::pieces())
            ->whereNotNull('PurchDate')->whereBetween('PurchDate', [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(PurchDate) AS day, SUM(GoldWeight) AS g')->groupByRaw('DATE(PurchDate)')->pluck('g', 'day');

        $sales = self::pieces()
            ->whereRaw("TRIM(Status) IN ($soldIn)", $sold)->where('QtyOnHand', '<=', 0)
            ->whereBetween('SalesDate', [$from->toDateString(), $to->copy()->endOfDay()->toDateTimeString()])
            ->selectRaw('DATE(SalesDate) AS day, SUM(GoldWeight) AS g')->groupByRaw('DATE(SalesDate)')->pluck('g', 'day');

        $result = [];
        $running = $base;

        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $key = $day->toDateString();
            $running += (float) ($purchases[$key] ?? 0) - (float) ($sales[$key] ?? 0);
            $result[$key] = round($running, 2);
        }

        return $result;
    }

    /**
     * Anggaran stok SETIAP CAWANGAN hujung hari (tanpa barang transit, sama spt snapshot sebenar). Keping dikaitkan dgn cawangannya
     * SEKARANG sejak tarikh ia diterima di situ (ReceivedDate, jika tiada PurchDate). Kelemahan: keping yang pernah di sesebuah cawangan
     * tetapi sudah dipindah keluar tidak dikira pada hari lalu, jadi stok lalu cawangan yang banyak memindah keluar (cth. HQ) terlalu rendah.
     *
     * @return array<string, array<string, float>> cawangan => ('Y-m-d' => gram)
     */
    public static function estimateByStore(Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        $sold = self::soldStatuses();
        $soldIn = implode(',', array_fill(0, count($sold), '?'));
        $transit = self::transitStatuses();
        $transitIn = implode(',', array_fill(0, count($transit), '?'));
        $store = 'UPPER(RTRIM(StoreCode))';
        $received = 'COALESCE(ReceivedDate, PurchDate)';
        $start = "CASE WHEN SalesDate IS NOT NULL AND SalesDate < $received THEN SalesDate ELSE $received END";
        $end = $to->copy()->endOfDay()->toDateTimeString();

        $eligible = fn () => self::pieces()
            ->whereRaw("TRIM(Status) NOT IN ($transitIn)", $transit)
            ->whereRaw("$received IS NOT NULL")
            ->where(fn (Builder $w) => $w->where('QtyOnHand', '>', 0)->orWhere(fn (Builder $s) => $s->whereRaw("TRIM(Status) IN ($soldIn)", $sold)->whereNotNull('SalesDate')));

        $base = $eligible()
            ->whereRaw("$start < ?", [$from->toDateString()])
            ->where(fn (Builder $w) => $w->where('QtyOnHand', '>', 0)->orWhere('SalesDate', '>=', $from->toDateString()))
            ->selectRaw("$store AS store, SUM(GoldWeight) AS g")->groupByRaw($store)->pluck('g', 'store');

        $starts = $eligible()
            ->whereRaw("$start >= ?", [$from->toDateString()])->whereRaw("$start <= ?", [$end])
            ->selectRaw("$store AS store, DATE($start) AS day, SUM(GoldWeight) AS g")->groupByRaw("$store, DATE($start)")->get();

        $sales = self::pieces()
            ->whereRaw("TRIM(Status) IN ($soldIn)", $sold)->where('QtyOnHand', '<=', 0)
            ->whereBetween('SalesDate', [$from->toDateString(), $end])
            ->selectRaw("$store AS store, DATE(SalesDate) AS day, SUM(GoldWeight) AS g")->groupByRaw("$store, DATE(SalesDate)")->get();

        $delta = [];

        foreach ($starts as $row) {
            $delta[(string) $row->store][(string) $row->day] = ($delta[(string) $row->store][(string) $row->day] ?? 0.0) + (float) $row->g;
        }

        foreach ($sales as $row) {
            $delta[(string) $row->store][(string) $row->day] = ($delta[(string) $row->store][(string) $row->day] ?? 0.0) - (float) $row->g;
        }

        $result = [];

        foreach (array_unique([...array_keys($delta), ...$base->keys()->all()]) as $code) {
            $running = (float) ($base[$code] ?? 0);

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $running += $delta[$code][$day->toDateString()] ?? 0.0;
                $result[(string) $code][$day->toDateString()] = round($running, 2);
            }
        }

        return $result;
    }

    /**
     * Simpan anggaran bagi hari dalam julat yang belum ada snapshot sebenar: jumlah syarikat ('ALL') dan setiap cawangan.
     *
     * @return int bilangan hari yang ditulis (jumlah syarikat)
     */
    public static function backfill(Carbon $from, Carbon $to): int
    {
        $real = DailyStockSnapshot::query()->where('is_estimate', false)->whereBetween('snapshot_date', [$from->toDateString(), $to->toDateString()])
            ->pluck('snapshot_date')->map(fn ($d) => $d->toDateString())->unique()->all();

        $written = 0;

        foreach (self::estimate($from, $to) as $day => $grams) {
            if (in_array($day, $real, true)) {
                continue;
            }

            DailyStockSnapshot::query()->updateOrCreate(
                ['snapshot_date' => $day, 'store_code' => DailyStockSnapshot::COMPANY],
                ['weight_g' => $grams, 'pieces' => 0, 'is_estimate' => true],
            );
            $written++;
        }

        foreach (self::estimateByStore($from, $to) as $store => $days) {
            foreach ($days as $day => $grams) {
                if (! in_array($day, $real, true)) {
                    DailyStockSnapshot::query()->updateOrCreate(
                        ['snapshot_date' => $day, 'store_code' => $store],
                        ['weight_g' => $grams, 'pieces' => 0, 'is_estimate' => true],
                    );
                }
            }
        }

        return $written;
    }
}
