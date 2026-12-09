<?php

namespace App\Console\Commands;

use App\Support\HomeSummary\StockSnapshotter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

#[Signature('stock:snapshot {--backfill=0 : Bina anggaran jumlah syarikat bagi N hari lepas (hari yang belum ada snapshot sebenar)}')]
#[Description('Simpan snapshot stok emas (gram) setiap cawangan utk carta "Jualan vs Stok Harian"; pilihan --backfill utk mengisi sejarah')]
class SnapshotDailyStock extends Command
{
    public function handle(): int
    {
        $yesterday = Carbon::now('Asia/Kuala_Lumpur')->startOfDay()->subDay();

        $stores = StockSnapshotter::capture($yesterday);
        $this->line(sprintf('Snapshot %s: %d baris (cawangan + transit).', $yesterday->toDateString(), $stores));

        $days = max((int) $this->option('backfill'), 0);

        if ($days > 0) {
            $written = StockSnapshotter::backfill($yesterday->copy()->subDays($days), $yesterday->copy()->subDay());
            $this->line(sprintf('Anggaran sejarah: %d hari ditulis.', $written));
        }

        return self::SUCCESS;
    }
}
