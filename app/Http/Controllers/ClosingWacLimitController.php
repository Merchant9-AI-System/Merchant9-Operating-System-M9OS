<?php

namespace App\Http\Controllers;

use App\Models\WacLimitRevision;
use App\Support\HomeSummary\ClosingWacFeed;
use App\Support\HomeSummary\HomeLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * POST /home/closing-wac/limit - ubah had maksimum Total WAC pada seksyen "Closing Stok & WAC" (CEO dan head finance; modul mesti dipasang untuk
 * pengguna). Setiap perubahan direkod dalam sejarah (WacLimitRevision) dengan catatan wajib dan nama pengubah. Cache seksyen dibuang supaya
 * paparan seterusnya (bar had, berat maksimum, kekurangan, lencana) dikira semula berdasarkan had baharu.
 */
class ClosingWacLimitController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless(HomeLayout::has($user, 'closing_wac'), 403);

        $data = $request->validate([
            'max_total' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'remark' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'max_total.required' => 'Isi had maksimum (RM).',
            'max_total.numeric' => 'Had mesti nombor.',
            'max_total.gt' => 'Had mesti lebih daripada RM0.',
            'remark.required' => 'Catatan wajib diisi.',
            'remark.min' => 'Catatan terlalu pendek.',
        ]);

        if (round((float) $data['max_total'], 2) === round((float) WacLimitRevision::currentMaxTotal(), 2)) {
            throw ValidationException::withMessages(['max_total' => 'Had ini sama dengan had semasa.']);
        }

        WacLimitRevision::record((float) $data['max_total'], $data['remark'], $user);
        Cache::forget(ClosingWacFeed::CACHE_KEY);

        return back()->with('success', 'Had Total WAC dikemas kini.');
    }
}
