<?php

namespace App\Support\HomeSummary;

use App\Models\WacLimitRevision;
use App\Support\BoPurchase;
use App\Support\ClosingStockSummary;
use App\Support\UsedGoldDailyReportProvider;
use App\Support\WacEstimate;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Data seksyen "Closing Stok & WAC" pada /home (CEO dan head finance): ganti Excel "Stock - All ... (Summary)" - Total Closing berbanding had Total WAC,
 * berat stok, harga purata WAC, Non-Weight, Difference vs kos buku, jadual holder dan pecahan pool WAC. Pengiraan di ClosingStockSummary (stok cermin
 * JEMiSys), BoPurchase (Purchase daripada JEMiSys TblJobSheet) dan WacEstimate (rujuk dokblok masing-masing).
 *
 * Dua pandangan: `own` = Own Stock (tolak consignment) dan `all` = All Stock. Consignment = piece PurchInvoiceType '3' dalam cermin JEMiSys (ClosingStockSummary::
 * consignment(), disahkan padan tepat dgn Excel). Hasil dicache 15 minit (stok cermin disegerak sekali sehari; pertanyaan JEMiSys untuk Purchase dihadkan tarikh).
 */
class ClosingWacFeed
{
    public const CACHE_KEY = 'home.closing_wac';

    public const CACHE_SECONDS = 900;

