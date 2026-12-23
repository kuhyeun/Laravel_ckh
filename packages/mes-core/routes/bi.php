<?php

use Illuminate\Support\Facades\Route;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Bi\Controllers\BiStatusController;

// 경영분석 ( BI 모듈 ) 데이터 엔드포인트 — 조회 전용 · 페이지 렌더는 제네릭 라우터( url_path → page_component )

Route::prefix('bi')->name('bi.')->middleware([UserAuth::class])->group(function() {

    // 판매현황 ( Bi/SalesStatus · 15001 )
    Route::prefix('sales')->name('sales.')->middleware(MenuAuth::class . ':Bi/SalesStatus,can_read')->group(function() {
        Route::get('/data', [BiStatusController::class, 'salesData'])->name('data');
        Route::get('/formData', [BiStatusController::class, 'salesForm'])->name('formData');
    });

    // 구매현황 ( Bi/PurchaseStatus · 15002 )
    Route::prefix('purchase')->name('purchase.')->middleware(MenuAuth::class . ':Bi/PurchaseStatus,can_read')->group(function() {
        Route::get('/data', [BiStatusController::class, 'purchaseData'])->name('data');
        Route::get('/formData', [BiStatusController::class, 'purchaseForm'])->name('formData');
    });
});
