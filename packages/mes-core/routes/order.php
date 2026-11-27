<?php

use Illuminate\Support\Facades\Route;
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
        });

        Route::middleware($write)->group(function() {
            Route::post('/save', [SalesOrderController::class, 'save'])->name('save');
            Route::post('/status', [SalesOrderController::class, 'status'])->name('status');
            Route::post('/editDate', [SalesOrderController::class, 'editDate'])->name('editDate');   // 완료 수주의 날짜만 ( 11-25 )
        });

        Route::middleware($delete)->group(function() {
            Route::post('/delete', [SalesOrderController::class, 'delete'])->name('del');
        });
    });

    // 수주진행관리 ( Order/SalesProgress · 2002 ) — 조회만
    Route::prefix('progress')->name('progress.')->middleware(MenuAuth::class . ':Order/SalesProgress,can_read')->group(function() {
        Route::get('/list', [SalesProgressController::class, 'list'])->name('list');
        Route::get('/formData', [SalesProgressController::class, 'formData'])->name('formData');
        Route::get('/detail/{lineIdx}', [SalesProgressController::class, 'detail'])->whereNumber('lineIdx')->name('detail');
        Route::get('/routingCompare/{lineIdx}', [SalesProgressController::class, 'routingCompare'])->whereNumber('lineIdx')->name('routingCompare');
    });
});
