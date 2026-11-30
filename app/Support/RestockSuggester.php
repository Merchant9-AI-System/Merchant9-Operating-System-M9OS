<?php

namespace App\Support;

use App\Enums\JemisysInventoryStatus;
use App\Models\Jemisys\InventoryPiece;
use App\Models\RestockSnapshot;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cadangan tindakan untuk SEBARIS snapshot (design x cawangan): transfer keluar, minta transfer, order, semak atau menunggu transit.
 * Peraturan SAMA dengan panel Restock Analysis (resources/js/components/restock/DetailPanel.vue - `suggestion`, `sourceStores`,
 * `needyStores`): penderma = cawangan lain dengan stok boleh diambil >= MIN_SOURCE_STOCK (stok tolak piece yang sedang dihantar keluar);
 * cawangan Sold Out boleh juga meminta daripada Perlu Restock (dibiarkan 1 piece); HQ & Security tidak terlibat; transit masuk yang sudah
 * menampung kekurangan = menunggu. Dikira berkelompok (satu pertanyaan snapshot + satu pertanyaan transit untuk semua baris) supaya sesuai
 * untuk senarai pada /home.
 *
 * Setiap cadangan: kind, shortfall, incoming, available, surplus, also_order, options (siap utk TransferPopover: store_code, label, title,
 * max, suggested). Baris tanpa tindakan bermakna = null (tidak dipulangkan).
 */
class RestockSuggester
{
    /** Stok minimum (boleh diambil) sebuah cawangan utk dijadikan sumber - 1 piece biasanya stok paparan. */
    public const MIN_SOURCE_STOCK = 2;

    /** Jualan 3 bulan di bawah paras ini = perlahan: semak dahulu sebelum order. */
    public const SLOW_SALES_3M = 3;

    /** Bukan cawangan jualan: tiada tindakan & bukan sumber/penerima. */
    public const NON_BRANCH_STORES = ['HQ', 'SECURITY'];

    public const KIND_GIVE = 'give';

    public const KIND_TRANSFER = 'transfer';

    public const KIND_ORDER = 'order';

    public const KIND_CHECK = 'check';

    public const KIND_WAITING = 'waiting';

    /**
     * Baris snapshot yang MUNGKIN ada cadangan tindakan: Sold Out / Perlu Restock, dan Overstock hanya jika ada cawangan (bukan HQ / Security)
     * lain bagi design itu yang kekurangan. Dipakai StockActionFeed (senarai /home) dan RestockSnapshotMaterializer (jenis tersimpan).
     *
     * @return Builder<RestockSnapshot>
     */
    public static function actionableQuery(): Builder
    {
        $needy = [RestockAnalysisCalculator::VERDICT_SOLD_OUT, RestockAnalysisCalculator::VERDICT_RESTOCK];

        return RestockSnapshot::query()->where(function ($q) use ($needy) {
            $q->whereIn('verdict', $needy)->orWhere(function ($q) use ($needy) {
                $q->where('verdict', RestockAnalysisCalculator::VERDICT_OVERSTOCK)->whereExists(function ($sub) use ($needy) {
                    $sub->select(DB::raw(1))
                        ->from('restock_snapshots as n')
                        ->whereColumn('n.internal_code', 'restock_snapshots.internal_code')
                        ->whereColumn('n.store_code', '<>', 'restock_snapshots.store_code')
                        ->whereIn('n.verdict', $needy)
                        ->where('n.gap', '>', 0)
                        ->whereNotIn(DB::raw('UPPER(TRIM(n.store_code))'), self::NON_BRANCH_STORES);
                });
            });
        });
    }

    public static function normalize(?string $store): string
    {
        return strtoupper(trim((string) $store));
    }

    public static function isBranch(?string $store): bool
    {
        $code = self::normalize($store);

        return $code !== '' && ! in_array($code, self::NON_BRANCH_STORES, true);
    }

