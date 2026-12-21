<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sejarah had maksimum Total WAC (seksyen "Closing Stok & WAC" pada /home). Hanya ditambah, tak pernah dikemas kini:
     * baris terbaru ialah had semasa; tiada baris = guna config('dashboard.wac.max_total'). Rujuk App\Models\WacLimitRevision.
     */
    public function up(): void
    {
        Schema::create('wac_limit_revisions', function (Blueprint $table) {
            $table->id();
            $table->decimal('old_max_total', 15, 2)->nullable();
            $table->decimal('new_max_total', 15, 2);
            $table->string('remark', 500);
            $table->foreignId('changed_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('changed_by_name')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wac_limit_revisions');
    }
};
