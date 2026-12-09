<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TransferEvidence::received() (seksyen "Tindakan Stok" di /home) whereIn(InternalCode) + whereNotNull(ReceivedDate) + ReceivedDate >= ...
 * dan memilih StoreCode (+ VendorCode melalui realVendor()). Tiada index sedia ada bermula dgn InternalCode + ReceivedDate, jadi MySQL
 * kena baca baris sebenar utk tiap kod (~2.7s diukur utk ~140 kod). Index "covering" ini menjawab query drpd index sahaja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jemisys_inventory_mirror', function (Blueprint $table) {
            $table->index(['InternalCode', 'ReceivedDate', 'StoreCode', 'VendorCode'], 'idx_mirror_transfer_evidence_covering');
        });
    }

    public function down(): void
    {
        Schema::table('jemisys_inventory_mirror', function (Blueprint $table) {
            $table->dropIndex('idx_mirror_transfer_evidence_covering');
        });
    }
};
