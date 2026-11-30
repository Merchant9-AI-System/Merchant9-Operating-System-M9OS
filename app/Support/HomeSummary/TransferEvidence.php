<?php

namespace App\Support\HomeSummary;

use App\Enums\JemisysInventoryStatus;
use App\Models\Jemisys\InventoryPiece;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Bukti dlm cermin JEMiSys utk TransferReconciler (satu set query berkumpul utk semua design sekali): keping yg
 * diterima di destinasi dan keping berstatus Transit (termasuk yg menuju cawangan tanpa rekod transfer m9os). Hanya memilih
 * lajur yg diperlukan (jadual cermin lebar).
 */
class TransferEvidence
{
    /**
     * @param  array<int, string>  $codes
     * @return array<string, array<int, Carbon>> TransferReconciler::receivedKey() => masa terima setiap keping
     */
    public function received(array $codes, Carbon $since): array
    {
        if ($codes === []) {
            return [];
        }

        $rows = InventoryPiece::query()->realVendor()
            ->whereIn('InternalCode', $codes)
            ->whereNotNull('ReceivedDate')
            ->where('ReceivedDate', '>=', $since)
            ->selectRaw('RTRIM(InternalCode) AS code, UPPER(RTRIM(StoreCode)) AS store, ReceivedDate AS received_at')
            ->toBase()
            ->get();

        $map = [];

        foreach ($rows as $row) {
            $map[TransferReconciler::receivedKey($row->code, $row->store)][] = Carbon::parse($row->received_at);
        }

        return $map;
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<string, int> TransferReconciler::transitKey() => bilangan keping berstatus Transit
     */
    public function transit(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        return InventoryPiece::query()->realVendor()
            ->where('Status', JemisysInventoryStatus::Transit->value)
            ->whereIn('InternalCode', $codes)
            ->selectRaw('RTRIM(InternalCode) AS code, UPPER(RTRIM(StoreCode)) AS store, UPPER(RTRIM(TransferToStore)) AS to_store, COUNT(*) AS n')
            ->groupByRaw('RTRIM(InternalCode), UPPER(RTRIM(StoreCode)), UPPER(RTRIM(TransferToStore))')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($r) => [TransferReconciler::transitKey($r->code, $r->store, $r->to_store) => (int) $r->n])
            ->all();
    }

    /**
     * Keping berstatus Transit yg menuju mana-mana cawangan dalam senarai (satu pertanyaan), dikumpul ikut design, asal & destinasi.
     *
     * @param  array<int, string>  $stores
     * @return array<int, array{code: string, from: string, to: string, qty: int, desc: string|null}>
     */
    public function transitToStores(array $stores): array
    {
        $stores = array_values(array_unique(array_map(fn (string $s) => strtoupper(trim($s)), $stores)));

        if ($stores === []) {
            return [];
        }

        return InventoryPiece::query()->realVendor()
            ->where('Status', JemisysInventoryStatus::Transit->value)
            ->whereIn(DB::raw('UPPER(RTRIM(TransferToStore))'), $stores)
            ->selectRaw('RTRIM(InternalCode) AS code, UPPER(RTRIM(StoreCode)) AS from_store, UPPER(RTRIM(TransferToStore)) AS to_store, COUNT(*) AS n, MAX(Description) AS description')
            ->groupByRaw('RTRIM(InternalCode), UPPER(RTRIM(StoreCode)), UPPER(RTRIM(TransferToStore))')
            ->toBase()
            ->get()
            ->map(fn ($r) => ['code' => (string) $r->code, 'from' => (string) $r->from_store, 'to' => (string) $r->to_store, 'qty' => (int) $r->n, 'desc' => filled($r->description) ? (string) $r->description : null])
            ->all();
    }
}
