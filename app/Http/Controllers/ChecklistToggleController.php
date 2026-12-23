<?php

namespace App\Http\Controllers;

use App\Models\ChecklistCompletion;
use App\Models\ChecklistItem;
use App\Support\HomeSummary\BranchSection;
use App\Support\HomeSummary\HomeLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * POST /checklist/{item} - ketua cawangan menyemak item Daily Checklist HARI INI (hari Malaysia) bagi CAWANGAN
 * SENDIRI: done = true|false, status = ok|issue (remark WAJIB bila issue), remark, photos[] (hanya item yg
 * membenarkan gambar), remove_photos[] (indeks). `done` eksplisit (bukan "flip") supaya klik berganda selamat;
 * done=false membuang semakan hari ini berserta gambarnya. Hanya item aktif yg terpakai utk cawangan itu.
 */
class ChecklistToggleController extends Controller
{
    public const MAX_PHOTOS = 5;

    public function __invoke(Request $request, ChecklistItem $item): RedirectResponse
    {
        $user = $request->user();

        // Modul mesti dipasang utk peranan pengguna (susun atur /home - HomeLayout), bukan sekadar nama peranan.
        abort_unless(HomeLayout::has($user, 'checklist'), 403);

        $store = BranchSection::storeOf($user);

        abort_if($store === '', 403);
        abort_unless($item->is_active && $item->appliesToStore($store), 404);

        $data = $request->validate([
            'done' => ['required', 'boolean'],
            'status' => ['sometimes', Rule::in(['ok', 'issue'])],
            'remark' => ['nullable', 'string', 'max:1000', 'required_if:status,issue'],
            'photos' => ['nullable', 'array', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:8192'],
            'remove_photos' => ['nullable', 'array'],
            'remove_photos.*' => ['integer', 'min:0'],
        ], ['remark.required_if' => 'Sila tulis remark untuk isu ini.']);

        $now = Carbon::now('Asia/Kuala_Lumpur');
        $key = ['checklist_item_id' => $item->id, 'store_code' => $store, 'date' => $now->toDateString()];
        $completion = ChecklistCompletion::query()->where($key)->first();

        if (! $data['done']) {
            if ($completion) {
                Storage::disk('local')->delete($completion->photos ?? []);
                $completion->delete();
            }

            return back();
        }

        $uploads = $item->allows_photo ? $request->file('photos', []) : [];
        $existing = $completion?->photos ?? [];
        $removed = array_intersect_key($existing, array_flip($data['remove_photos'] ?? []));
        $kept = array_values(array_diff_key($existing, $removed));

        if (count($kept) + count($uploads) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'Maksimum '.self::MAX_PHOTOS.' gambar bagi setiap item.']);
        }

        foreach ($uploads as $upload) {
            $kept[] = $upload->store('checklist-photos/'.$now->format('Y-m'), 'local');
        }

        Storage::disk('local')->delete(array_values($removed));

        // Waktu "siap" ialah semakan PERTAMA hari itu; suntingan remark/gambar selepas itu tidak mengubahnya.
        ($completion ?? new ChecklistCompletion($key + ['completed_at' => $now]))->fill([
            'status' => $data['status'] ?? $completion?->status ?? 'ok',
            'remark' => array_key_exists('remark', $data) ? $data['remark'] : $completion?->remark,
            'photos' => $kept === [] ? null : $kept,
            'completed_by_id' => $user->id,
            'completed_by_name' => $user->name,
        ])->save();

        return back();
    }
}
