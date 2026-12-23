<?php

namespace App\Http\Controllers;

use App\Models\ChecklistCompletion;
use App\Support\HomeSummary\BranchSection;
use App\Support\HomeSummary\HomeLayout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /checklist/photos/{completion}/{index} - gambar semakan (disk peribadi). Dibenarkan: ketua cawangan utk
 * cawangan sendiri, atau pengguna yg boleh mengurus templat Daily Checklist (ViewAny:ChecklistItem).
 */
class ChecklistPhotoController extends Controller
{
    public function __invoke(Request $request, ChecklistCompletion $completion, int $index): StreamedResponse
    {
        $user = $request->user();
        $ownStore = HomeLayout::has($user, 'checklist')
            && strtoupper(trim($completion->store_code)) === strtoupper(trim(BranchSection::storeOf($user)));

        abort_unless($ownStore || $user->can('ViewAny:ChecklistItem'), 403);

        $path = $completion->photos[$index] ?? null;

        abort_unless($path !== null && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: ['Cache-Control' => 'private, max-age=86400']);
    }
}
