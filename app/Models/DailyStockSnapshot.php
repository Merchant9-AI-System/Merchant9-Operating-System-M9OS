<?php

namespace App\Models;

use Database\Factories\DailyStockSnapshotFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Stok (berat emas, gram) satu cawangan pada hujung satu hari - rujuk App\Support\HomeSummary\StockSnapshotter.
 * store_code: kod cawangan | 'TRANSIT' (dalam perjalanan) | 'ALL' (anggaran jumlah syarikat bagi hari sebelum snapshot wujud).
 */
#[Fillable(['snapshot_date', 'store_code', 'weight_g', 'pieces', 'is_estimate'])]
class DailyStockSnapshot extends Model
{
    /** @use HasFactory<DailyStockSnapshotFactory> */
    use HasFactory;

    public const COMPANY = 'ALL';

    public const TRANSIT = 'TRANSIT';

    protected function casts(): array
    {
        return [
            'snapshot_date' => 'date',
            'weight_g' => 'float',
            'pieces' => 'integer',
            'is_estimate' => 'boolean',
        ];
    }
}
