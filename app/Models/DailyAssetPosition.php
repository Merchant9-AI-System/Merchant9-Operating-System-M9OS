<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * "Daily Company Asset Position" - lapisan kawalan/reconciliation harian yg dikeyin accountant
 * (bukan drpd JEMiSys/ERP). Jadual sendiri (connection default/sqlite) - TIADA tulisan ke jemisys,
 * TIADA pelarasan automatik inventori JEMiSys drpd data ni (rujuk App\Support\DailyAssetPositionCalculator
 * utk reconciliation baca-sahaja vs JEMiSys).
 *
 * Medan "computed" (total_stock_in, total_stock_out, net_weight, available_cash) SENTIASA dikira
 * semula di sini (booted() saving()) - tak pernah dipercayai terus drpd input borang, supaya nilai
 * simpanan konsisten dgn formula walau apa pun state borang semasa hantar.
 */
class DailyAssetPosition extends Model
{
    use HasFactory, LogsActivity;

    // protected $guarded = [];

    protected $fillable = [
        'entry_date',
        'opening_stock_weight',
        'new_stock',
        'used_gold',
        'gold_bar',
        'unpaid_unreceived_bar',
        'paid_unreceived_bar',
        'loan_received',
        'sales',
        'payment_to_supplier',
        'stock_out_return',
        'loss_from_melting',
        'loan_out',
        'closing_stock',
        'supplier_hutang',
        'supplier_overpaid',
        'ambank_balance',
        'affin_balance',
        'cash',
        'affin_rm',
        'od_affin',
        'locked_gold_bar',
        'reserved_fund',
        'available_cash',
        'cash_for_gb',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'entry_date' => 'date',
        'opening_stock_weight' => 'decimal:2',
        'new_stock' => 'decimal:2',
        'used_gold' => 'decimal:2',
        'gold_bar' => 'decimal:2',
        'unpaid_unreceived_bar' => 'decimal:2',
        'paid_unreceived_bar' => 'decimal:2',
        'loan_received' => 'decimal:2',
        'total_stock_in' => 'decimal:2',
        'sales' => 'decimal:2',
        'payment_to_supplier' => 'decimal:2',
        'stock_out_return' => 'decimal:2',
        'loss_from_melting' => 'decimal:2',
        'loan_out' => 'decimal:2',
        'total_stock_out' => 'decimal:2',
        'closing_stock' => 'decimal:2',
        'supplier_hutang' => 'decimal:2',
        'supplier_overpaid' => 'decimal:2',
        'net_weight' => 'decimal:2',
        'ambank_balance' => 'decimal:2',
        'affin_balance' => 'decimal:2',
        'cash' => 'decimal:2',
        'affin_rm' => 'decimal:2',
        'od_affin' => 'decimal:2',
        'locked_gold_bar' => 'decimal:2',
        'reserved_fund' => 'decimal:2',
        'available_cash' => 'decimal:2',
        'cash_for_gb' => 'decimal:2',
    ];

    /** Toleransi bulat float utk banding mismatch (elak false-positive drpd floating point). */
    private const EPSILON = 0.005;

    /**
     * Rizab tetap ditolak drpd Available Cash utk dapatkan "Cash For GB" - bukan drpd medan
     * borang mana-mana (cth. BUKAN medan "Cash"). Dikongsi dgn DailyAssetPositionForm supaya
     * preview borang & nilai simpanan sentiasa selari (rujuk App\Filament\Resources\
     * DailyAssetPositions\Schemas\DailyAssetPositionForm::availableCash()).
     */
    public const CASH_FOR_GB_RESERVE_WORKING_CAPITAL = 600000.0;

    /** Rizab tetap SEMASA - terpakai pada rekod bertarikh CASH_FOR_GB_RESERVE_FIXED_FROM ke atas. */
    public const CASH_FOR_GB_RESERVE_FIXED = 500000.0;

    /** Rizab tetap LAMA - kekal untuk rekod bertarikh sebelum CASH_FOR_GB_RESERVE_FIXED_FROM (sejarah tidak dikira semula). */
    public const CASH_FOR_GB_RESERVE_FIXED_BEFORE = 1000000.0;

    /**
     * Tarikh rekod (entry_date) mula guna CASH_FOR_GB_RESERVE_FIXED baharu. Rizab ditentukan oleh TARIKH REKOD, bukan tarikh disimpan, jadi
     * mengedit rekod lama (atau key-in rekod lewat bagi tarikh lama) tidak menukar nilai Cash For GB sejarah.
     */
    public const CASH_FOR_GB_RESERVE_FIXED_FROM = '2026-12-10';

    /** Rizab tetap bagi sebuah tarikh rekod (null = semasa). */
    public static function fixedReserveFor(\DateTimeInterface|string|null $entryDate): float
    {
        if ($entryDate === null || $entryDate === '') {
            return self::CASH_FOR_GB_RESERVE_FIXED;
        }

        $date = $entryDate instanceof \DateTimeInterface ? $entryDate->format('Y-m-d') : Carbon::parse($entryDate)->toDateString();

        return $date < self::CASH_FOR_GB_RESERVE_FIXED_FROM ? self::CASH_FOR_GB_RESERVE_FIXED_BEFORE : self::CASH_FOR_GB_RESERVE_FIXED;
    }

