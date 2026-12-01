<?php

namespace App\Console\Commands;

use App\Jobs\SyncJemisysMirrors;
use App\Models\InventoryMirror;
use App\Models\Jemisys\Category;
use App\Models\Jemisys\Store;
use App\Models\Jemisys\Vendor;
use App\Support\RestockSnapshotMaterializer;
use App\Support\StockoutReorderMaterializer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Segerak JEMiSys separa: TblCategory/TblVendor/TblStore disegerak PENUH seperti biasa (truncate + insert), tetapi
 * TblInventory hanya untuk SATU tahun. Berguna bila segerak penuh (~500K baris, 30-55 minit) terlalu berat/gagal.
 *
 * "Tahun" ditentukan oleh lajur tarikh piece - lalai PurchDate (tarikh stok masuk, sentiasa ada), boleh ditukar
 * dgn --column. Lalai: baris tahun lain dalam cermin TIDAK disentuh; baris tahun itu dipadam & disegerak semula.
 * Dgn --truncate: SELURUH cermin TblInventory dikosongkan dulu (selepas sumber disahkan ada data), jadi cermin
 * hanya tinggal tahun itu. Segerak per-StoreCode (sama pendekatan SyncJemisysMirrors: batch per store, retry(3) dgn sambungan segar, semakan
 * kewarasan >2% pincang -> GAGAL SECARA JELAS). Member TIDAK disegerak.
 *
 * Had: piece yg tarikhnya dipindah ke tahun lain di sumber akan wujud di tahun lama dlm cermin sehingga tahun
 * lama itu disegerak juga.
 *
 * Tiada fail sedia ada diubah - logik dibuat sendiri di sini (kaedah SyncJemisysMirrors semuanya private).
 */
#[Signature('app:sync-jemisys-year {year : Tahun TblInventory yang mahu disegerak, cth. 2025} {--column=PurchDate : Lajur tarikh penentu tahun (PurchDate, SalesDate, ReceivedDate, CreatedDate)} {--truncate : Kosongkan SELURUH cermin TblInventory dulu - cermin hanya tinggal tahun ini} {--skip-refresh : Langkau bina semula StockoutReorder/snapshot restock & flush+warm cache}')]
#[Description('Segerak Category/Vendor/Store penuh + TblInventory untuk satu tahun sahaja (cermin tahun lain tak disentuh).')]
class SyncJemisysYear extends Command
{
    /** Lajur tarikh yang dibenarkan sbg penentu tahun. */
    public const YEAR_COLUMNS = ['PurchDate', 'SalesDate', 'ReceivedDate', 'CreatedDate'];

    /** Ambang pincang (%) yg dianggap bacaan separa - sama dgn SyncJemisysMirrors. */
    private const MAX_SHORT_RATIO = 0.98;

