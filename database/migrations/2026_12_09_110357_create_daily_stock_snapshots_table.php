<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sejarah stok harian (berat emas, gram) utk carta "Jualan vs Stok Harian" di /home. Cermin JEMiSys hanya menyimpan stok SEMASA, jadi
 * setiap hari satu snapshot disimpan per cawangan (store_code; 'TRANSIT' = barang dalam perjalanan). Sejarah sebelum snapshot pertama
 * dianggar daripada tarikh keping (jumlah syarikat sahaja: store_code 'ALL', is_estimate = true).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_stock_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('snapshot_date');
            $table->string('store_code', 20);
            $table->decimal('weight_g', 14, 2)->default(0);
            $table->unsignedInteger('pieces')->default(0);
            $table->boolean('is_estimate')->default(false);
            $table->timestamps();

            $table->unique(['snapshot_date', 'store_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_stock_snapshots');
    }
};
