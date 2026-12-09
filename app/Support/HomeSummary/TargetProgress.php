<?php

namespace App\Support\HomeSummary;

use Illuminate\Support\Carbon;

/**
 * Kemajuan sasaran bulanan (M07) - pengiraan tulen tanpa pangkalan data/JEMiSys, jadi mudah diuji.
 *
 * "Sebenar" ialah jualan sehingga $through (hari LENGKAP terakhir, iaitu semalam - hari ini belum habis supaya tak
 * menjejaskan purata). Hari berlalu = tarikh $through dlm bulan itu; baki hari = hari dlm bulan - hari berlalu
 * (termasuk hari ini). Ramalan = purata harian x hari dlm bulan (garis lurus; belum mengambil kira musim/hujung minggu).
 * Bulan lalu (through melepasi hujung bulan): semua hari dikira, baki hari 0 -> keputusan akhir.
 */
class TargetProgress
{
    /**
     * @param  array{rm: float, grams: float}  $target
     * @param  array{rm: float, grams: float}  $actual
     * @return array{days_in_month: int, days_elapsed: int, days_left: int, rm: array<string, float|bool|null>, grams: array<string, float|bool|null>}
     */
    public static function compute(array $target, array $actual, Carbon $monthStart, Carbon $through): array
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $daysInMonth = $monthStart->daysInMonth;
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();

        $elapsed = match (true) {
            $through->copy()->startOfDay()->lt($monthStart) => 0,
            $through->copy()->startOfDay()->gte($monthEnd) => $daysInMonth,
            default => $through->day,
        };

        $left = max($daysInMonth - $elapsed, 0);

        return [
            'days_in_month' => $daysInMonth,
            'days_elapsed' => $elapsed,
            'days_left' => $left,
            'rm' => self::metric((float) $target['rm'], (float) $actual['rm'], $elapsed, $left, $daysInMonth),
            'grams' => self::metric((float) $target['grams'], (float) $actual['grams'], $elapsed, $left, $daysInMonth),
        ];
    }

    /**
     * Pecahan sasaran bulanan kepada MINGGU ini dan HARI (semalam), secara DINAMIK ikut baki:
     * sasaran sesuatu tempoh = baki sasaran bulan pada awal tempoh itu / baki hari bulan pada awal tempoh x bilangan hari tempoh.
     * Jadi hari/minggu yang ketinggalan menaikkan sasaran tempoh berikutnya (selari dgn "Perlu sehari" bulanan).
     * Minggu = Isnin-Ahad, dipotong pada sempadan bulan. Null bila bulan sudah tamat (tiada hari tinggal).
     *
     * @param  array{rm: float, grams: float}  $target
     * @param  array<int, array{rm: float, grams: float}>  $actualByDay  hari dlm bulan (1-31) => jualan hari itu
     * @return array{week: array<string, mixed>, day: array<string, mixed>|null}|null
     */
    public static function periods(array $target, array $actualByDay, Carbon $monthStart, Carbon $through): ?array
    {
        $monthStart = $monthStart->copy()->startOfMonth();
        $daysInMonth = $monthStart->daysInMonth;
        $monthEnd = $monthStart->copy()->endOfMonth()->startOfDay();
        $through = $through->copy()->startOfDay();

        if ($through->gte($monthEnd)) {
            return null;
        }

        $lastDay = $through->lt($monthStart) ? 0 : $through->day;   // hari lengkap terakhir (0 = belum ada)
        $today = $lastDay + 1;
        $weekday = $monthStart->copy()->addDays($today - 1)->dayOfWeekIso;
        $weekStart = max($today - ($weekday - 1), 1);
        $weekEnd = min($today + (7 - $weekday), $daysInMonth);
        $weekDays = $weekEnd - $weekStart + 1;
        $weekElapsed = max($lastDay - $weekStart + 1, 0);

        $sum = static fn (string $key, int $fromDay, int $toDay): float => (float) collect($actualByDay)
            ->filter(fn ($row, $day) => $day >= $fromDay && $day <= $toDay)
            ->sum($key);

        $result = ['week' => [
            'label' => self::rangeLabel($monthStart, $weekStart, $weekEnd),
            'days' => $weekDays,
            'days_elapsed' => $weekElapsed,
            'days_left' => $weekDays - $weekElapsed,
        ], 'day' => null];

        foreach (['rm', 'grams'] as $key) {
            $weekTarget = max((float) $target[$key] - $sum($key, 1, $weekStart - 1), 0.0) / ($daysInMonth - $weekStart + 1) * $weekDays;
            $result['week'][$key] = self::metric($weekTarget, $sum($key, $weekStart, $lastDay), $weekElapsed, $weekDays - $weekElapsed, $weekDays);
        }

        if ($lastDay >= 1) {
            $result['day'] = ['label' => $monthStart->copy()->addDays($lastDay - 1)->locale('ms')->translatedFormat('l, d/m/Y')];

            foreach (['rm', 'grams'] as $key) {
                $dayTarget = max((float) $target[$key] - $sum($key, 1, $lastDay - 1), 0.0) / ($daysInMonth - $lastDay + 1);
                $result['day'][$key] = self::metric($dayTarget, $sum($key, $lastDay, $lastDay), 1, 0, 1)
                    + ['today_target' => round(max((float) $target[$key] - $sum($key, 1, $lastDay), 0.0) / ($daysInMonth - $lastDay), 2)];
            }
        }

        return $result;
    }

    private static function rangeLabel(Carbon $monthStart, int $fromDay, int $toDay): string
    {
        return $monthStart->copy()->addDays($fromDay - 1)->format('d/m').' - '.$monthStart->copy()->addDays($toDay - 1)->format('d/m');
    }

    /** @return array<string, float|bool|null> */
    private static function metric(float $target, float $actual, int $elapsed, int $left, int $daysInMonth): array
    {
        $remaining = max($target - $actual, 0.0);
        $runRate = $elapsed > 0 ? $actual / $elapsed : null;
        $forecast = $runRate !== null ? $runRate * $daysInMonth : null;

        return [
            'target' => round($target, 2),
            'actual' => round($actual, 2),
            'pct' => $target > 0 ? round($actual / $target * 100, 1) : null,
            'remaining' => round($remaining, 2),
            'run_rate' => $runRate !== null ? round($runRate, 2) : null,
            // Purata sehari yg diperlukan utk capai sasaran - null bila tiada baki hari (bulan sudah tamat).
            'needed_per_day' => $left > 0 ? round($remaining / $left, 2) : null,
            'forecast' => $forecast !== null ? round($forecast, 2) : null,
            'forecast_pct' => $forecast !== null && $target > 0 ? round($forecast / $target * 100, 1) : null,
            'on_track' => $forecast !== null && $target > 0 ? $forecast >= $target : null,
        ];
    }
}
