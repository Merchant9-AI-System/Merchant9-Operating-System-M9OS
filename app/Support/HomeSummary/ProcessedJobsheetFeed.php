<?php

namespace App\Support\HomeSummary;

use App\Models\BranchDemandRequestLine;
use App\Models\StockRearrangementStop;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\DesignMeta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Panel "Processed Jobsheet" pd /home: tindakan yang staf cawangan buat HARI INI (waktu Malaysia), dibaca daripada activity_log
 * (spatie) - tiada jadual baharu. Jenis: permintaan stok (BranchDemandRequestLine dicipta), transfer (cipta / approve / terima /
 * cancel - ditentukan drpd perubahan `status` pd entri "updated"), dan stop suggestion (StockRearrangementStop dicipta).
 *
 * Skop: tindakan oleh pengguna yg `store_code`-nya dlm skop modul (null = semua pengguna). Susunan terbaru dahulu; hanya
 * MAX_ROWS baris dihantar tetapi `total` & `counts` meliputi semua tindakan hari ini.
 */
class ProcessedJobsheetFeed
{
    public const MAX_ROWS = 60;

    /** Had baris activity_log dibaca sehari - pelindung (hari sibuk pun jauh di bawah ini). */
    private const READ_LIMIT = 1000;

    private const TRANSFER_ACTIONS = [
        StockTransfer::STATUS_IN_TRANSIT => ['approve', 'Approve transfer'],
        StockTransfer::STATUS_RECEIVED => ['receive', 'Terima transfer'],
        StockTransfer::STATUS_CANCELLED => ['cancel', 'Cancel transfer'],
    ];

    /**
     * @param  array<int, string>|null  $stores  null = semua cawangan
     * @return array{scope_label: string, date_label: string, total: int, counts: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    public function forStores(?array $stores, User $viewer): array
    {
        $scope = $stores === null ? null : StoreScope::stores($stores);
        $start = now()->startOfDay();

        $logs = DB::table('activity_log as a')
            ->leftJoin('users as u', 'u.id', '=', 'a.causer_id')
            ->where('a.log_name', 'default')
            ->where('a.causer_type', User::class)
            ->where('a.created_at', '>=', $start)
            ->where(function ($query) {
                $query->where(fn ($q) => $q->where('a.subject_type', StockTransfer::class)->whereIn('a.event', ['created', 'updated']))
                    ->orWhere(fn ($q) => $q->whereIn('a.subject_type', [BranchDemandRequestLine::class, StockRearrangementStop::class])->where('a.event', 'created'));
            })
            ->orderByDesc('a.id')
            ->limit(self::READ_LIMIT)
            ->get(['a.id', 'a.subject_type', 'a.event', 'a.properties', 'a.causer_id', 'a.created_at', 'u.name as causer_name', 'u.store_code as causer_store']);

        $rows = [];

        foreach ($logs as $log) {
            if ($scope !== null && ! in_array(strtoupper(trim((string) $log->causer_store)), $scope, true)) {
                continue;
            }

            $row = $this->row($log, $viewer);

            if ($row !== null) {
                $rows[] = $row;
            }
        }

        $counts = array_count_values(array_column($rows, 'type'));
        $rows = $this->withDesignMeta(array_slice($rows, 0, self::MAX_ROWS));

        return [
            'scope_label' => StoreScope::label($stores),
            'date_label' => $start->locale('ms')->translatedFormat('l, j F Y'),
            'total' => count($rows),
            'counts' => ['transfer' => $counts['transfer'] ?? 0, 'demand' => $counts['demand'] ?? 0, 'stop' => $counts['stop'] ?? 0],
            'rows' => $rows,
        ];
    }

    /**
     * Gambar & nama design (nickname) setiap baris - sama seperti panel Tindakan Stok.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withDesignMeta(array $rows): array
    {
        $codes = collect($rows)->pluck('code')->filter()->unique()->values();
        $images = DesignMeta::images($codes);
        $nicknames = DesignMeta::nicknames($codes);

        return array_map(fn (array $row) => $row + [
            'image_url' => $images->get($row['code']),
            'name' => $nicknames->get($row['code']),
        ], $rows);
    }

    /** @return array<string, mixed>|null */
    private function row(object $log, User $viewer): ?array
    {
        $properties = json_decode((string) $log->properties, true) ?: [];
        $new = $properties['attributes'] ?? [];
        $old = $properties['old'] ?? [];
        $at = Carbon::parse($log->created_at);

        $base = [
            'id' => (int) $log->id,
            'by' => $log->causer_name ?? 'Tidak diketahui',
            'store' => strtoupper(trim((string) $log->causer_store)),
            'mine' => (int) $log->causer_id === $viewer->id,
            'time' => $at->format('H:i'),
            'code' => trim((string) ($new['internal_code'] ?? '')),
        ];

        if ($log->subject_type === StockTransfer::class) {
            $transfer = $this->transferRow($log->event, $new, $old);

            return $transfer === null ? null : $transfer + $base;
        }

        if ($log->subject_type === BranchDemandRequestLine::class) {
            $qty = (int) ($new['qty_requested'] ?? 0);

            return [
                'type' => 'demand',
                'action' => 'request',
                'label' => 'Permintaan stok',
                'title' => (string) ($new['item_desc'] ?? '-'),
                'detail' => trim(($qty > 0 ? "×{$qty}" : '').' '.($new['internal_code'] ?? '')),
            ] + $base;
        }

        return [
            'type' => 'stop',
            'action' => 'stop',
            'label' => 'Stop suggestion',
            'title' => (string) ($new['item_desc'] ?? '-'),
            'detail' => (string) ($new['reason'] ?? ''),
        ] + $base;
    }

    /**
     * @param  array<string, mixed>  $new
     * @param  array<string, mixed>  $old
     * @return array<string, string>|null
     */
    private function transferRow(string $event, array $new, array $old): ?array
    {
        $route = trim((string) ($new['from_store'] ?? '')).' → '.trim((string) ($new['to_store'] ?? ''));
        $qty = (int) ($new['qty'] ?? 0);
        $title = trim(($new['transfer_number'] ?? '').' · '.($new['item_desc'] ?? '-'), ' ·');
        $detail = trim(($qty > 0 ? "×{$qty} · " : '').$route);

        if ($event === 'created') {
            return ['type' => 'transfer', 'action' => 'create', 'label' => 'Cipta transfer', 'title' => $title, 'detail' => $detail];
        }

        $status = (string) ($new['status'] ?? '');

        if (($old['status'] ?? null) === $status || ! isset(self::TRANSFER_ACTIONS[$status])) {
            return null;
        }

        [$action, $label] = self::TRANSFER_ACTIONS[$status];

        return ['type' => 'transfer', 'action' => $action, 'label' => $label, 'title' => $title, 'detail' => $detail];
    }
}
