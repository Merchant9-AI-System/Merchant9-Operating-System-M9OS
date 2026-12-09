<?php

namespace App\Support;

use App\Models\InventoryMirror;
use App\Models\Jemisys\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Maklumat paparan sebuah design yang dikongsi Restock Analysis & seksyen "Tindakan Stok" pada /home: gambar, nama ringkas
 * (nickname, jika tiada DiamondDesc) dan nama kategori. Setiap kaedah satu pertanyaan kecil bagi senarai kod yang diberi.
 *
 * Gambar & nama ringkas dicache PER KOD (jarang berubah; query pada jadual cermin yang besar ialah antara yang paling perlahan pada
 * muat semula "Tindakan Stok"). Hanya kod yang belum dicache ditanya; kod tanpa data turut dicache (nilai kosong) supaya tidak ditanya berulang.
 */
class DesignMeta
{
    private const CACHE_MINUTES = 30;

    /**
     * @param  Collection<int, string>  $codes
     * @param  callable(Collection<int, string>): Collection<string, string>  $resolve  kod (trim) => nilai bagi kod yang belum dicache
     * @return Collection<string, string>
     */
    private static function cached(string $kind, Collection $codes, callable $resolve): Collection
    {
        $codes = $codes->map(fn ($c) => trim((string) $c))->filter()->unique()->values();
        $keys = $codes->mapWithKeys(fn (string $code) => [$code => 'design-meta:'.$kind.':v1:'.md5($code)]);
        $hits = Cache::many($keys->values()->all());
        $missing = $codes->filter(fn (string $code) => ! array_key_exists($keys[$code], $hits) || $hits[$keys[$code]] === null)->values();
        $found = $missing->isEmpty() ? collect() : $resolve($missing);

        if ($missing->isNotEmpty()) {
            Cache::putMany($missing->mapWithKeys(fn (string $code) => [$keys[$code] => (string) $found->get($code, '')])->all(), now()->addMinutes(self::CACHE_MINUTES));
        }

        return $codes->mapWithKeys(fn (string $code) => [$code => (string) ($found->get($code) ?? $hits[$keys[$code]] ?? '')])->filter();
    }

    /**
     * @param  Collection<int, string>  $codes
     * @return Collection<string, string> kod (trim) => URL gambar
     */
    public static function images(Collection $codes): Collection
    {
        return self::cached('image', $codes, fn (Collection $missing) => self::queryImages($missing));
    }

    /** @return Collection<string, string> */
    private static function queryImages(Collection $codes): Collection
    {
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
        return self::cached('nickname', $codes, fn (Collection $missing) => self::queryNicknames($missing));
    }

    /** @return Collection<string, string> */
    private static function queryNicknames(Collection $codes): Collection
    {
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
