<?php

namespace Database\Seeders;

use App\Models\ChecklistItem;
use Illuminate\Database\Seeder;

/**
 * Item asas semakan pagi cawangan. Selamat dijalankan berulang: item yg tajuknya sudah wujud tidak diubah, jadi
 * suntingan admin (CEO / super_admin) kekal.
 */
class ChecklistItemSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            ['Peralatan / Utiliti', 'Kalau ada isu, wajib tulis remark.', false],
            ['Attendance', 'Kehadiran staf hari ini.', false],
            ['Keselamatan', 'CCTV, guard, pemadam api.', false],
            ['Stock Take', 'Boleh lampirkan gambar.', true],
            ['Wangian', null, false],
            ['Produk Display', null, false],
            ['Barang Siap', 'Repair, postage, tempahan.', false],
            ['Target Harian', 'Target harian, aktiviti dan produk.', false],
        ];

        foreach ($items as $index => [$title, $description, $allowsPhoto]) {
            ChecklistItem::query()->firstOrCreate(['title' => $title], [
                'description' => $description,
                'allows_photo' => $allowsPhoto,
                'sort_order' => $index + 1,
                'is_active' => true,
            ]);
        }
    }
}
