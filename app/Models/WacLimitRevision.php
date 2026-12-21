<?php

namespace App\Models;

use Database\Factories\WacLimitRevisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Satu perubahan pada had maksimum Total WAC (seksyen "Closing Stok & WAC", rujuk App\Support\HomeSummary\ClosingWacFeed). Hanya dicipta, tak pernah
 * dikemas kini; baris terbaru ialah had semasa, dan tanpa sebarang baris had datang daripada config('dashboard.wac.max_total').
 */
class WacLimitRevision extends Model
{
    /** @use HasFactory<WacLimitRevisionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $fillable = ['old_max_total', 'new_max_total', 'remark', 'changed_by_id', 'changed_by_name'];

    protected function casts(): array
    {
        return [
            'old_max_total' => 'decimal:2',
            'new_max_total' => 'decimal:2',
            'created_at' => 'datetime',
        ];
    }

    /** Had semasa (RM) sebagai rentetan perpuluhan: perubahan terbaru, atau nilai config jika belum pernah diubah. */
    public static function currentMaxTotal(): string
    {
        $latest = static::query()->latest('id')->value('new_max_total');

        return number_format((float) ($latest ?? config('dashboard.wac.max_total')), 2, '.', '');
    }

    /** Simpan had baharu bersama catatan dan siapa yang mengubahnya. */
    public static function record(float $newMaxTotal, string $remark, User $user): self
    {
        return static::query()->create([
            'old_max_total' => static::currentMaxTotal(),
            'new_max_total' => $newMaxTotal,
            'remark' => $remark,
            'changed_by_id' => $user->getKey(),
            'changed_by_name' => $user->name,
        ]);
    }
}