    /**
     * @param  Collection<int, RestockSnapshot>  $rows
     * @return array<string, array<string, mixed>> kunci "KOD|CAWANGAN" (huruf besar) => cadangan
     */
    public function suggest(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $codes = $rows->map(fn (RestockSnapshot $r) => trim((string) $r->internal_code))->unique()->values()->all();
        $snapshots = RestockSnapshot::query()->whereIn('internal_code', $codes)->get()->groupBy(fn (RestockSnapshot $r) => trim((string) $r->internal_code));
        $flows = $this->flows($codes);
        $result = [];

        foreach ($rows as $row) {
            $code = trim((string) $row->internal_code);
            $suggestion = $this->forRow($row, $snapshots->get($code, collect()), $flows[$code] ?? ['out' => [], 'incoming' => []]);

            if ($suggestion !== null) {
                $result[self::key($code, $row->store_code)] = $suggestion;
            }
        }

        return $result;
    }

    public static function key(string $code, ?string $store): string
    {
        return strtoupper(trim($code)).'|'.self::normalize($store);
    }

    /**
     * @param  Collection<int, RestockSnapshot>  $storeRows  semua cawangan bagi design yang sama
     * @param  array{out: array<string, int>, incoming: array<string, array{qty: int, from: list<string>}>}  $flow
     * @return array<string, mixed>|null
     */
    private function forRow(RestockSnapshot $row, Collection $storeRows, array $flow): ?array
    {
        $store = self::normalize($row->store_code);

        if (! self::isBranch($store)) {
            return null;
        }

        $others = $storeRows->filter(fn (RestockSnapshot $s) => self::isBranch($s->store_code) && self::normalize($s->store_code) !== $store);
        $outgoing = fn (string $s): int => (int) ($flow['out'][$s] ?? 0);

        if ($row->verdict === RestockAnalysisCalculator::VERDICT_OVERSTOCK) {
            $needy = $others
                ->filter(fn (RestockSnapshot $s) => in_array($s->verdict, [RestockAnalysisCalculator::VERDICT_SOLD_OUT, RestockAnalysisCalculator::VERDICT_RESTOCK], true) && $s->gap > 0)
                ->sortByDesc('gap')
                ->values();

            if ($needy->isEmpty()) {
                return null;
            }

            $available = max(0, $row->stock - $outgoing($store));
            $surplus = max(0, $row->stock - $row->target_stock);

            return [
                'kind' => self::KIND_GIVE,
                'shortfall' => 0,
                'incoming' => 0,
                'available' => $available,
                'surplus' => $surplus,
                'also_order' => false,
                'options' => $needy->map(fn (RestockSnapshot $s) => [
                    'store_code' => trim((string) $s->store_code),
                    'label' => 'kurang '.$s->gap,
                    'title' => "{$s->verdict} - disyorkan {$s->target_stock}, stok {$s->stock}",
                    'max' => $available,
                    'suggested' => min($s->gap, $surplus > 0 ? $surplus : $available),
                ])->all(),
            ];
        }

        if (! in_array($row->verdict, [RestockAnalysisCalculator::VERDICT_SOLD_OUT, RestockAnalysisCalculator::VERDICT_RESTOCK], true)) {
            return null;
        }

        $shortfall = max(0, $row->gap);
        $incoming = (int) ($flow['incoming'][$store]['qty'] ?? 0);

        if ($incoming > 0 && $incoming >= $shortfall) {
            return [
                'kind' => self::KIND_WAITING,
                'shortfall' => $shortfall,
                'incoming' => $incoming,
                'from' => $flow['incoming'][$store]['from'] ?? [],
                'available' => 0,
                'surplus' => 0,
                'also_order' => false,
                'options' => [],
            ];
        }

        // Cawangan yang kehabisan stok (Sold Out) boleh juga meminta daripada cawangan Perlu Restock yang masih ada stok.
        $donorVerdicts = $row->verdict === RestockAnalysisCalculator::VERDICT_SOLD_OUT
            ? [RestockAnalysisCalculator::VERDICT_OK, RestockAnalysisCalculator::VERDICT_OVERSTOCK, RestockAnalysisCalculator::VERDICT_RESTOCK]
            : [RestockAnalysisCalculator::VERDICT_OK, RestockAnalysisCalculator::VERDICT_OVERSTOCK];

        $donors = $others
            ->filter(fn (RestockSnapshot $s) => in_array($s->verdict, $donorVerdicts, true))
            ->map(function (RestockSnapshot $s) use ($outgoing) {
                $available = $s->stock - $outgoing(self::normalize($s->store_code));

                return ['row' => $s, 'available' => $available, 'takeable' => $available - ($s->verdict === RestockAnalysisCalculator::VERDICT_RESTOCK ? 1 : 0)];
            })
            ->filter(fn (array $d) => $d['available'] >= self::MIN_SOURCE_STOCK)
            ->sortByDesc('takeable')
            ->values();

        if ($donors->isNotEmpty()) {
            return [
                'kind' => self::KIND_TRANSFER,
                'shortfall' => $shortfall,
                'incoming' => $incoming,
                'available' => 0,
                'surplus' => 0,
                'also_order' => true,
                'options' => $donors->map(fn (array $d) => [
                    'store_code' => trim((string) $d['row']->store_code),
                    'label' => 'boleh '.$d['takeable'],
                    'title' => $d['takeable'].' piece boleh diambil di '.trim((string) $d['row']->store_code),
                    'max' => $d['takeable'],
                    'suggested' => min($d['takeable'], max(1, $row->gap)),
                ])->all(),
            ];
        }

        return [
            'kind' => $row->sold_3m < self::SLOW_SALES_3M ? self::KIND_CHECK : self::KIND_ORDER,
            'shortfall' => $shortfall,
            'incoming' => $incoming,
            'available' => 0,
            'surplus' => 0,
            'also_order' => false,
            'options' => [],
        ];
    }