    public function handle(): int
    {
        $year = (int) $this->argument('year');
        $column = (string) $this->option('column');

        if ($year < 2000 || $year > (int) now()->year + 1) {
            $this->error('Tahun tidak sah: '.$this->argument('year').' (dibenarkan 2000 hingga '.((int) now()->year + 1).').');

            return self::FAILURE;
        }

        if (! in_array($column, self::YEAR_COLUMNS, true)) {
            $this->error("Lajur '{$column}' tidak dibenarkan. Pilih: ".implode(', ', self::YEAR_COLUMNS).'.');

            return self::FAILURE;
        }

        if (Cache::has(SyncJemisysMirrors::CACHE_KEY_SYNCING)) {
            // Nilai flag JANGAN dicetak: job lain menyimpannya sbg objek Carbon & config/cache.php `serializable_classes` = false,
            // jadi ia dibaca semula sbg __PHP_Incomplete_Class (tak boleh jadi string -> Error, bukan mesej ini).
            $this->error('Segerak JEMiSys lain sedang berjalan, atau flag ketinggalan drpd larian yg terbunuh (flag luput sendiri 1 jam selepas job bermula). Cuba semula kemudian.');

            return self::FAILURE;
        }

        $range = [
            'column' => $column,
            'from' => CarbonImmutable::create($year, 1, 1, 0, 0, 0),
            'to' => CarbonImmutable::create($year + 1, 1, 1, 0, 0, 0),
        ];

        // Nilai cache = masa mula sbg STRING (bukan Carbon) - `serializable_classes` = false menjadikan Carbon dibaca semula
        // sbg __PHP_Incomplete_Class; SystemHealthSection (Carbon::parse) boleh baca string terus. Kad "Kesihatan Sistem" di
        // /home papar "Sedang berjalan" & scheduler 08:40 nampak flag ni.
        Cache::put(SyncJemisysMirrors::CACHE_KEY_SYNCING, now()->toIso8601String(), now()->addHours(3));

        $start = microtime(true);

        try {
            // Bacaan sahaja DULU - kalau sumber tiada baris langsung utk tahun ni (atau bacaan kosong senyap), berhenti
            // sebelum menyentuh sebarang jadual cermin.
            $storeCounts = $this->getSourceStoreCounts($range);

            if ($storeCounts->isEmpty()) {
                $this->error("Tiada baris TblInventory di sumber untuk {$column} tahun {$year}. Tiada apa disegerak (cermin tidak disentuh).");

                return self::FAILURE;
            }

            $this->syncSmallTable('TblCategory', (new Category)->getTable());
            $this->syncSmallTable('TblVendor', (new Vendor)->getTable());
            $this->syncSmallTable('TblStore', (new Store)->getTable());

            $this->info("TblInventory {$column} tahun {$year}: {$storeCounts->sum()} baris di sumber, {$storeCounts->count()} cawangan.");

            // Tangkap nickname/imej SEBELUM truncate. Truncate kena di luar transaction (implicit commit dlm MySQL) dan
            // hanya selepas bacaan sumber & Category/Vendor/Store berjaya - kalau gagal di atas, cermin kekal utuh.
            $ctx = $this->prepareContext($range);

            if ($this->option('truncate')) {
                InventoryMirror::truncate();
                $this->warn('Cermin TblInventory dikosongkan - hanya tahun '.$year.' akan ada selepas ini.');
            }

            $total = 0;

            foreach ($storeCounts as $storeCode => $expectedCount) {
                $total += $this->syncStoreWithRetry((string) $storeCode, $ctx, $range, $expectedCount);
            }

            if (! $this->option('skip-refresh')) {
                $this->refreshDerivedData();
            }

            $seconds = round(microtime(true) - $start, 1);
            Log::info("SyncJemisysYear: selesai - {$total} baris TblInventory ({$column} tahun {$year}) + Category/Vendor/Store ({$seconds}s).");
            $this->info("Selesai ({$seconds}s): {$total} baris TblInventory tahun {$year} disegerak.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::error('SyncJemisysYear gagal: '.$e->getMessage());
            $this->error('Gagal: '.$e->getMessage());

            return self::FAILURE;
        } finally {
            Cache::forget(SyncJemisysMirrors::CACHE_KEY_SYNCING);
        }
    }

    /** Jadual kecil (<250 baris) - truncate + satu insert terus. */
    private function syncSmallTable(string $sourceTable, string $localTable): void
    {
        $rows = DB::connection('jemisys')->table($sourceTable)->get()
            ->map(fn ($row) => (array) $row + ['synced_at' => now()])
            ->all();

        DB::table($localTable)->truncate();

        if ($rows !== []) {
            DB::table($localTable)->insert($rows);
        }

        $this->line("{$sourceTable} -> {$localTable} (".count($rows).' baris).');
    }

    /**
     * Kiraan baris per-StoreCode (RAW) di sumber utk tahun ini - jadi kiraan jangkaan semakan kewarasan setiap store.
     *
     * @param  array{column: string, from: CarbonImmutable, to: CarbonImmutable}  $range
     * @return Collection<string, int>
     */
    private function getSourceStoreCounts(array $range): Collection
    {
        return retry(3, function () use ($range) {
            DB::connection('jemisys')->reconnect();

            return DB::connection('jemisys')->table('TblInventory')
                ->where($range['column'], '>=', $range['from'])
                ->where($range['column'], '<', $range['to'])
                ->selectRaw('StoreCode, COUNT(*) as c')
                ->groupBy('StoreCode')
                ->get()
                ->pluck('c', 'StoreCode')
                ->map(fn ($c) => (int) $c);
        }, 5000);
    }

    /**
     * nickname/image_url dll BUKAN drpd TblInventory (diisi SyncMerchantNicknamesAndImages) - tangkap utk baris tahun ini
     * sblm dipadam, supaya tak hilang bila baris disegerak semula. Bacaan DB tempatan sahaja.
     *
     * @param  array{column: string, from: CarbonImmutable, to: CarbonImmutable}  $range
     * @return array{chunkSize: int, rowsPerTransaction: int, knownMerchantData: array<string, array<string, mixed>>}
     */
    private function prepareContext(array $range): array
    {
        $columnCount = count(Schema::getColumnListing('jemisys_inventory_mirror'));
        $maxParams = DB::connection()->getDriverName() === 'sqlite' ? 900 : 20000;

        $knownMerchantData = InventoryMirror::query()
            ->whereNotNull('merchant_synced_at')
            ->where($range['column'], '>=', $range['from'])
            ->where($range['column'], '<', $range['to'])
            ->select(['InternalCode', 'nickname', 'image_url', 'merchant_synced_at', 'nickname_source', 'image_source'])
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [trim((string) $row->InternalCode) => [
                'nickname' => $row->nickname,
                'image_url' => $row->image_url,
                'merchant_synced_at' => $row->merchant_synced_at,
                'nickname_source' => $row->nickname_source,
                'image_source' => $row->image_source,
            ]])
            ->all();

        return [
            'chunkSize' => max(1, intdiv($maxParams, $columnCount)),
            'rowsPerTransaction' => 5000,
            'knownMerchantData' => $knownMerchantData,
        ];
    }

