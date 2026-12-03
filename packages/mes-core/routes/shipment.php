<?php

use Illuminate\Support\Facades\Route;
use MesCore\Shipment\Controllers\ShipmentController;
use MesCore\Shipment\Controllers\ShipmentHistoryController;
use MesCore\Shipment\Controllers\InvoiceController;
use MesCore\Shipment\Controllers\ClaimController;
use MesCore\Shipment\Controllers\ShipmentTagController;
use MesCore\Shipment\Controllers\LotTraceController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 출하 ( config('mes.modules') 의 Shipment ) 엔드포인트 — docs/screens/60-출하.md
//   권한 : 조회 can_read / 출하대기 저장 · 결재 요청 · 출하처리 can_write / 승인 · 반려 · 취소 can_delete ( 승인 = 관리자급 — §6-4 )

Route::prefix('shipment')->name('shipment.')->middleware([UserAuth::class])->group(function() {

    // 출하관리 ( Shipment/ShipmentManage — 메뉴 출하관리 > 출하관리 7001 )
    Route::prefix('manage')->name('manage.')->group(function() {
        $read   = MenuAuth::class . ':Shipment/ShipmentManage,can_read';
        $write  = MenuAuth::class . ':Shipment/ShipmentManage,can_write';
        $delete = MenuAuth::class . ':Shipment/ShipmentManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [ShipmentController::class, 'list'])->name('list');
            Route::get('/show/{shipmentIdx}', [ShipmentController::class, 'show'])->whereNumber('shipmentIdx')->name('show');
            Route::get('/formData', [ShipmentController::class, 'formData'])->name('formData');
            Route::get('/soLines', [ShipmentController::class, 'soLines'])->name('soLines');
            Route::get('/lotOrders', [ShipmentController::class, 'lotOrders'])->name('lotOrders');   // 현품표 스캔 — LOT 의 수주 줄 ( 11-25 )
            Route::get('/doneLots', [ShipmentTagController::class, 'doneLots'])->name('doneLots');   // 「생산완료 품목」 탭 ( 11-27 · 현품표 목록 + 출하 가능 · 수주 )
            Route::get('/candidates', [ShipmentController::class, 'candidates'])->name('candidates');
            Route::get('/orderSheets', [ShipmentController::class, 'orderSheets'])->name('orderSheets');   // [출하지시서] 미리보기 · 인쇄 ( 11-18 )
        });
        Route::middleware($write)->group(function() {
            Route::post('/save', [ShipmentController::class, 'save'])->name('save');
            Route::post('/requestApproval', [ShipmentController::class, 'requestApproval'])->name('requestApproval');
            Route::post('/process', [ShipmentController::class, 'process'])->name('process');
            Route::post('/saveAndProcess', [ShipmentController::class, 'saveAndProcess'])->name('saveAndProcess');   // 바로 출하 ( 12-03 · shipment.direct )
            Route::post('/editDate', [ShipmentController::class, 'editDate'])->name('editDate');   // 출하 완료 건의 날짜만 ( 11-25 )
        });
        Route::middleware($delete)->group(function() {
            Route::post('/approve', [ShipmentController::class, 'approve'])->name('approve');
            Route::post('/reject', [ShipmentController::class, 'reject'])->name('reject');
            Route::post('/cancel', [ShipmentController::class, 'cancel'])->name('cancel');
        });
    });

    // LOT 관리 ( Shipment/LotTrace — 메뉴 출하관리 > LOT 관리 7006 ) — LOT 추적 · 조회 전용
    Route::prefix('lot-trace')->name('lotTrace.')->middleware(MenuAuth::class . ':Shipment/LotTrace,can_read')->group(function() {
        Route::get('/formData', [LotTraceController::class, 'formData'])->name('formData');
        Route::get('/materials', [LotTraceController::class, 'materials'])->name('materials');
        Route::get('/products', [LotTraceController::class, 'products'])->name('products');
        Route::get('/graph', [LotTraceController::class, 'graph'])->name('graph');
        Route::get('/history', [LotTraceController::class, 'history'])->name('history');
        Route::get('/ops', [LotTraceController::class, 'ops'])->name('ops');
        Route::get('/run', [LotTraceController::class, 'run'])->name('run');   // 실적 LOT 의 실적 · 투입 LOT ( 공정 LOT 추적 )
    });

    // 현품표 ( Shipment/ShipmentTag — 메뉴 출하관리 > 현품표 7005 ) — 생산 입고된 제품 LOT 라벨 미리보기 · 인쇄 ( 없으면 발행 → 쓰기 권한 · 11-25 )
    Route::prefix('tag')->name('tag.')->group(function() {
        Route::middleware(MenuAuth::class . ':Shipment/ShipmentTag,can_read')->group(function() {
            Route::get('/list', [ShipmentTagController::class, 'list'])->name('list');
            Route::get('/formData', [ShipmentTagController::class, 'formData'])->name('formData');
        });
        Route::post('/sheets', [ShipmentTagController::class, 'sheets'])->middleware(MenuAuth::class . ':Shipment/ShipmentTag,can_write')->name('sheets');
        Route::post('/reissue', [ShipmentTagController::class, 'reissue'])->middleware(MenuAuth::class . ':Shipment/ShipmentTag,can_write')->name('reissue');   // [새로 발행] ( 11-25 )
    });

    // 클레임관리 ( Shipment/ClaimManage — 메뉴 출하관리 > 클레임관리 7004 ) — 출하 완료 건 품목 줄의 클레임 이력 ( 기록만 )
    Route::prefix('claim')->name('claim.')->group(function() {
        $auth = fn (string $act) => MenuAuth::class . ":Shipment/ClaimManage,{$act}";
        Route::middleware($auth('can_read'))->group(function() {
            Route::get('/list', [ClaimController::class, 'list'])->name('list');
            Route::get('/formData', [ClaimController::class, 'formData'])->name('formData');
            Route::get('/shipments', [ClaimController::class, 'shipments'])->name('shipments');
            Route::get('/show', [ClaimController::class, 'show'])->name('show');
        });
        Route::post('/save', [ClaimController::class, 'save'])->middleware($auth('can_write'))->name('save');
        Route::post('/delete', [ClaimController::class, 'delete'])->middleware($auth('can_delete'))->name('del');
    });

    // 출하이력관리 ( Shipment/ShipmentHistory — 메뉴 출하관리 > 출하이력관리 7002 ) — 조회만
    //   행 클릭의 출하 창( 읽기 )은 7002 권한으로 ( show · form · candidates 는 ShipmentController 그대로 )
    Route::prefix('history')->name('history.')->middleware(MenuAuth::class . ':Shipment/ShipmentHistory,can_read')->group(function() {
        Route::get('/list', [ShipmentHistoryController::class, 'list'])->name('list');
        Route::get('/formData', [ShipmentHistoryController::class, 'formData'])->name('formData');
        Route::get('/show/{shipmentIdx}', [ShipmentController::class, 'show'])->whereNumber('shipmentIdx')->name('show');
        Route::get('/form', [ShipmentController::class, 'formData'])->name('form');
        Route::get('/candidates', [ShipmentController::class, 'candidates'])->name('candidates');
    });

    // 거래명세서 ( Shipment/InvoiceManage — 메뉴 출하관리 > 거래명세서 7003 ) — 11-30 : 저장 · 직접 발행 · 고치기
    Route::prefix('invoice')->name('invoice.')->group(function() {
        $read   = MenuAuth::class . ':Shipment/InvoiceManage,can_read';
        $write  = MenuAuth::class . ':Shipment/InvoiceManage,can_write';
        $delete = MenuAuth::class . ':Shipment/InvoiceManage,can_delete';
        Route::middleware($read)->group(function() {
            Route::get('/list', [InvoiceController::class, 'list'])->name('list');
            Route::get('/formData', [InvoiceController::class, 'formData'])->name('formData');
            Route::get('/show/{invoiceIdx}', [InvoiceController::class, 'show'])->whereNumber('invoiceIdx')->name('show');
            Route::get('/soLines', [InvoiceController::class, 'soLines'])->name('soLines');   // [+ 수주 품목 가져오기]
            Route::get('/sheets', [InvoiceController::class, 'sheets'])->name('sheets');
        });
        Route::middleware($write)->group(function() {
            Route::post('/save', [InvoiceController::class, 'save'])->name('save');
            Route::post('/reset', [InvoiceController::class, 'reset'])->name('reset');   // [출하 기준으로 되돌리기]
        });
        Route::post('/delete', [InvoiceController::class, 'delete'])->middleware($delete)->name('delete');   // 직접 발행만
    });
});