    /**
     * Pergerakan piece (transit & loan transit) bagi senarai kod, dalam satu pertanyaan: `out` = piece yang sedang dihantar KELUAR
     * sebuah cawangan (masih dikira stoknya), `incoming` = transit (Status 5) yang sedang menuju sebuah cawangan.
     *
     * @param  list<string>  $codes
     * @return array<string, array{out: array<string, int>, incoming: array<string, array{qty: int, from: list<string>}>}>
     */
    private function flows(array $codes): array
    {
        $loanStatuses = [JemisysInventoryStatus::LoanTransit->value, JemisysInventoryStatus::LoanReturnTransit->value];
        $destination = "COALESCE(NULLIF(TRIM(TransferToStore), ''), NULLIF(TRIM(LoanToStore), ''))";
        $destinationLoan = "COALESCE(NULLIF(TRIM(LoanToStore), ''), NULLIF(TRIM(TransferToStore), ''))";
        $toStore = "CASE WHEN TRIM(Status) = '5' THEN {$destination} ELSE {$destinationLoan} END";

        // Kod di cermin boleh berpadding ruang; padanan tepat dikekalkan supaya indeks InternalCode digunakan.
        $padded = collect($codes)->flatMap(fn (string $code) => [$code, $code.' '])->all();

        $rows = InventoryPiece::query()
            ->realVendor()
            ->whereIn('InternalCode', $padded)
            ->where('QtyOnHand', '>', 0)
            ->whereIn('Status', [JemisysInventoryStatus::Transit->value, ...$loanStatuses])
            ->selectRaw("TRIM(InternalCode) as code, TRIM(StoreCode) as from_store, TRIM(Status) as status, {$toStore} as to_store, SUM(QtyOnHand) as qty")
            ->groupByRaw("TRIM(InternalCode), TRIM(StoreCode), TRIM(Status), {$toStore}")
            ->toBase()
            ->get();

        $flows = [];

        foreach ($rows as $row) {
            $code = (string) $row->code;
            $from = self::normalize($row->from_store);
            $to = self::normalize($row->to_store);
            $qty = (int) $row->qty;

            $flows[$code]['out'][$from] = ($flows[$code]['out'][$from] ?? 0) + $qty;
            $flows[$code]['incoming'] ??= [];

            if (trim((string) $row->status) === JemisysInventoryStatus::Transit->value && $to !== '') {
                $flows[$code]['incoming'][$to]['qty'] = ($flows[$code]['incoming'][$to]['qty'] ?? 0) + $qty;
                $flows[$code]['incoming'][$to]['from'] = array_values(array_unique([...($flows[$code]['incoming'][$to]['from'] ?? []), $from]));
            }
        }

        return array_map(fn (array $flow) => $flow + ['out' => [], 'incoming' => []], $flows);
    }
}
