<?php

namespace App\Http\Controllers;

use App\Models\StockTransfer;
use App\Models\User;
use App\Support\HomeSummary\HomeLayout;
use App\Support\HomeSummary\StockTransferHomeAccess;
use App\Support\HomeSummary\StockTransferStates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Butang approve / reject / received pada seksyen "Tindakan Stok" di /home (rujuk StockActionFeed), satu demi satu atau PUKAL. Peraturan siapa boleh
 * bertindak: StockTransferHomeAccess (cawangan penghantar / penerima, atau pemegang kebenaran Shield). Modul mesti dipasang untuk pengguna.
 *
 * Aplikasi ini memaksa laluan bukan api/* dirender sebagai HTML (bootstrap/app.php), jadi ralat yang dijangka dipulangkan sebagai JSON secara manual.
 * Setiap transfer disemak sendiri (status semasa + kebenaran + bukti cermin JEMiSys) - pukal tidak pernah melangkau semakan itu; yang gagal
 * dilaporkan satu demi satu dan yang lain tetap diteruskan.
 */
class HomeStockTransferController extends Controller
{
    /** Had transfer setiap permintaan pukal (sama dengan had paparan satu tab). */
    public const BULK_LIMIT = 50;

    public function __construct(private StockTransferStates $states) {}

    /** Approve (Requested -> In Transit) atau, bila sudah In Transit, Received - naikkan SATU peringkat. */
    public function advance(Request $request, StockTransfer $transfer): JsonResponse
    {
        $user = $request->user();
        abort_unless(HomeLayout::has($user, 'stock_action'), 403);

        $action = $transfer->status === StockTransfer::STATUS_REQUESTED ? StockTransferHomeAccess::APPROVE : StockTransferHomeAccess::RECEIVE;

        return $this->single($user, $transfer, $action);
    }

    /**
     * Received: tanda diterima oleh cawangan penerima. Dari In Transit; atau terus dari Requested bila cermin JEMiSys menunjukkan SEMUA piece
     * sudah dalam transit (status m9os belum dikemas kini staf) - lihat StockTransfer::receiveDirectly().
     */
    public function receive(Request $request, StockTransfer $transfer): JsonResponse
    {
        $user = $request->user();
        abort_unless(HomeLayout::has($user, 'stock_action'), 403);

        return $this->single($user, $transfer, StockTransferHomeAccess::RECEIVE);
    }

    /** Reject: batalkan transfer. Penghantar tak boleh membatal bila cermin JEMiSys menunjukkan barang dalam transit (rujuk StockTransferHomeAccess). */
    public function cancel(Request $request, StockTransfer $transfer): JsonResponse
    {
        $user = $request->user();
        abort_unless(HomeLayout::has($user, 'stock_action'), 403);

        return $this->single($user, $transfer, StockTransferHomeAccess::REJECT);
    }

    /**
     * Pukal: SATU tindakan (approve | receive | reject) untuk beberapa transfer. Hasil setiap transfer dipulangkan: {id, number, ok, message}.
     */
    public function bulk(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(HomeLayout::has($user, 'stock_action'), 403);

        $validator = Validator::make($request->all(), [
            'action' => ['required', 'in:'.implode(',', [StockTransferHomeAccess::APPROVE, StockTransferHomeAccess::RECEIVE, StockTransferHomeAccess::REJECT])],
            'ids' => ['required', 'array', 'min:1', 'max:'.self::BULK_LIMIT],
            'ids.*' => ['integer', 'distinct'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $action = (string) $request->input('action');
        $transfers = StockTransfer::query()->whereIn('id', $request->input('ids'))->get()->keyBy('id');
        $evidence = $this->states->forTransfers($transfers->values());
        $results = [];

        foreach ($request->input('ids') as $id) {
            $transfer = $transfers->get($id);

            if ($transfer === null) {
                $results[] = ['id' => (int) $id, 'number' => null, 'ok' => false, 'message' => 'Transfer tidak ditemui.'];

                continue;
            }

            $outcome = $this->perform($user, $transfer, $action, $evidence[$transfer->id]['state'] ?? null);
            $results[] = ['id' => $transfer->id, 'number' => $transfer->transfer_number, 'ok' => $outcome['ok'], 'message' => $outcome['message']];
        }

        $succeeded = count(array_filter($results, fn (array $r) => $r['ok']));
        $failed = count($results) - $succeeded;

        return response()->json([
            'message' => "{$succeeded} transfer berjaya".($failed > 0 ? ", {$failed} gagal." : '.'),
            'succeeded' => $succeeded,
            'failed' => $failed,
            'results' => $results,
        ]);
    }

    private function single(User $user, StockTransfer $transfer, string $action): JsonResponse
    {
        $evidence = $this->states->forTransfer($transfer)['state'] ?? null;
        $outcome = $this->perform($user, $transfer, $action, $evidence);

        return response()->json(['message' => $outcome['message'], 'status' => $transfer->status], $outcome['ok'] ? 200 : $outcome['http']);
    }

    /**
     * Laksanakan satu tindakan pada satu transfer selepas menyemak status semasa dan kebenaran.
     *
     * @return array{ok: bool, http: int, message: string}
     */
    private function perform(User $user, StockTransfer $transfer, string $action, ?string $evidence): array
    {
        if (! in_array($transfer->status, [StockTransfer::STATUS_REQUESTED, StockTransfer::STATUS_IN_TRANSIT], true)) {
            return ['ok' => false, 'http' => 422, 'message' => 'Transfer ini sudah selesai atau dibatalkan.'];
        }

        if (! StockTransferHomeAccess::can($user, $transfer, $action, $evidence)) {
            return ['ok' => false, 'http' => 403, 'message' => 'Anda tidak dibenarkan melakukan tindakan ini pada transfer ini.'];
        }

        try {
            switch ($action) {
                case StockTransferHomeAccess::APPROVE:
                    $transfer->advance($user->name);

                    return ['ok' => true, 'http' => 200, 'message' => "Transfer {$transfer->transfer_number} diluluskan (In Transit)."];
                case StockTransferHomeAccess::RECEIVE:
                    $transfer->status === StockTransfer::STATUS_REQUESTED ? $transfer->receiveDirectly($user->name) : $transfer->advance($user->name);

                    return ['ok' => true, 'http' => 200, 'message' => "Transfer {$transfer->transfer_number} ditanda diterima."];
                default:
                    $transfer->cancel();

                    return ['ok' => true, 'http' => 200, 'message' => "Transfer {$transfer->transfer_number} dibatalkan."];
            }
        } catch (Throwable $e) {
            report($e);

            return ['ok' => false, 'http' => 500, 'message' => 'Tindakan gagal. Cuba lagi.'];
        }
    }
}