    /**
     * @param  array{chunkSize: int, rowsPerTransaction: int, knownMerchantData: array<string, array<string, mixed>>}  $ctx
     * @param  array{column: string, from: CarbonImmutable, to: CarbonImmutable}  $range
     */
    private function syncStoreWithRetry(string $storeCode, array $ctx, array $range, int $expectedCount): int
    {
        return retry(3, function (int $attempt) use ($storeCode, $ctx, $range, $expectedCount) {
            if ($attempt > 1) {
                $this->warn("Cubaan #{$attempt} utk {$storeCode} (cuba semula dgn sambungan segar)...");
            }

            return $this->syncStore($storeCode, $ctx, $range, $expectedCount);
        }, 5000);
    }

    /**
     * Padam baris store + tahun ini DULU (no-op percubaan pertama jika kosong, WAJIB utk retry supaya tak berganda),
     * kemudian baca semula dari sumber & commit berkala. Semakan kewarasan lepas commit - kurang >2% -> throw.
     *
     * @param  array{chunkSize: int, rowsPerTransaction: int, knownMerchantData: array<string, array<string, mixed>>}  $ctx
     * @param  array{column: string, from: CarbonImmutable, to: CarbonImmutable}  $range
     */
    private function syncStore(string $storeCode, array $ctx, array $range, int $expectedCount): int
    {
        InventoryMirror::query()
            ->whereRaw('LOWER(TRIM(StoreCode)) = ?', [mb_strtolower(trim($storeCode))])
            ->where($range['column'], '>=', $range['from'])
            ->where($range['column'], '<', $range['to'])
            ->delete();

        DB::connection('jemisys')->reconnect();

        $storeTotal = 0;
        $rowsSinceCommit = 0;

        DB::beginTransaction();

        try {
            $buffer = [];

            DB::connection('jemisys')
                ->table('TblInventory')
                ->where('StoreCode', $storeCode)
                ->where($range['column'], '>=', $range['from'])
                ->where($range['column'], '<', $range['to'])
                ->cursor()
                ->each(function ($row) use (&$buffer, &$storeTotal, &$rowsSinceCommit, $ctx) {
                    $merchantData = $ctx['knownMerchantData'][trim((string) $row->InternalCode)] ?? [
                        'nickname' => null,
                        'image_url' => null,
                        'merchant_synced_at' => null,
                        'nickname_source' => null,
                        'image_source' => null,
                    ];

                    $buffer[] = (array) $row + ['synced_at' => now()] + $merchantData;

                    if (count($buffer) >= $ctx['chunkSize']) {
                        InventoryMirror::insert($buffer);
                        $storeTotal += count($buffer);
                        $rowsSinceCommit += count($buffer);
                        $buffer = [];

                        if ($rowsSinceCommit >= $ctx['rowsPerTransaction']) {
                            DB::commit();
                            DB::beginTransaction();
                            $rowsSinceCommit = 0;
                        }
                    }
                });

            if ($buffer !== []) {
                InventoryMirror::insert($buffer);
                $storeTotal += count($buffer);
            }

            DB::commit();

            $this->line("  {$storeCode}: {$storeTotal}/{$expectedCount} baris.");

            if ($expectedCount > 0 && $storeTotal < $expectedCount * self::MAX_SHORT_RATIO) {
                $shortPercent = round((($expectedCount - $storeTotal) / $expectedCount) * 100, 1);

                throw new RuntimeException("Cawangan {$storeCode} nampak x lengkap - jangka {$expectedCount} baris, dapat {$storeTotal} sahaja ({$shortPercent}% pincang). Kemungkinan sambungan Tailscale/VPN terputus tengah proses.");
            }
        } catch (Throwable $e) {
            try {
                if (DB::transactionLevel() > 0) {
                    DB::rollBack();
                }
            } catch (Throwable) {
                // Telan sengaja supaya ralat ASAL yg sampai ke pengguna, bukan ralat rollback sekunder.
            }

            throw $e;
        }

        return $storeTotal;
    }

    /**
     * Sama seperti hujung SyncJemisysMirrors::handle(): halaman membaca jadual terbina & cache rememberForever, jadi
     * tanpa ini data baharu tak nampak. Snapshot restock yg gagal tak menggagalkan segerak.
     */
    private function refreshDerivedData(): void
    {
        $this->line('Bina semula StockoutReorder, snapshot restock & panaskan cache...');

        StockoutReorderMaterializer::materialize();

        try {
            RestockSnapshotMaterializer::materialize();
        } catch (Throwable $e) {
            Log::error('SyncJemisysYear: ringkasan restock gagal dibina - '.$e->getMessage());
            $this->warn('Ringkasan restock gagal dibina: '.$e->getMessage());
        }

        Cache::flush();
        Artisan::call('app:warm-dashboard-cache');
        Artisan::call('app:warm-jemisys-diagnostics');
    }
}
