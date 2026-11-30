<?php

namespace App\Support;

use App\Models\InventoryMirror;
use App\Models\Jemisys\Category;
use Illuminate\Support\Collection;

/**
 * Maklumat paparan sebuah design yang dikongsi Restock Analysis & seksyen "Tindakan Stok" pada /home: gambar, nama ringkas
 * (nickname, jika tiada DiamondDesc) dan nama kategori. Setiap kaedah satu pertanyaan kecil bagi senarai kod yang diberi.
 */
class DesignMeta
{
    /**
     * @param  Collection<int, string>  $codes
     * @return Collection<string, string> kod (trim) => URL gambar
     */
    public static function images(Collection $codes): Collection
    {
        if ($codes->isEmpty()) {
            return collect();
        }

        return InventoryMirror::query()
            ->whereIn('InternalCode', $codes->unique()->values())
            ->whereNotNull('image_url')
            ->where('image_url', '!=', '')
            ->groupBy('InternalCode')
            ->selectRaw('InternalCode, MAX(image_url) as image_url')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [trim((string) $row->InternalCode) => $row->image_url]);
    }

    /**
     * Nama ringkas: nickname (merchant9.com / warisan keluarga) dahulu, jika tiada guna DiamondDesc (perihalan JEMiSys).
     *
     * @param  Collection<int, string>  $codes
     * @return Collection<string, string> kod (trim) => nama
     */
    public static function nicknames(Collection $codes): Collection
    {
        if ($codes->isEmpty()) {
            return collect();
        }

        return InventoryMirror::query()
            ->whereIn('InternalCode', $codes->unique()->values())
            ->groupBy('InternalCode')
            ->selectRaw('InternalCode, MAX(nickname) as nickname, MAX(DiamondDesc) as diamond_desc')
            ->toBase()
            ->get()
            ->mapWithKeys(fn ($row) => [trim((string) $row->InternalCode) => trim((string) $row->nickname) ?: trim((string) $row->diamond_desc)])
            ->filter();
    }

    /** @return Collection<string, string> kod kategori (trim) => nama */
    public static function categoryNames(): Collection
    {
        return Category::query()->get()->mapWithKeys(fn ($c) => [trim((string) $c->CategoryCode) => trim((string) $c->Description)]);
    }
}
