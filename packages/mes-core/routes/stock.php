<?php

use Illuminate\Support\Facades\Route;
use MesCore\Stock\Controllers\StockController;
use MesCore\Stock\Controllers\StockProcessController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Stock\Middleware\ItemScope;

// 재고 ( 자재관리 모듈 — config('mes.modules') 의 Material ) 엔드포인트
//   재고를 바꾸는 API 는 각 처리 화면 메뉴 권한 아래에 둔다 — 모두 StockService 를 거친다
//   재고현황 · 재고조정 · 기타출고는 자재만( ItemScope:MATERIAL ) — 제품은 제품관리( routes/product.php ) / 창고이동은 자재 · 제품 같이

Route::prefix('stock')->name('stock.')->middleware([UserAuth::class])->group(function() {

    // LOT 재고현황 ( Stock/StockStatus )
    Route::middleware([MenuAuth::class . ':Stock/StockStatus,can_read', ItemScope::class . ':MATERIAL'])->group(function() {
        Route::get('/list', [StockController::class, 'list'])->name('list');
        Route::get('/history', [StockController::class, 'history'])->name('history');
        Route::get('/warehouses', [StockController::class, 'warehouses'])->name('warehouses');
    });

    // LOT 표시 번호 ( 11-24 · docs/LOT표시번호-설계.md ) — 재고관리 · 제품재고 · 물품표 · 현품표 권한으로 ( 컨트롤러가 검사 )
    Route::get('/lot/{lotIdx}', [\MesCore\Stock\Controllers\LotTitleController::class, 'show'])->whereNumber('lotIdx')->name('lot.show');
    Route::post('/lot/title', [\MesCore\Stock\Controllers\LotTitleController::class, 'save'])->name('lot.title');
    Route::get('/lot/{lotIdx}/history', [\MesCore\Stock\Controllers\LotTitleController::class, 'history'])->whereNumber('lotIdx')->name('lot.history');   // LOT 이력 창 ( 인쇄 · 번호 변경 — 11-25 )

    // 잔고 한 행 ( 이동 · 조정 창 ) — 재고현황 · 창고이동 · 재고조정 어느 쪽 권한으로도 ( 컨트롤러가 검사 )
    Route::get('/balance/{balanceIdx}', [StockController::class, 'balance'])->whereNumber('balanceIdx')->name('balance');
    Route::get('/balances', [StockController::class, 'balances'])->name('balances');   // 여러 행 ( 여러 LOT 창고이동 창 · 11-27 )

    // 창고이동 ( 11-27 — 창고이동 메뉴 없앰 ) : 재고관리 · 제품재고의 LOT 에서 · 권한 = 옮기는 품목의 재고 화면 쓰기 ( 컨트롤러가 검사 — 자재 = 재고관리 · 제품 = 제품재고 )
    //   이력 · 취소 화면은 없다 ( 이동 기록은 LOT 입출고 이력에 남는다 · 잘못 옮기면 다시 옮긴다 )
    Route::prefix('move')->name('move.')->group(function() {
        Route::post('/save', [StockProcessController::class, 'move'])->name('save');
        Route::post('/saveMany', [StockProcessController::class, 'moveMany'])->name('saveMany');   // 여러 LOT 한꺼번에 ( 11-27 )
    });

    // 재고조정 ( Stock/StockAdjust — 관리자에게만 메뉴 권한을 연다 )
    Route::prefix('adjust')->name('adjust.')->middleware(ItemScope::class . ':MATERIAL')->group(function() {
        Route::middleware(MenuAuth::class . ':Stock/StockAdjust,can_read')->group(function() {
            Route::get('/list', [StockProcessController::class, 'adjustList'])->name('list');
            Route::get('/reasons', [StockProcessController::class, 'reasons'])->name('reasons');
        });
        Route::middleware(MenuAuth::class . ':Stock/StockAdjust,can_write')->group(function() {
            Route::post('/save', [StockProcessController::class, 'adjust'])->name('save');
            Route::get('/itemLots', [StockProcessController::class, 'adjustItemLots'])->name('itemLots');   // 재고조정 창 — 품목의 LOT 재고 ( 11-25 )
            Route::post('/lotChange', [StockProcessController::class, 'lotChange'])->name('lotChange');     // LOT 전환 · 분리 · 합치기 ( 11-25 )
            Route::post('/cancel/{txnIdx}', [StockProcessController::class, 'adjustCancel'])->whereNumber('txnIdx')->name('cancel');
            Route::post('/editDate', [StockProcessController::class, 'adjustEditDate'])->name('editDate');   // 조정일시만 수정 ( 11-25 )
        });
    });

    // 절단관리 ( Stock/StockCut · 12-02 · 기능 스위치 feature.cutting — 메뉴 3013 ) — 자재 LOT 를 잘라 결과 LOT 들로 ( StockCutService )
    Route::prefix('cut')->name('cut.')->group(function() {
        Route::middleware(MenuAuth::class . ':Stock/StockCut,can_read')->group(function() {
            Route::get('/list', [\MesCore\Stock\Controllers\StockCutController::class, 'list'])->name('list');
            Route::get('/formData', [\MesCore\Stock\Controllers\StockCutController::class, 'formData'])->name('formData');
        });
        Route::middleware(MenuAuth::class . ':Stock/StockCut,can_write')->group(function() {
            Route::get('/lots', [\MesCore\Stock\Controllers\StockCutController::class, 'lots'])->name('lots');
            Route::post('/save', [\MesCore\Stock\Controllers\StockCutController::class, 'save'])->name('save');
        });
        Route::post('/cancel/{txnIdx}', [\MesCore\Stock\Controllers\StockCutController::class, 'cancel'])->whereNumber('txnIdx')
            ->middleware(MenuAuth::class . ':Stock/StockCut,can_delete')->name('cancel');
    });

    // 기타출고 ( 재고관리 LOT 창의 [출고] — 권한 = 출고관리 Production/MaterialIssue ) · 이력은 출고관리의 [기타출고] 탭
    Route::prefix('misc')->name('misc.')->middleware(ItemScope::class . ':MATERIAL')->group(function() {
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_read')->group(function() {
            Route::get('/list', [StockProcessController::class, 'miscList'])->name('list');
            Route::get('/workOrders', [StockProcessController::class, 'workOrders'])->name('workOrders');
        });
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_write')->group(function() {
            Route::get('/itemLots', [StockProcessController::class, 'adjustItemLots'])->name('itemLots');   // [+ 기타출고] 창 — 품목의 LOT 재고 ( 12-16 )
            Route::post('/save', [StockProcessController::class, 'miscOut'])->name('save');
            Route::post('/saveMany', [StockProcessController::class, 'miscOutMany'])->name('saveMany');   // 여러 LOT 한꺼번에 ( 12-16 )
            Route::post('/cancel/{txnIdx}', [StockProcessController::class, 'miscCancel'])->whereNumber('txnIdx')->name('cancel');
            Route::post('/editDate', [StockProcessController::class, 'miscEditDate'])->name('editDate');   // 출고일시만 수정 ( 11-25 )
        });
    });
});
