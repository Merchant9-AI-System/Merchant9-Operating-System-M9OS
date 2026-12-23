<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Angka "Daily Report" Used Gold yang terakhir dieksport di m9Ecom (disimpan oleh kedaiemas, GET /api/ug-daily-reports/latest,
 * header X-Internal-Token) - untuk seksyen "Closing Stok & WAC". Gross = Available (berat), Net = Available (berat tulen).
 * Hanya jawapan yang berjaya dicache (15 minit); kegagalan dicuba semula pada permintaan seterusnya.
 */
class UsedGoldDailyReportProvider
{
    public const CACHE_KEY = 'used_gold.daily_report';

    /** Laporan yang lebih lama daripada ini ditandakan lapuk. */
    public const STALE_AFTER_HOURS = 24;

    /**
     * `available` false = API tak dapat dicapai (BUKAN sifar); `report` null = belum ada sebarang eksport.
     *
     * @return array{available: bool, report: array{month: string, gross: float, net: float, exported_at: string, exported_by: string, stale: bool}|null}
     */
    public static function latest(): array
    {
        $payload = Cache::get(self::CACHE_KEY) ?? static::fetch();

        if ($payload === null) {
            return ['available' => false, 'report' => null];
        }

        Cache::add(self::CACHE_KEY, $payload, now()->addMinutes(15));
        $report = $payload['report'];

        if ($report === null) {
            return ['available' => true, 'report' => null];
        }

        $exportedAt = Carbon::parse($report['exported_at']);

        return ['available' => true, 'report' => [
            'month' => (string) $report['month'],
            'gross' => (float) $report['available_weight'],
            'net' => (float) $report['available_pure_weight'],
            'exported_at' => $exportedAt->copy()->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'),
            'exported_by' => (string) $report['exported_by'],
            'stale' => $exportedAt->lt(now()->subHours(self::STALE_AFTER_HOURS)),
        ]];
    }

    /** @return array{report: array<string, mixed>|null}|null */
    protected static function fetch(): ?array
    {
        $url = (string) config('services.kedaiemas.used_gold_report_url');
        $token = (string) config('services.kedaiemas.internal_token');

        if ($url === '' || $token === '') {
            return null;
        }

        try {
            $response = Http::timeout(10)->withHeaders(['X-Internal-Token' => $token])->acceptJson()->get($url);

            if (! $response->successful() || ! $response->json('success')) {
                return null;
            }

            return ['report' => $response->json('report')];
        } catch (Throwable $e) {
            Log::warning("UsedGoldDailyReportProvider: gagal fetch laporan - {$e->getMessage()}");

            return null;
        }
    }
}
