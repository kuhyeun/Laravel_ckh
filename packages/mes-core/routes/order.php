<?php

use Illuminate\Support\Facades\Route;
use MesCore\Order\Controllers\RepairOrderController;
use MesCore\Order\Controllers\RepairStockController;
use MesCore\Order\Controllers\SalesOrderController;
use MesCore\Order\Controllers\SalesProgressController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 수주관리 ( Order 모듈 ) 데이터 엔드포인트 — config('mes.modules') 에 Order 가 있을 때만 등록
//   페이지 렌더는 제네릭 라우터( url_path → page_component )
//   권한 : 조회 can_read / 등록 · 수정 · 마감 · 다시 열기 can_write / 삭제( 아래 단계가 있으면 취소 ) can_delete

Route::prefix('order')->name('order.')->middleware([UserAuth::class])->group(function() {

    // 수주관리 ( Order/SalesOrderManage )
    Route::prefix('sales')->name('sales.')->group(function() {
        $read   = MenuAuth::class . ':Order/SalesOrderManage,can_read';
        $write  = MenuAuth::class . ':Order/SalesOrderManage,can_write';
        $delete = MenuAuth::class . ':Order/SalesOrderManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [SalesOrderController::class, 'list'])->name('list');
            Route::get('/show/{orderIdx}', [SalesOrderController::class, 'show'])->whereNumber('orderIdx')->name('show');
            Route::get('/formData', [SalesOrderController::class, 'formData'])->name('formData');
            Route::get('/itemRouting/{itemIdx}', [SalesOrderController::class, 'itemRouting'])->whereNumber('itemIdx')->name('itemRouting');
            Route::get('/itemBom/{itemIdx}', [SalesOrderController::class, 'itemBom'])->whereNumber('itemIdx')->name('itemBom');
            // 세트 구성품 ( 11-27 · 세트를 고르면 구성품 줄로 펼친다 )
            Route::get('/setItems/{itemIdx}', [\MesCore\Config\Controllers\ItemController::class, 'setItems'])->whereNumber('itemIdx')->name('setItems');
            // 수주 품목 도면 ( 12-01 ) — 그 품목의 도면 버전 목록 ( 도면 버전 관리와 같은 데이터 · 파일은 공용 첨부 API )
            Route::get('/drawings/{itemIdx}', [\MesCore\Document\Controllers\DrawingController::class, 'versions'])->whereNumber('itemIdx')->name('drawings');
        });

        Route::middleware($write)->group(function() {
            Route::post('/save', [SalesOrderController::class, 'save'])->name('save');
            Route::post('/requestApproval', [SalesOrderController::class, 'requestApproval'])->name('requestApproval');   // 결재 요청 ( 12-21 · 승인 · 반려는 결재함 )
            Route::post('/recallApproval', [SalesOrderController::class, 'recallApproval'])->name('recallApproval');     // 회수
            Route::post('/status', [SalesOrderController::class, 'status'])->name('status');
            Route::post('/editDate', [SalesOrderController::class, 'editDate'])->name('editDate');   // 완료 수주의 날짜만 ( 11-25 )
            Route::post('/drawingSave', [SalesOrderController::class, 'drawingSave'])->name('drawingSave');   // 수주 화면의 [+ 새 버전] ( 12-01 · 새로 등록만 )
        });

        Route::middleware($delete)->group(function() {
            Route::post('/delete', [SalesOrderController::class, 'delete'])->name('del');
        });
    });

    // 현물수정관리 ( Order/RepairOrderManage · 2005 · 12-09 )
    Route::prefix('repair')->name('repair.')->controller(RepairOrderController::class)->group(function() {
        Route::middleware(MenuAuth::class . ':Order/RepairOrderManage,can_read')->group(function() {
            Route::get('/list', 'list')->name('list');
            Route::get('/show/{orderIdx}', 'show')->whereNumber('orderIdx')->name('show');
            Route::get('/formData', 'formData')->name('formData');
            Route::get('/itemRouting/{itemIdx}', 'itemRouting')->whereNumber('itemIdx')->name('itemRouting');
        });
        Route::middleware(MenuAuth::class . ':Order/RepairOrderManage,can_write')->group(function() {
            Route::post('/save', 'save')->name('save');
            Route::post('/status', 'status')->name('status');
        });
        Route::post('/delete', 'delete')->middleware(MenuAuth::class . ':Order/RepairOrderManage,can_delete')->name('del');
    });

    // 현물수정관리 [현물 입고] 탭 ( 12-09 · 2단계 ) — 제품 재고 → 현물품 · 돌아온 출하품 → 현물품
    Route::prefix('repair/stock')->name('repair.stock.')->controller(RepairStockController::class)->group(function() {
        Route::middleware(MenuAuth::class . ':Order/RepairOrderManage,can_read')->group(function() {
            Route::get('/formData', 'formData')->name('formData');
            Route::get('/list', 'list')->name('list');
            Route::get('/lots', 'stockLots')->name('lots');
            Route::get('/shipped', 'shipped')->name('shipped');
            Route::get('/orderLines', 'orderLines')->name('orderLines');   // 연결할 현물수정 수주 줄 ( 12-15 )
            Route::get('/links', 'links')->name('links');
            Route::get('/receiptLines', 'receiptLines')->name('receiptLines');   // 수주 줄에 연결할 현물 입고 줄 ( 12-15 · 수주 쪽 [연결] )
            Route::get('/orderLinks', 'orderLinks')->name('orderLinks');         // 수주 줄 하나의 연결들
        });
        Route::middleware(MenuAuth::class . ':Order/RepairOrderManage,can_write')->group(function() {
            Route::post('/save', 'save')->name('save');
            Route::post('/cancel', 'cancel')->name('cancel');
            Route::post('/link', 'link')->name('link');         // [연결] ( 12-15 )
            Route::post('/unlink', 'unlink')->name('unlink');   // [연결 해제]
        });
    });

    // 수주진행관리 ( Order/SalesProgress · 2002 ) — 조회만
    Route::prefix('progress')->name('progress.')->middleware(MenuAuth::class . ':Order/SalesProgress,can_read')->group(function() {
        Route::get('/list', [SalesProgressController::class, 'list'])->name('list');
        Route::get('/formData', [SalesProgressController::class, 'formData'])->name('formData');
        Route::get('/detail/{lineIdx}', [SalesProgressController::class, 'detail'])->whereNumber('lineIdx')->name('detail');
        Route::get('/routingCompare/{lineIdx}', [SalesProgressController::class, 'routingCompare'])->whereNumber('lineIdx')->name('routingCompare');
    });

    // 수주이력관리 ( Order/SalesHistory · 2003 · 11-30 ) — 조회만 ( 변경 이력 · 흐름 )
    Route::prefix('history')->name('history.')->middleware(MenuAuth::class . ':Order/SalesHistory,can_read')->group(function() {
        Route::get('/list', [\MesCore\Order\Controllers\SalesHistoryController::class, 'historyList'])->name('list');
        Route::get('/formData', [\MesCore\Order\Controllers\SalesHistoryController::class, 'formData'])->name('formData');
        Route::get('/detail/{orderIdx}', [\MesCore\Order\Controllers\SalesHistoryController::class, 'historyDetail'])->whereNumber('orderIdx')->name('detail');
    });

    // 수주 금액관리 ( Order/SalesAmount · 2004 · 11-30 ) — 조회만 ( 수주 · 출하 · 명세서 금액 · 차이 )
    Route::prefix('amount')->name('amount.')->middleware(MenuAuth::class . ':Order/SalesAmount,can_read')->group(function() {
        Route::get('/list', [\MesCore\Order\Controllers\SalesAmountController::class, 'amountList'])->name('list');
        Route::get('/formData', [\MesCore\Order\Controllers\SalesAmountController::class, 'formData'])->name('formData');
    });
});
