<?php

namespace App\Http\Controllers;

use App\Models\ChecklistCompletion;
use App\Models\ChecklistItem;
use App\Support\HomeSummary\BranchSection;
use App\Support\HomeSummary\HomeLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * POST /checklist (body: items[] = id) - simpan serentak item yg DIPILIH ketua cawangan sebagai "OK" utk HARI INI.
 * Item yg sudah disemak hari ini tidak diubah (status/remark/gambar kekal); item tidak aktif / bukan utk cawangan
 * ini diabaikan.
 */
class ChecklistBulkController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless(HomeLayout::has($user, 'checklist'), 403);

        $store = BranchSection::storeOf($user);

        abort_if($store === '', 403);

        $ids = $request->validate([
            'items' => ['required', 'array', 'max:100'],
            'items.*' => ['integer'],
        ])['items'];

        $now = Carbon::now('Asia/Kuala_Lumpur');

        ChecklistItem::query()->active()->whereKey($ids)->get()
            ->filter(fn (ChecklistItem $item) => $item->appliesToStore($store))
            ->each(fn (ChecklistItem $item) => ChecklistCompletion::query()->firstOrCreate(
                ['checklist_item_id' => $item->id, 'store_code' => $store, 'date' => $now->toDateString()],
                ['status' => 'ok', 'completed_by_id' => $user->id, 'completed_by_name' => $user->name, 'completed_at' => $now],
            ));

        return back();
    }
}