    protected static function booted(): void
    {
        static::saving(function (DailyAssetPosition $entry) {
            $entry->total_stock_in = $entry->calculateTotalStockIn();
            $entry->total_stock_out = $entry->calculateTotalStockOut();
            $entry->net_weight = $entry->calculateNetWeight();
            $entry->available_cash = $entry->calculateAvailableCash();
            $entry->cash_for_gb = $entry->calculateCashForGb();
        });

        static::created(function (DailyAssetPosition $entry) {
            $entry->writeAudit('created', collect($entry->getAttributes())
                ->mapWithKeys(fn ($value, $key) => [$key => ['old' => null, 'new' => $value]])
                ->all());
        });

        static::updated(function (DailyAssetPosition $entry) {
            $changes = collect($entry->getChanges())
                ->except(['updated_at'])
                ->mapWithKeys(fn ($value, $key) => [$key => ['old' => $entry->getOriginal($key), 'new' => $value]])
                ->all();

            if (! empty($changes)) {
                $entry->writeAudit('updated', $changes);
            }
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll();
    }

    protected function writeAudit(string $action, array $changes): void
    {
        $this->audits()->create([
            'action' => $action,
            'actor' => Auth::user()?->name ?? $this->updated_by ?? $this->created_by ?? 'system',
            'changes' => $changes,
        ]);
    }

    public function audits()
    {
        return $this->hasMany(DailyAssetPositionAudit::class)->latest('id');
    }

    public function calculateTotalStockIn(): float
    {
        return round(
            (float) $this->new_stock + (float) $this->used_gold + (float) $this->gold_bar
            + (float) $this->unpaid_unreceived_bar + (float) $this->paid_unreceived_bar
            + (float) $this->loan_received,
            2
        );
    }

    public function calculateTotalStockOut(): float
    {
        return round(
            (float) $this->sales + (float) $this->payment_to_supplier + (float) $this->stock_out_return
            + (float) $this->loss_from_melting + (float) $this->loan_out,
            2
        );
    }

    /** Closing stock ikut formula (utk banding vs closing_stock yg dikeyin accountant - lihat hasClosingStockMismatch()). */
    public function calculateClosingStock(): float
    {
        return round(
            (float) $this->opening_stock_weight + $this->calculateTotalStockIn() - $this->calculateTotalStockOut(),
            2
        );
    }

    public function calculateNetWeight(): float
    {
        return round((float) $this->closing_stock - (float) $this->supplier_hutang + (float) $this->supplier_overpaid, 2);
    }

    /**
     * Total Cash / Bank KASAR (Ambank + Affin + Cash + Affin FD) sebelum sebarang tolakan (OD, unpaid
     * gold bar, reserved fund) - sama dgn kad "Total Cash / Bank" CEO Dashboard. Dikira masa baca
     * (bukan lajur disimpan) supaya sentiasa selari dgn medan sumber.
     */
    public function calculateTotalCash(): float
    {
        return round(
            (float) $this->ambank_balance + (float) $this->affin_balance
            + (float) $this->cash + (float) $this->affin_rm,
            2
        );
    }

    protected function totalCash(): Attribute
    {
        return Attribute::get(fn (): float => $this->calculateTotalCash());
    }

    public function calculateAvailableCash(): float
    {
        // affin_rm: Affin FD RM. reserved_fund: dana rizab (RM) - ditolak, kosong dikira 0.
        return round(
            (float) $this->ambank_balance + (float) $this->affin_balance + (float) $this->cash
            - (float) $this->affin_rm - (float) $this->od_affin - (float) $this->locked_gold_bar
            - (float) $this->reserved_fund,
            2
        );
    }

    public function calculateCashForGb(): float
    {
        return round(
            $this->calculateAvailableCash()
            - self::CASH_FOR_GB_RESERVE_WORKING_CAPITAL
            - self::fixedReserveFor($this->entry_date),
            2
        );
    }

    /** Rekod terdekat SEBELUM tarikh ni (bukan semestinya semalam kalendar - toleransi gap). */
    public function previousEntry(): ?self
    {
        return static::where('entry_date', '<', $this->entry_date)
            ->orderByDesc('entry_date')
            ->first();
    }

    public function hasOpeningStockMismatch(): bool
    {
        $previous = $this->previousEntry();
        if (! $previous) {
            return false;
        }

        return abs((float) $this->opening_stock_weight - (float) $previous->closing_stock) > self::EPSILON;
    }

    public function hasClosingStockMismatch(): bool
    {
        return abs((float) $this->closing_stock - $this->calculateClosingStock()) > self::EPSILON;
    }

    public function hasAnyMismatch(): bool
    {
        return $this->hasOpeningStockMismatch() || $this->hasClosingStockMismatch();
    }

    /**
     * Closing stock rekod terdekat SEBELUM $date (utk default/banding opening stock borang).
     * $date=null bermaksud "rekod paling terkini keseluruhan" (utk borang Create tanpa tarikh lagi).
     */
    public static function closingStockBefore(mixed $date): ?float
    {
        $query = static::query()->orderByDesc('entry_date');

        if (filled($date)) {
            $query->where('entry_date', '<', $date);
        }

        $value = $query->value('closing_stock');

        return $value !== null ? (float) $value : null;
    }
}
