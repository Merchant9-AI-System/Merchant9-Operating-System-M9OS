<?php

namespace App\Support\HomeSummary;

use App\Models\BranchDemandRequestLine;
use App\Models\RestockSnapshot;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\DesignMeta;
use App\Support\RestockAnalysisCalculator;
use App\Support\RestockSnapshotQuery;
use App\Support\RestockSuggester;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Data seksyen "Tindakan Stok" pada /home: design yang PERLU tindakan (transfer keluar, minta transfer, order) bagi cawangan dalam skop pengguna,
 * dihalaman 10 setiap halaman (susunan: Sold Out dahulu, kemudian kekurangan terbesar), serta transfer yang sedang berjalan (Requested /
 * In Transit) dibahagi tiga tab - dengan butang approve / reject / received mengikut kebenaran (StockTransferHomeAccess):
 *  - send    = "Perlu dihantar": transfer Requested yang cawangan dalam skop ialah PENGHANTAR (approve / reject);
 *  - receive = "Akan diterima": selebihnya yang tidak lapuk (received untuk cawangan penerima) + keping Transit di JEMiSys yang TIADA rekod
 *              m9os (HQ terus di JEMiSys; hanya paparan - tiada rekod untuk dikemas kini);
 *  - stale   = "Lapuk": baki >STALE_DAYS hari tanpa bukti di JEMiSys (reject / received untuk membersihkannya).
 *
 * Cadangan disembunyikan bila design + cawangan itu sudah ada urusan aktif: StockTransfer berstatus Requested atau In Transit yang tidak lapuk
 * (cawangan penghantar ATAU penerima) atau baris permintaan cawangan yang belum selesai - tetapi hanya yang baharu (<= TransferReconciler::STALE_DAYS
 * hari); yang lapuk (status m9os tidak dikemas kini staf) tidak menyekat cadangan.
 *
 * Transfer aktif DISEMAK SILANG dgn cermin JEMiSys (StockTransferStates): yang bukti cermin menunjukkan SEMUA piece sudah diterima dikeluarkan
 * daripada "berjalan" dan tidak menyekat cadangan; selebihnya membawa bukti (dalam transit / sebahagian / belum dihantar) dan butang yang sesuai.
 *
 * Cadangan dikira oleh RestockSuggester (peraturan sama dengan panel Restock Analysis); skop cawangan: StoreScope (null = semua).
 */
class StockActionFeed
{
    public const PER_PAGE = 10;

    /** Baris dipaparkan bagi setiap tab transfer (selebihnya dinyatakan sebagai "menunjukkan N daripada M"). */
    public const TAB_LIMIT = 500;

    /**
     * Pintasan senarai - SAMA dengan badge pintasan di halaman Restock Analysis (resources/js/Pages/RestockAnalysis/Index.vue `PRESETS`):
     * satu klik menetapkan Cadangan (verdict) + susunan (+ "baharu"). Tiada pintasan = semua calon tindakan, kekurangan terbesar dahulu.
     *
     * @var array<string, array{verdict: list<string>, sort: list<array{key: string, dir: string}>, new: bool}>
     */
    public const PRESETS = [
        'urgent' => ['verdict' => [RestockAnalysisCalculator::VERDICT_SOLD_OUT, RestockAnalysisCalculator::VERDICT_RESTOCK], 'sort' => [['key' => 'urgency', 'dir' => 'asc']], 'new' => false],
        'selling-fast' => ['verdict' => [RestockAnalysisCalculator::VERDICT_RESTOCK], 'sort' => [['key' => 'sold_1m', 'dir' => 'desc'], ['key' => 'cover_months', 'dir' => 'asc']], 'new' => false],
        'running-out' => ['verdict' => [RestockAnalysisCalculator::VERDICT_RESTOCK], 'sort' => [['key' => 'cover_months', 'dir' => 'asc'], ['key' => 'sold_1m', 'dir' => 'desc']], 'new' => false],
        'new-sold-out' => ['verdict' => [RestockAnalysisCalculator::VERDICT_SOLD_OUT], 'sort' => [['key' => 'urgency', 'dir' => 'asc']], 'new' => true],
        'old-sold-out' => ['verdict' => [RestockAnalysisCalculator::VERDICT_SOLD_OUT], 'sort' => [['key' => 'last_sold_at', 'dir' => 'asc']], 'new' => false],
        'overstock' => ['verdict' => [RestockAnalysisCalculator::VERDICT_OVERSTOCK], 'sort' => [['key' => 'stock', 'dir' => 'desc']], 'new' => false],
    ];

