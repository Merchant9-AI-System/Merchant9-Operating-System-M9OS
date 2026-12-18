<?php

namespace App\Console\Commands;

use App\Support\ClosingStockSummary;
use App\Support\WacEstimate;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Cetak ringkasan closing stok setiap holder drpd cermin JEMiSys (rujuk ClosingStockSummary utk peraturan dan had). Baca sahaja.
 */
#[Signature('stock:closing-summary {--wac : Paparkan juga anggaran blok WAC (Own Stock)}')]
#[Description('Ringkasan closing stok setiap holder drpd cermin JEMiSys (tolak SILBAR; HQ tolak BAR dan SPL; SECURITY diabaikan)')]
class ClosingStockSummaryCommand extends Command
{
    public function handle(): int
    {
        $summary = ClosingStockSummary::summarize();
        $fmt = fn (string $v, int $d = 2) => ClosingStockSummary::format($v, $d);

        $this->line('Stok pada segerak terakhir: '.($summary['as_of'] ?? 'tiada data'));
        $this->table(
            ['Holder', 'Piece', 'Berat (g)', 'Cost (RM)', 'Tolak (g)', 'Tolak (RM)'],
            [
                ...array_map(fn (array $h) => [$h['holder'], number_format($h['pieces']), $fmt($h['weight']), $fmt($h['cost']), $fmt($h['excluded_weight']), $fmt($h['excluded_cost'])], $summary['holders']),
                ['JUMLAH', number_format($summary['total']['pieces']), $fmt($summary['total']['weight']), $fmt($summary['total']['cost']), '', ''],
            ],
        );

        foreach ($summary['holders'] as $h) {
            foreach ($h['excluded'] as $e) {
                $this->line("  {$h['holder']} tolak {$e['category']}: {$fmt($e['weight'])} g, {$e['pieces']} piece".($h['holder'] === ClosingStockSummary::HQ ? ", RM{$fmt($e['cost'])}" : ' (Cost kekal)'));
            }
        }

        foreach ($summary['ignored'] as $i) {
            $this->line("  {$i['holder']} diabaikan: {$fmt($i['weight'])} g, RM{$fmt($i['cost'])}, {$i['pieces']} piece");
        }

        if ($this->option('wac')) {
            $this->printWac($summary);
        }

        return self::SUCCESS;
    }

    /** @param  array<string, mixed>  $summary */
    private function printWac(array $summary): void
    {
        $w = WacEstimate::compute($summary);
        $f = fn (string $v) => ClosingStockSummary::format($v);

        $this->newLine();
        $this->line('WAC (Own Stock) - stok semasa cermin; Purchase = angka finance hingga '.$w['purchase_as_of'].' + JEMiSys TblJobSheet '.$w['delta_from'].' hingga '.$w['delta_to']);
        $this->table(['Baris', 'Berat (g)', 'RM'], [
            ['2025 (Excel)', $f($w['opening']['weight']), $f($w['opening']['cost'])],
            ['Purchase jewellery hingga '.$w['purchase_as_of'].' (finance)', $f($w['purchase_excel']['weight']), $f($w['purchase_excel']['cost'])],
            ['Purchase jewellery selepas itu ('.$w['delta_jobsheets'].' jobsheet, JEMiSys)', $f($w['purchase_delta']['weight']), $f($w['purchase_delta']['cost'])],
            ['Pool', $f($w['pool']['weight']), $f($w['pool']['cost'])],
            ['Average price (RM/g)', '', $f($w['average_price'])],
            ['WAC = '.$f($w['stock_weight']).' g x Average price', $f($w['stock_weight']), $f($w['wac'])],
            ['Non Weight', '', $f($w['non_weight'])],
            ['Total Closing', '', $f($w['total_closing'])],
            ['Had Total WAC', '', $f($w['max_total'])],
            [bccomp($w['over_limit_by'], '0', 2) > 0 ? 'Melebihi had' : 'Ruang bawah had', '', $f(ltrim($w['over_limit_by'], '-'))],
            ['Berat stok maksimum pada had', $f($w['max_stock_weight']), ''],
        ]);
        foreach ($w['purchase_detail'] as $class => $p) {
            $this->line(sprintf('  Purchase %-12s %4d jobsheet  %s g  RM%s', $class, $p['jobsheets'], $f($p['weight']), $f($p['cost'])));
        }
        $this->line('  Gold Bar dan C9 tidak masuk pool; "labour_only" (upah sahaja, kos emas belum masuk) ditunda. Berat stok termasuk consignment (cermin tiada bendera).');
    }
}
