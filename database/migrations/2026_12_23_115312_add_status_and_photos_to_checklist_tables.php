<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Semakan pagi: setiap item ditanda OK atau ADA ISU dengan remark (wajib bila ada isu); item tertentu boleh
     * dilampirkan gambar (cth. stock take). `photos` = senarai path pd disk `local` (peribadi).
     */
    public function up(): void
    {
        Schema::table('checklist_items', function (Blueprint $table) {
            $table->boolean('allows_photo')->default(false)->after('store_codes');
        });

        Schema::table('checklist_completions', function (Blueprint $table) {
            $table->string('status', 10)->default('ok')->after('date');
            $table->text('remark')->nullable()->after('status');
            $table->json('photos')->nullable()->after('remark');
        });
    }

    public function down(): void
    {
        Schema::table('checklist_completions', function (Blueprint $table) {
            $table->dropColumn(['status', 'remark', 'photos']);
        });

        Schema::table('checklist_items', function (Blueprint $table) {
            $table->dropColumn('allows_photo');
        });
    }
};