    public function __construct(private RestockSuggester $suggester, private StockTransferStates $states, private TransferEvidence $evidence) {}

    /**
     * @param  array<int, string>|null  $stores  skop cawangan (null = semua)
     * @param  string|null  $preset  pintasan senarai (kunci PRESETS; null = tiada).
     * @return array<string, mixed>
     */
    public function forStores(?array $stores, int $page, User $user, ?string $preset = null): array
    {
        $scope = array_values(array_filter(StoreScope::stores($stores), fn (string $s) => RestockSuggester::isBranch($s)));
        $preset = array_key_exists((string) $preset, self::PRESETS) ? $preset : null;
        $empty = ['available' => true, 'scope_label' => StoreScope::label($stores), 'rows' => [], 'page' => 1, 'last_page' => 1, 'total' => 0, 'per_page' => self::PER_PAGE, 'preset' => $preset]
            + ['send' => [], 'receive' => [], 'stale' => [], 'send_total' => 0, 'receive_total' => 0, 'stale_total' => 0];

        if ($scope === []) {
            return $empty;
        }

        $active = $this->activeTransfers($scope);
        $evidence = $this->states->reconcile($active);
        // Sudah diterima menurut cermin JEMiSys = bukan lagi "berjalan" (status m9os cuma belum dikemas kini staf).
        $running = $active->reject(fn (StockTransfer $t) => ($evidence[$t->id]['state'] ?? null) === TransferReconciler::STATE_RECEIVED)->values();
        [$stale, $fresh] = $running->partition(fn (StockTransfer $t) => $this->isStale($t, $evidence[$t->id] ?? null));
        $hidden = $this->hiddenPairs($scope, $fresh);

        $paginator = $this->candidates($scope, $hidden, $preset)->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));
        $suggestions = $this->suggester->suggest($paginator->getCollection());

        // Tab transfer: perlu dihantar = penghantar dalam skop yang belum selesai menghantar (Requested, ATAU sudah In Transit di m9os tetapi
        // JEMiSys belum menunjukkan keping bergerak - staf masih perlu buat transit di JEMiSys); akan diterima = destinasi dalam skop.
        // Transfer keluar yang sudah bergerak di JEMiSys & destinasinya di luar skop tiada tindakan utk cawangan ini, jadi tidak dipaparkan.
        // Lapuk berasingan.
        $sender = fn (StockTransfer $t): bool => in_array(RestockSuggester::normalize($t->from_store), $scope, true);
        $receiver = fn (StockTransfer $t): bool => in_array(RestockSuggester::normalize($t->to_store), $scope, true);
        $awaitingDispatch = fn (StockTransfer $t): bool => $t->status === StockTransfer::STATUS_REQUESTED
            || ($t->status === StockTransfer::STATUS_IN_TRANSIT && in_array($evidence[$t->id]['state'] ?? null, [TransferReconciler::STATE_PENDING, TransferReconciler::STATE_PARTIAL], true));
        [$send, $others] = $fresh->partition(fn (StockTransfer $t) => $sender($t) && $awaitingDispatch($t));
        $receive = $others->filter($receiver)->values();
        $send = $send->sortByDesc(fn (StockTransfer $t) => $evidence[$t->id]['age_days'] ?? 0)->values();
        // Yang sudah dalam transit (bukti cermin) dahulu, kemudian yang tertua.
        $receive = $receive->sortByDesc(fn (StockTransfer $t) => [($evidence[$t->id]['in_transit'] ?? 0) > 0, $evidence[$t->id]['age_days'] ?? 0])->values();
        $stale = $stale->sortByDesc(fn (StockTransfer $t) => $t->requested_at?->timestamp ?? 0)->values();
        $mirrorOnly = $this->mirrorOnlyIncoming($scope, $running, $evidence);

        $shown = ['send' => $send->take(self::TAB_LIMIT), 'receive' => $receive->take(self::TAB_LIMIT), 'stale' => $stale->take(self::TAB_LIMIT)];
        $codes = $paginator->getCollection()->pluck('internal_code')
            ->merge($shown['send']->pluck('internal_code'))->merge($shown['receive']->pluck('internal_code'))->merge($shown['stale']->pluck('internal_code'))
            ->merge(array_column($mirrorOnly, 'code'))
            ->map(fn ($c) => trim((string) $c))->unique()->values();
        $images = DesignMeta::images($codes);
        $nicknames = DesignMeta::nicknames($codes);
        $categories = DesignMeta::categoryNames();

        $canView = $user->isSuperAdmin() || $user->can('View:RestockByCategory');
        $canCreateTransfer = $user->isSuperAdmin() || $user->can('Create:StockTransfer');
        $ownStore = RestockSuggester::normalize($user->store_code);

        $rows = $paginator->getCollection()->map(function (RestockSnapshot $row) use ($suggestions, $images, $nicknames, $categories, $canView, $canCreateTransfer, $ownStore) {
            $code = trim((string) $row->internal_code);
            $suggestion = $suggestions[RestockSuggester::key($code, $row->store_code)] ?? null;
            $store = RestockSuggester::normalize($row->store_code);
            $own = $ownStore === '' || $ownStore === $store;

            return $suggestion === null ? null : [
                'code' => $code,
                'store' => trim((string) $row->store_code),
                'name' => $nicknames->get($code) ?? $row->description,
                'description' => $row->description,
                'category' => $categories[trim((string) $row->category_code)] ?? $row->category_code,
                'image_url' => $images->get($code),
                'verdict' => $row->verdict,
                'stock' => $row->stock,
                'target_stock' => $row->target_stock,
                'gap' => $row->gap,
                'sold_3m' => $row->sold_3m,
                'cover_months' => $row->cover_months,
                'last_sold_at' => $row->last_sold_at?->toDateString(),
                'suggestion' => $suggestion,
                // Butang hanya jika pengguna boleh bertindak bagi cawangan ini (pelayar menyemak semula).
                'can_request' => $canView && $own,
                'can_transfer' => $canView && $own && $canCreateTransfer,
            ];
        })->filter()->values()->all();

        $map = fn (StockTransfer $t) => [
            'id' => $t->id,
            'number' => $t->transfer_number,
            'code' => trim((string) $t->internal_code),
            'name' => $nicknames->get(trim((string) $t->internal_code)) ?? $t->item_desc,
            'image_url' => $images->get(trim((string) $t->internal_code)),
            'from' => trim((string) $t->from_store),
            'to' => trim((string) $t->to_store),
            'qty' => (int) $t->qty,
            'status' => $t->status,
            'requested_at' => Carbon::parse($t->requested_at)->toDateString(),
            'requested_by' => $t->requested_by,
            'age_days' => $evidence[$t->id]['age_days'] ?? null,
            'notes' => $t->notes,
            'source' => 'm9os',
            // Bukti cermin JEMiSys (null jika cermin tidak dapat dibaca): keadaan, bilangan & teks ringkas.
            'evidence' => isset($evidence[$t->id]) ? $evidence[$t->id] + ['label' => StockTransferStates::label($evidence[$t->id])] : null,
            'actions' => StockTransferHomeAccess::allowed($user, $t, $evidence[$t->id]['state'] ?? null),
        ];

        // Keping Transit tanpa rekod m9os: paparan sahaja (tiada transfer untuk di-approve / diterima di m9os).
        $mirrorRows = array_map(fn (array $m) => [
            'id' => 'm:'.$m['code'].':'.$m['from'].':'.$m['to'],
            'number' => null,
            'code' => $m['code'],
            'name' => $nicknames->get($m['code']) ?? $m['desc'],
            'image_url' => $images->get($m['code']),
            'from' => $m['from'],
            'to' => $m['to'],
            'qty' => $m['qty'],
            'status' => null,
            'requested_at' => null,
            'requested_by' => null,
            'age_days' => null,
            'notes' => null,
            'source' => 'jemisys',
            'evidence' => ['state' => TransferReconciler::STATE_IN_TRANSIT, 'received' => 0, 'in_transit' => $m['qty'], 'outstanding' => 0, 'label' => 'Dalam transit di JEMiSys ('.$m['qty'].')'],
            'actions' => ['approve' => false, 'reject' => false, 'receive' => false],
        ], array_slice($mirrorOnly, 0, self::TAB_LIMIT));

        return [
            'available' => true,
            'scope_label' => StoreScope::label($stores),
            'rows' => $rows,
            'page' => $paginator->currentPage(),
            'last_page' => max(1, $paginator->lastPage()),
            'total' => $paginator->total(),
            'per_page' => self::PER_PAGE,
            'preset' => $preset,
            'send' => $shown['send']->map($map)->values()->all(),
            'receive' => [...$shown['receive']->map($map)->values()->all(), ...$mirrorRows],
            'stale' => $shown['stale']->map($map)->values()->all(),
            'send_total' => $send->count(),
            'receive_total' => $receive->count() + count($mirrorOnly),
            'stale_total' => $stale->count(),
        ];
    }

    /** Lapuk: bukti cermin berkata lapuk; jika cermin tidak dapat dibaca, ikut umur transfer semata-mata. */
    private function isStale(StockTransfer $transfer, ?array $evidence): bool
    {
        if ($evidence !== null) {
            return $evidence['state'] === TransferReconciler::STATE_STALE;
        }

        return $transfer->requested_at !== null && $transfer->requested_at->lt(now()->subDays(TransferReconciler::STALE_DAYS));
    }

    /**
     * Keping Transit menuju cawangan dalam skop yang TIADA rekod m9os (baki selepas ditolak keping yang sudah dipadankan dengan transfer m9os).
     * Cermin gagal = senarai kosong (fail-open).
     *
     * @param  array<int, string>  $scope
     * @param  Collection<int, StockTransfer>  $transfers
     * @param  array<int, array<string, mixed>>  $reconciled  bukti setiap transfer (kunci = id)
     * @return array<int, array{code: string, from: string, to: string, qty: int, desc: string|null}>
     */
    private function mirrorOnlyIncoming(array $scope, $transfers, array $reconciled): array
    {
        try {
            $lines = $this->evidence->transitToStores($scope);
        } catch (Throwable $e) {
            report($e);

            return [];
        }

        // Keping yang sudah dipadankan dengan transfer m9os (FIFO) bagi kod|asal|destinasi yang sama.
        $linked = [];
        foreach ($transfers as $t) {
            $key = strtoupper(trim((string) $t->internal_code)).'|'.RestockSuggester::normalize($t->from_store).'|'.RestockSuggester::normalize($t->to_store);
            $linked[$key] = ($linked[$key] ?? 0) + ($reconciled[$t->id]['in_transit'] ?? 0);
        }

        $out = [];

        foreach ($lines as $line) {
            $left = $line['qty'] - ($linked[strtoupper($line['code']).'|'.$line['from'].'|'.$line['to']] ?? 0);

            if ($left > 0) {
                $out[] = ['code' => $line['code'], 'from' => $line['from'], 'to' => $line['to'], 'qty' => $left, 'desc' => $line['desc']];
            }
        }

        usort($out, fn (array $a, array $b) => $b['qty'] <=> $a['qty']);

        return $out;
    }

    /**
     * Design + cawangan yang perlu tindakan: Sold Out / Perlu Restock, dan Overstock hanya jika ada cawangan lain yang kekurangan.
     *
     * @param  array<int, string>  $scope
     * @param  array<int, array{0: string, 1: string}>  $hidden
     * @return Builder<RestockSnapshot>
     */
    private function candidates(array $scope, array $hidden, ?string $preset = null)
    {
        $query = RestockSuggester::actionableQuery()->whereIn(DB::raw('UPPER(TRIM(restock_snapshots.store_code))'), $scope);

        $sort = [['key' => RestockSnapshotQuery::DEFAULT_SORT, 'dir' => 'asc']];

        if ($preset !== null) {
            $spec = self::PRESETS[$preset];
            $query->whereIn('restock_snapshots.verdict', $spec['verdict']);
            $sort = $spec['sort'];

            if ($spec['new']) {
                RestockSnapshotQuery::applyNew($query);
            }
        }

        if ($hidden !== []) {
            $placeholders = implode(',', array_fill(0, count($hidden), '(?, ?)'));
            $query->whereRaw("(internal_code, UPPER(TRIM(store_code))) NOT IN ({$placeholders})", array_merge(...array_map(fn (array $pair) => [$pair[0], $pair[1]], $hidden)));
        }

        return RestockSnapshotQuery::applySort($query, $sort, 'design');
    }

    /**
     * StockTransfer aktif (Requested / In Transit) yang menyentuh cawangan dalam skop (termasuk yang lapuk - dipisahkan kemudian).
     *
     * @param  array<int, string>  $scope
     * @return Collection<int, StockTransfer>
     */
    private function activeTransfers(array $scope)
    {
        return StockTransfer::query()
            ->whereIn('status', [StockTransfer::STATUS_REQUESTED, StockTransfer::STATUS_IN_TRANSIT])
            ->where(fn ($q) => $q->whereIn(DB::raw('UPPER(TRIM(from_store))'), $scope)->orWhereIn(DB::raw('UPPER(TRIM(to_store))'), $scope))
            ->orderByDesc('requested_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Pasangan [KOD, CAWANGAN] yang sudah ada urusan aktif - cadangannya disembunyikan.
     *
     * @param  array<int, string>  $scope
     * @param  Collection<int, StockTransfer>  $transfers
     * @return array<int, array{0: string, 1: string}>
     */
    private function hiddenPairs(array $scope, $transfers): array
    {
        $pairs = [];

        foreach ($transfers as $t) {
            $code = trim((string) $t->internal_code);

            foreach ([$t->from_store, $t->to_store] as $store) {
                $pairs[$code.'|'.RestockSuggester::normalize($store)] = [$code, RestockSuggester::normalize($store)];
            }
        }

        $lines = BranchDemandRequestLine::query()
            ->join('branch_demand_requests as r', 'r.id', '=', 'branch_demand_request_lines.branch_demand_request_id')
            ->whereNotNull('branch_demand_request_lines.internal_code')
            ->where('branch_demand_request_lines.line_status', '!=', BranchDemandRequestLine::STATUS_REJECTED)
            ->whereNotIn('branch_demand_request_lines.fulfillment_status', BranchDemandRequestLine::FULFILLMENT_TERMINAL)
            ->where('branch_demand_request_lines.created_at', '>=', now()->subDays(TransferReconciler::STALE_DAYS))
            ->whereIn(DB::raw('UPPER(TRIM(r.store_code))'), $scope)
            ->selectRaw('TRIM(branch_demand_request_lines.internal_code) as code, UPPER(TRIM(r.store_code)) as store')
            ->distinct()
            ->toBase()
            ->get();

        foreach ($lines as $line) {
            $pairs[$line->code.'|'.$line->store] = [(string) $line->code, (string) $line->store];
        }

        return array_values($pairs);
    }
}
