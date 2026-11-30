<?php

namespace App\Http\Controllers;

use App\Support\DesignPieces;
use App\Support\HomeSummary\HomeLayout;
use App\Support\RestockSuggester;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * GET /home/stock-action/pieces?code=&store=&stores[]= - data piece sebuah design untuk sheet Request / Order / Transfer pada seksyen "Tindakan Stok"
 * (dimuat bila sheet dibuka; rujuk DesignPieces). `store` = cawangan pengguna bertindak; `stores` = cawangan yang piece bebasnya diperlukan
 * (cawangan asal bagi Request; cawangan sendiri bagi Transfer). Modul mesti dipasang dan pengguna ada kebenaran melihat Restock.
 */
class HomeStockPiecesController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(HomeLayout::has($user, 'stock_action') && ($user->isSuperAdmin() || $user->can('View:RestockByCategory')), 403);

        $validator = Validator::make($request->query(), [
            'code' => ['required', 'string', 'max:20'],
            'store' => ['required', 'string', 'max:20'],
            'stores' => ['nullable', 'array', 'max:12'],
            'stores.*' => ['string', 'max:20'],
        ]);

        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422);
        }

        $code = trim((string) $request->query('code'));
        $store = trim((string) $request->query('store'));
        $stores = array_values(array_filter((array) $request->query('stores', []), fn ($s) => RestockSuggester::isBranch($s)));

        return response()->json([
            'own_sizes' => DesignPieces::soldSizes($code, $store),
            'active_sizes' => DesignPieces::activeSizes($code, $store),
            'pieces' => (object) DesignPieces::freeAt($code, $stores),
        ]);
    }
}
