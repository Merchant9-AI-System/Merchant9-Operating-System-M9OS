<?php

namespace App\Support\HomeSummary;

use App\Models\StockTransfer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Semak silang StockTransfer m9os dgn bukti dlm cermin JEMiSys (TransferEvidence + TransferReconciler - sama seperti panel Status Barang yang dahulu), kerana
 * staf bekerja dlm JEMiSys sebenar dan status m9os jarang dikemas kini. Setiap transfer mendapat keadaan: diterima | dalam_perjalanan | sebahagian |
 * belum | lapuk, dgn bilangan diterima / dalam transit / baki. Jika cermin gagal dibaca, hasil kosong - pemanggil jatuh balik kepada status m9os sahaja.
 */
class StockTransferStates
{
    public function __construct(private TransferEvidence $evidence) {}

    /**
     * @param  Collection<int, StockTransfer>  $transfers
     * @return array<int, array{received: int, in_transit: int, outstanding: int, state: string, age_days: int}> kunci = id transfer
     */
    public function reconcile(Collection $transfers): array
    {
        if ($transfers->isEmpty()) {
            return [];
        }

        $rows = $transfers->map(fn (StockTransfer $t) => [
            'id' => $t->id,
            'code' => trim((string) $t->internal_code),
            'from' => strtoupper(trim((string) $t->from_store)),
            'to' => strtoupper(trim((string) $t->to_store)),
            'qty' => (int) $t->qty,
            'requested_at' => Carbon::parse($t->requested_at),
        ])->values()->all();

        $codes = array_values(array_unique(array_column($rows, 'code')));
        $since = collect($rows)->min(fn (array $r) => $r['requested_at']->timestamp) ?? now()->timestamp;

        try {
            return TransferReconciler::reconcile(
                $rows,
                $this->evidence->received($codes, Carbon::createFromTimestamp($since)),
                $this->evidence->transit($codes),
                now(),
            );
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Keadaan SATU transfer. Transfer aktif lain bagi design yang sama turut dikira kerana keping bukti diperuntukkan FIFO (satu keping hanya
     * memuaskan satu transfer).
     *
     * @return array{received: int, in_transit: int, outstanding: int, state: string, age_days: int}|null
     */
    public function forTransfer(StockTransfer $transfer): ?array
    {
        $siblings = StockTransfer::query()
            ->whereRaw('TRIM(internal_code) = ?', [trim((string) $transfer->internal_code)])
            ->whereIn('status', [StockTransfer::STATUS_REQUESTED, StockTransfer::STATUS_IN_TRANSIT])
            ->get();

        if (! $siblings->contains('id', $transfer->id)) {
            $siblings->push($transfer);
        }

        return $this->reconcile($siblings)[$transfer->id] ?? null;
    }

    /**
     * Keadaan BEBERAPA transfer sekali gus (pukal): transfer aktif lain bagi design yang sama turut dikira (peruntukan FIFO, rujuk forTransfer()).
     *
     * @param  Collection<int, StockTransfer>  $transfers
     * @return array<int, array{received: int, in_transit: int, outstanding: int, state: string, age_days: int}> kunci = id transfer
     */
    public function forTransfers(Collection $transfers): array
    {
        if ($transfers->isEmpty()) {
            return [];
        }

        $siblings = StockTransfer::query()
            ->whereIn(DB::raw('TRIM(internal_code)'), $transfers->map(fn (StockTransfer $t) => trim((string) $t->internal_code))->unique()->values()->all())
            ->whereIn('status', [StockTransfer::STATUS_REQUESTED, StockTransfer::STATUS_IN_TRANSIT])
            ->get();

        foreach ($transfers as $transfer) {
            if (! $siblings->contains('id', $transfer->id)) {
                $siblings->push($transfer);
            }
        }

        return $this->reconcile($siblings);
    }

    /** Teks bukti ringkas utk paparan; null jika tiada bukti bermakna. */
    public static function label(?array $state): ?string
    {
        return match ($state['state'] ?? null) {
            TransferReconciler::STATE_IN_TRANSIT => 'Dalam transit di JEMiSys ('.$state['in_transit'].')',
            TransferReconciler::STATE_PARTIAL => 'Sebahagian: '.$state['received'].' diterima, '.$state['in_transit'].' transit, '.$state['outstanding'].' belum',
            TransferReconciler::STATE_PENDING => 'Belum dihantar di JEMiSys',
            default => null,
        };
    }
}