    /** @return array<string, mixed> */
    public function get(): array
    {
        try {
            $data = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->build());

            // Di luar cache seksyen: kegagalan API used gold tak patut tersimpan bersama angka stok.
            return $data + ['used_gold' => UsedGoldDailyReportProvider::latest()];
        } catch (Throwable $e) {
            report($e);

            return ['available' => false];
        }
    }

    /**
     * @param  Closure(string, string): array<string, array{jobsheets: int, weight: string, cost: string}>|null  $purchaseFor  pengambil pembelian (mula, tamat); lalai BoPurchase::between
     * @return array<string, mixed>
     */
    public function build(?Closure $purchaseFor = null): array
    {
        $closing = ClosingStockSummary::summarize();
        $cfg = config('dashboard.wac');
        $purchaseFor ??= fn (string $from, string $to) => BoPurchase::between($from, $to);

        // Purchase selepas tarikh asas finance, bulan demi bulan (juga untuk paparan pecahan pool). Gagal = pool hanya hingga tarikh asas.
        $months = [];
        $purchaseAvailable = true;

        try {
            foreach ($this->monthSegments((string) $cfg['purchase_as_of']) as [$label, $from, $to]) {
                $months[] = ['label' => $label, 'from' => $from, 'to' => $to, 'purchase' => $purchaseFor($from, $to)];
            }
        } catch (Throwable $e) {
            report($e);
            $months = [];
            $purchaseAvailable = false;
        }

        $merged = BoPurchase::merge(...array_column($months, 'purchase'));

        $consignment = collect(ClosingStockSummary::consignment()['holders'])->keyBy('holder');
        $consignNonWeight = WacEstimate::nonWeightByHolder(consignmentOnly: true);
        $byHolderAll = WacEstimate::nonWeightByHolder();
        $byHolderOwn = [];
        $holders = [];
        $own = ['weight' => '0', 'cost' => '0'];

        foreach ($closing['holders'] as $h) {
            $code = $h['holder'];
            $cWeight = $consignment->get($code)['weight'] ?? '0';
            $cCost = $consignment->get($code)['cost'] ?? '0';
            $cNonWeight = $consignNonWeight[$code] ?? '0';
            $nonWeightAll = $byHolderAll[$code] ?? '0';
            $nonWeightOwn = bcsub($nonWeightAll, (string) $cNonWeight, 4);
            $byHolderOwn[$code] = $nonWeightOwn;
            $ownWeight = bcsub($h['weight'], (string) $cWeight, 3);
            $ownCost = bcsub($h['cost'], (string) $cCost, 4);
            $own = ['weight' => bcadd($own['weight'], $ownWeight, 3), 'cost' => bcadd($own['cost'], $ownCost, 4)];

            $holders[] = [
                'holder' => $code,
                'all' => ['weight' => (float) $h['weight'], 'cost' => (float) $h['cost'], 'non_weight' => (float) $nonWeightAll],
                'own' => ['weight' => (float) $ownWeight, 'cost' => (float) $ownCost, 'non_weight' => (float) $nonWeightOwn],
            ];
        }

        $allEstimate = WacEstimate::compute($closing, $merged, $byHolderAll);
        $ownEstimate = WacEstimate::compute(['total' => ['weight' => $own['weight']]] + $closing, $merged, $byHolderOwn);

        return [
            'available' => true,
            'stock_as_of' => $closing['as_of'],
            'max_total' => (float) WacLimitRevision::currentMaxTotal(),
            'limit_history' => $this->limitHistory(),
            'views' => [
                'own' => $this->view($ownEstimate, $own['cost']),
                'all' => $this->view($allEstimate, $closing['total']['cost']),
            ],
            'holders' => $holders,
            'pool' => $this->pool($allEstimate, $months, $cfg),
            'flags' => [
                'consignment_estimate' => false,
                'consignment_weight' => (float) $consignment->sum(fn (array $h) => (float) $h['weight']),
                'purchase_available' => $purchaseAvailable,
                'purchase_base_as_of' => (string) $cfg['purchase_as_of'],
                'purchase_jobsheets' => $merged[BoPurchase::JEWELLERY]['jobsheets'],
            ],
        ];
    }

    /**
     * Lima perubahan had terkini (terbaru dahulu) untuk dialog "Ubah had".
     *
     * @return list<array{old: float|null, new: float, remark: string, by: string|null, at: string}>
     */
    private function limitHistory(): array
    {
        return WacLimitRevision::query()->latest('id')->limit(5)->get()
            ->map(fn (WacLimitRevision $r) => [
                'old' => $r->old_max_total === null ? null : (float) $r->old_max_total,
                'new' => (float) $r->new_max_total,
                'remark' => $r->remark,
                'by' => $r->changed_by_name,
                'at' => $r->created_at->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'),
            ])
            ->all();
    }

    /**
     * Satu pandangan (Own atau All): nombor utama + had.
     *
     * @param  array<string, mixed>  $estimate  hasil WacEstimate::compute
     * @return array<string, float>
     */
    private function view(array $estimate, string $bookCost): array
    {
        $weight = (float) $estimate['stock_weight'];
        $maxWeight = (float) $estimate['max_stock_weight'];
        $total = (float) $estimate['total_closing'];

        return [
            'weight' => $weight,
            'average_price' => (float) $estimate['average_price'],
            'wac' => (float) $estimate['wac'],
            'non_weight' => (float) $estimate['non_weight'],
            'total_closing' => $total,
            // Positif = melebihi had; negatif = ruang yang masih ada.
            'over_limit_by' => (float) $estimate['over_limit_by'],
            'max_stock_weight' => $maxWeight,
            'reduce_by_g' => max(0.0, round($weight - $maxWeight, 2)),
            'book_cost' => (float) $bookCost,
            'difference' => round($total - (float) $bookCost, 2),
        ];
    }

    /**
     * @param  array<string, mixed>  $estimate
     * @param  list<array{label: string, from: string, to: string, purchase: array<string, array{jobsheets: int, weight: string, cost: string}>}>  $months
     * @param  array<string, mixed>  $cfg
     * @return array<string, mixed>
     */
    private function pool(array $estimate, array $months, array $cfg): array
    {
        $row = fn (array $p) => ['jobsheets' => $p['jobsheets'], 'weight' => (float) $p['weight'], 'cost' => (float) $p['cost']];

        return [
            'opening' => ['weight' => (float) $cfg['opening_weight'], 'cost' => (float) $cfg['opening_cost']],
            'base' => ['weight' => (float) $cfg['purchase_weight'], 'cost' => (float) $cfg['purchase_cost'], 'as_of' => (string) $cfg['purchase_as_of']],
            'months' => array_map(fn (array $m) => [
                'label' => $m['label'],
                'from' => $m['from'],
                'to' => $m['to'],
                'jewellery' => $row($m['purchase'][BoPurchase::JEWELLERY]),
                'gold_bar' => $row($m['purchase'][BoPurchase::GOLD_BAR]),
                'c9' => $row($m['purchase'][BoPurchase::C9]),
                'labour_only' => $row($m['purchase'][BoPurchase::LABOUR_ONLY]),
            ], $months),
            'total' => ['weight' => (float) $estimate['pool']['weight'], 'cost' => (float) $estimate['pool']['cost']],
            'average_price' => (float) $estimate['average_price'],
        ];
    }

    /**
     * Segmen bulan kalendar selepas tarikh asas hingga hari ini (waktu Malaysia): [label, mula, tamat].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private function monthSegments(string $asOf): array
    {
        $start = Carbon::parse($asOf)->addDay()->startOfDay();
        $today = now('Asia/Kuala_Lumpur')->startOfDay();
        $segments = [];

        for ($cursor = $start->copy(); $cursor->lte($today); $cursor = $cursor->copy()->startOfMonth()->addMonth()) {
            $end = $cursor->copy()->endOfMonth()->startOfDay();
            $to = $end->gt($today) ? $today : $end;
            $segments[] = [$cursor->format('M Y'), $cursor->toDateString(), $to->toDateString()];
        }

        return $segments;
    }
}
