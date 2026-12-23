<?php

use App\Http\Controllers\BackOfficeActionsController;
use App\Http\Controllers\BranchDemandEntryController;
use App\Http\Controllers\BranchTargetController;
use App\Http\Controllers\ChecklistBulkController;
use App\Http\Controllers\ChecklistPhotoController;
use App\Http\Controllers\ChecklistToggleController;
use App\Http\Controllers\ClosingWacLimitController;
use App\Http\Controllers\ExpenseClaimController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\HomeStockPiecesController;
use App\Http\Controllers\HomeStockTransferController;
use App\Http\Controllers\HqDirectionAcknowledgeController;
use App\Http\Controllers\JobsheetLookupController;
use App\Http\Controllers\ProductImagesController;
use App\Http\Controllers\RestockAnalysisController;
use App\Http\Controllers\SsoLogoutController;
use App\Http\Controllers\SupplierLookupController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Route::get('/page', function () {
//     // return view('welcome');
//     return Inertia::render('LandingPage/FirstPage');
// });

Route::redirect('/', '/home');

// Single logout utk sistem yg log masuk melalui m9os (rujuk SsoLogoutController) - tanpa 'auth': berfungsi walaupun sesi sudah tamat.
Route::get('/sso/logout', SsoLogoutController::class)->name('sso.logout');

// Permukaan Inertia+Vue+shadcn-vue berasingan drpd Filament, khusus staf cawangan hantar
// Branch Demand (rujuk BranchDemandEntryController) - SENGAJA tiada middleware 'auth', staf
// cawangan tak perlu login, pilih cawangan terus dlm borang (rujuk store_code pd request).
Route::middleware('auth')->group(function () {
    // Ringkasan semalam ikut peranan - halaman pertama selepas log masuk (rujuk HomeController).
    Route::get('/home', HomeController::class)->name('home');

    // Ketua cawangan menanda arahan HQ sebagai "Faham" (rujuk HqDirectionAcknowledgeController).
    Route::post('/hq-directions/{direction}/acknowledge', HqDirectionAcknowledgeController::class)->name('hq-directions.acknowledge');

    // Ketua cawangan menetapkan/mengemas kini sasaran jualan bulan semasa cawangan sendiri (rujuk BranchTargetController).
    Route::post('/branch-targets', BranchTargetController::class)->name('branch-targets.store');
    // Seksyen "Tindakan Stok": approve/received (naikkan status) & reject (batal) transfer - rujuk HomeStockTransferController.
    Route::post('/home/stock-transfers/{transfer}/advance', [HomeStockTransferController::class, 'advance'])->middleware('throttle:60,1')->name('home.stock-transfers.advance');
    Route::post('/home/stock-transfers/{transfer}/receive', [HomeStockTransferController::class, 'receive'])->middleware('throttle:60,1')->name('home.stock-transfers.receive');
    Route::post('/home/stock-transfers/bulk', [HomeStockTransferController::class, 'bulk'])->middleware('throttle:20,1')->name('home.stock-transfers.bulk');
    Route::post('/home/stock-transfers/{transfer}/cancel', [HomeStockTransferController::class, 'cancel'])->middleware('throttle:60,1')->name('home.stock-transfers.cancel');

    // Seksyen "Closing Stok & WAC": ubah had maksimum Total WAC (rujuk ClosingWacLimitController).
    Route::post('/home/closing-wac/limit', ClosingWacLimitController::class)->middleware('throttle:20,1')->name('home.closing-wac.limit');

    // Piece sebuah design (saiz + berat) untuk sheet Request / Order / Transfer - rujuk HomeStockPiecesController.
    Route::get('/home/stock-action/pieces', HomeStockPiecesController::class)->middleware('throttle:60,1')->name('home.stock-action.pieces');

    // Ketua cawangan menanda/menyahtanda item Daily Checklist hari ini (rujuk ChecklistToggleController).
    Route::post('/checklist/{item}', ChecklistToggleController::class)->name('checklist.toggle');
    Route::post('/checklist', ChecklistBulkController::class)->middleware('throttle:30,1')->name('checklist.bulk');
    Route::get('/checklist/photos/{completion}/{index}', ChecklistPhotoController::class)->whereNumber('index')->name('checklist.photo');

    Route::get('/branch-demand', [BranchDemandEntryController::class, 'create'])->name('branch-demand.create');
    Route::get('/branch-demand/current-items', [BranchDemandEntryController::class, 'currentItems'])->name('branch-demand.current-items');
    Route::get('/branch-demand/search', [BranchDemandEntryController::class, 'search'])->name('branch-demand.search');
    Route::get('/branch-demand/product-image', [BranchDemandEntryController::class, 'productImage'])->name('branch-demand.product-image');
    Route::get('/branch-demand/search-website', [BranchDemandEntryController::class, 'searchWebsite'])->name('branch-demand.search-website');
    // throttle: permukaan awam tiada login - had kadar muat naik per-IP elak penyalahgunaan storan.
    Route::post('/branch-demand/upload-image', [BranchDemandEntryController::class, 'uploadImage'])->middleware('throttle:20,1')->name('branch-demand.upload-image');
    Route::post('/branch-demand', [BranchDemandEntryController::class, 'store'])->name('branch-demand.store');

    // Carian item ikut JobSheetNo (jemisys_inventory_mirror) - staf log masuk sahaja (rujuk
    // JobsheetLookupController dokblok), BERBEZA drpd Branch Demand di atas.
    Route::get('/jobsheet-lookup', [JobsheetLookupController::class, 'index'])->name('jobsheet-lookup.index');

    // Back Office Actions - leader BO (manager), ceo & super_admin urus fulfillment_status line
    // permintaan cawangan + cadangan Rearrange/Restock (rujuk BackOfficeActionsController dokblok).
    Route::get('/back-office-actions', [BackOfficeActionsController::class, 'index'])->name('back-office-actions.index');
    Route::post('/back-office-actions', [BackOfficeActionsController::class, 'save'])->name('back-office-actions.save');
    Route::get('/back-office-actions/lines/{line}/candidates', [BackOfficeActionsController::class, 'candidates'])->name('back-office-actions.candidates');
    Route::get('/back-office-actions/restock/suppliers', [BackOfficeActionsController::class, 'restockSuppliers'])->name('back-office-actions.restock.suppliers');
    Route::get('/back-office-actions/restock/latest-sales', [BackOfficeActionsController::class, 'restockLatestSales'])->name('back-office-actions.restock.latest-sales');
    Route::get('/back-office-actions/restock/branch-pieces', [BackOfficeActionsController::class, 'restockBranchPieces'])->name('back-office-actions.restock.branch-pieces');
    Route::get('/back-office-actions/restock/branch-pieces-detail', [BackOfficeActionsController::class, 'restockBranchPiecesDetailed'])->name('back-office-actions.restock.branch-pieces-detail');
    Route::get('/back-office-actions/restock/export', [BackOfficeActionsController::class, 'restockExport'])->name('back-office-actions.restock.export');
    Route::get('/back-office-actions/restock/print', [BackOfficeActionsController::class, 'restockPrint'])->name('back-office-actions.restock.print');
    Route::get('/back-office-actions/preview', [BackOfficeActionsController::class, 'preview'])->name('back-office-actions.preview');

    // Supplier Lookup - sell-through setiap design drpd piece yg diambil dlm tempoh (Total Amik, Sold, Available, %), role sama
    // dgn Back Office Actions (rujuk SupplierLookupController & App\Support\SupplierLookup dokblok).
    Route::get('/supplier-lookup', [SupplierLookupController::class, 'index'])->name('supplier-lookup.index');
    Route::get('/supplier-lookup/design/{code}', [SupplierLookupController::class, 'design'])->where('code', '[^/]+')->name('supplier-lookup.design');
    Route::get('/supplier-lookup/suggestions', [SupplierLookupController::class, 'suggestions'])->middleware('throttle:120,1')->name('supplier-lookup.suggestions');
    Route::get('/supplier-lookup/details', [SupplierLookupController::class, 'details'])->middleware('throttle:240,1')->name('supplier-lookup.details');
    Route::get('/supplier-lookup/export', [SupplierLookupController::class, 'export'])->middleware('throttle:20,1')->name('supplier-lookup.export');
    Route::get('/supplier-lookup/print', [SupplierLookupController::class, 'print'])->middleware('throttle:20,1')->name('supplier-lookup.print');

    // Restock Analysis - gabungan halaman Filament Restock ikut Saiz/Berat/Kategori, ikut kebenaran Shield View:RestockBy*
    // (rujuk RestockAnalysisController dokblok).
    Route::get('/restock-analysis', [RestockAnalysisController::class, 'index'])->name('restock-analysis.index');
    Route::get('/restock-analysis/designs', [RestockAnalysisController::class, 'designs'])->middleware('throttle:120,1')->name('restock-analysis.designs');
    Route::get('/restock-analysis/design', [RestockAnalysisController::class, 'design'])->middleware('throttle:120,1')->name('restock-analysis.design');
    Route::get('/restock-analysis/images', [RestockAnalysisController::class, 'images'])->middleware('throttle:60,1')->name('restock-analysis.images');
    Route::post('/restock-analysis/request', [RestockAnalysisController::class, 'storeRequest'])->middleware('throttle:30,1')->name('restock-analysis.request');
    Route::post('/restock-analysis/transfer', [RestockAnalysisController::class, 'storeTransfer'])->middleware('throttle:30,1')->name('restock-analysis.transfer');

    // Senarai PENUH imej produk (bukan 1 thumbnail sahaja) bagi satu InternalCode - dibuka drpd
    // lajur imej ImageColumn di Filament (rujuk ProductImagesController dokblok).
    Route::get('/product-images/{internalCode}', [ProductImagesController::class, 'show'])->name('product-images.show');

    // Expense Claims - staf FINANCE urus claim BAGI PIHAK claimant (rujuk ExpenseClaimController
    // dokblok), diskop role('finance') - BUKAN lagi ownership Auth::id() (claimant != pencipta).
    Route::get('/claims', [ExpenseClaimController::class, 'index'])->name('expense-claims.index');
    Route::post('/claims', [ExpenseClaimController::class, 'store'])->name('expense-claims.store');
    Route::get('/claims/{claim}', [ExpenseClaimController::class, 'edit'])->name('expense-claims.edit');
    Route::put('/claims/{claim}/details', [ExpenseClaimController::class, 'updateDetails'])->name('expense-claims.update-details');
    Route::post('/claims/{claim}/lines', [ExpenseClaimController::class, 'storeLine'])->name('expense-claims.lines.store');
    Route::put('/claims/lines/{line}', [ExpenseClaimController::class, 'updateLine'])->name('expense-claims.lines.update');
    Route::delete('/claims/lines/{line}', [ExpenseClaimController::class, 'destroyLine'])->name('expense-claims.lines.destroy');
    Route::post('/claims/upload-receipt', [ExpenseClaimController::class, 'uploadReceipt'])->middleware('throttle:20,1')->name('expense-claims.upload-receipt');
    Route::post('/claims/{claim}/submit', [ExpenseClaimController::class, 'submit'])->name('expense-claims.submit');
});

// DEV SAHAJA - pratonton visual resources/views/mcp/authorize.blade.php (skrin kelulusan
// OAuth) tanpa perlu daftar client Passport sebenar/PKCE - data rekaan, klik Authorize/Cancel
// x akan berjaya (client_id palsu), tapi cukup utk semak rupa & interaktiviti.
// if (app()->environment('local')) {
//     Route::get('/_dev/oauth-authorize-preview', function () {
//         return view('mcp.authorize', [
//             'client' => (object) ['id' => 'preview-client-id', 'name' => 'Claude'],
//             'user' => (object) ['email' => 'superadmin@m9.com', 'username' => 'superadmin'],
//             'scopes' => [(object) ['description' => 'Use available MCP functionality.']],
//             'authToken' => 'preview-auth-token',
//         ]);
//     });
// }
