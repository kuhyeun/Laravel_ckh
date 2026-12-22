<?php

use Illuminate\Support\Facades\Route;
use MesCore\Purchase\Controllers\PurchaseOrderController;
use MesCore\Purchase\Controllers\ReceiptController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 구매 ( 자재관리 모듈 — config('mes.modules') 의 Material ) 데이터 엔드포인트
//   페이지 렌더는 제네릭 라우터( url_path → page_component )
//   권한 : 조회 can_read / 등록 · 수정 · 마감 · 다시 열기 can_write / 삭제( 입고가 있으면 취소 ) can_delete

Route::prefix('purchase')->name('purchase.')->middleware([UserAuth::class])->group(function() {

    // 발주서관리 ( Purchase/PurchaseOrderManage )
    Route::prefix('order')->name('order.')->group(function() {
        $read   = MenuAuth::class . ':Purchase/PurchaseOrderManage,can_read';
        $write  = MenuAuth::class . ':Purchase/PurchaseOrderManage,can_write';
        $delete = MenuAuth::class . ':Purchase/PurchaseOrderManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [PurchaseOrderController::class, 'list'])->name('list');
            Route::get('/show/{orderIdx}', [PurchaseOrderController::class, 'show'])->whereNumber('orderIdx')->name('show');
            Route::get('/formData', [PurchaseOrderController::class, 'formData'])->name('formData');
            Route::get('/partnerPrices', [PurchaseOrderController::class, 'partnerPrices'])->name('partnerPrices');   // 구매처 단가 ( 품목 거래처 탭 · 11-25 )
            Route::get('/sheets', [PurchaseOrderController::class, 'sheets'])->name('sheets');   // [미리보기 · 인쇄]
            Route::get('/calc', [PurchaseOrderController::class, 'calc'])->name('calc');   // [계산] 탭 ( 11-20 )
            Route::get('/orderMaterials', [PurchaseOrderController::class, 'orderMaterials'])->name('orderMaterials');   // [+ 수주 자재에서]
            Route::get('/itemSuppliers', [PurchaseOrderController::class, 'itemSuppliers'])->name('itemSuppliers');   // 품목별 등록 구매처 ( 「구매처가 다릅니다」 · 11-30 )
            // 공구 요청 탭 ( 11-30 ) — 공구 관리에서 올린 구매요청
            Route::get('/requests', [PurchaseOrderController::class, 'requests'])->name('requests');
            Route::get('/requestCount', [PurchaseOrderController::class, 'requestCount'])->name('requestCount');
            Route::get('/requestLines', [PurchaseOrderController::class, 'requestLines'])->name('requestLines');
        });

        Route::middleware($write)->group(function() {
            Route::post('/save', [PurchaseOrderController::class, 'save'])->name('save');
            Route::post('/requestApproval', [PurchaseOrderController::class, 'requestApproval'])->name('requestApproval');   // 결재 요청 ( 12-21 · 승인 · 반려는 결재함 )
            Route::post('/recallApproval', [PurchaseOrderController::class, 'recallApproval'])->name('recallApproval');     // 회수
            Route::post('/status', [PurchaseOrderController::class, 'status'])->name('status');
            Route::post('/editDate', [PurchaseOrderController::class, 'editDate'])->name('editDate');   // 완료 발주의 날짜만 ( 11-25 )
            Route::post('/requestReject', [PurchaseOrderController::class, 'requestReject'])->name('requestReject');   // 구매요청 반려 ( 11-30 )
            Route::post('/requestClose', [PurchaseOrderController::class, 'requestClose'])->name('requestClose');     // 일부 발주 요청 완료 처리
        });

        Route::middleware($delete)->group(function() {
            Route::post('/delete', [PurchaseOrderController::class, 'delete'])->name('del');
        });
    });

    // 입고관리 ( Purchase/ReceiptManage ) — 수정 없음, 줄 취소( 역분개 )는 쓰기 권한. 검사완료는 /quality/incoming ( 같은 창 )
    Route::prefix('receipt')->name('receipt.')->group(function() {
        $read  = MenuAuth::class . ':Purchase/ReceiptManage,can_read';
        $write = MenuAuth::class . ':Purchase/ReceiptManage,can_write';

        Route::middleware($read)->group(function() {
            Route::get('/list', [ReceiptController::class, 'list'])->name('list');
            Route::get('/show/{txnIdx}', [ReceiptController::class, 'show'])->whereNumber('txnIdx')->name('show');
            // 등록 모달 선택지 + 목록의 구매처 거르기
            Route::get('/formData', [ReceiptController::class, 'formData'])->name('formData');
            Route::get('/pending', [ReceiptController::class, 'pending'])->name('pending');             // 입고 대기 탭 ( 12-01 )
            Route::get('/pendingCount', [ReceiptController::class, 'pendingCount'])->name('pendingCount');
        });

        Route::middleware($write)->group(function() {
            Route::get('/poLines', [ReceiptController::class, 'poLines'])->name('poLines');
            Route::get('/inspModes', [ReceiptController::class, 'inspModes'])->name('inspModes');
            Route::post('/save', [ReceiptController::class, 'save'])->name('save');
            Route::post('/cancel', [ReceiptController::class, 'cancel'])->name('cancel');
            Route::post('/editDate', [ReceiptController::class, 'editDate'])->name('editDate');   // 입고일시만 수정 ( 11-25 )
        });
    });

    // 발주서관리 ( Purchase/PurchaseOrderSheet — 메뉴 자재관리 > 발주서관리 3002 · 12-02 ) — 구매관리에서 등록한 발주를 보기만 : 목록 · 발주서 미리보기 · 인쇄
    //   물품표와 같은 방식 ( 행 클릭 = 바로 발주서 ) · 데이터는 구매관리와 같은 컨트롤러 — 권한만 이 화면의 읽기
    Route::prefix('sheet')->name('sheet.')->middleware(MenuAuth::class . ':Purchase/PurchaseOrderSheet,can_read')->group(function() {
        Route::get('/list', [PurchaseOrderController::class, 'list'])->name('list');
        Route::get('/formData', [PurchaseOrderController::class, 'formData'])->name('formData');
        Route::get('/sheets', [PurchaseOrderController::class, 'sheets'])->name('sheets');
    });

    // 물품표 ( Purchase/MaterialTag — 메뉴 자재관리 > 물품표 3012 ) — 자재 LOT 라벨 미리보기 · 인쇄 ( 없으면 발행 → 쓰기 권한 )
    Route::prefix('tag')->name('tag.')->group(function() {
        Route::middleware(MenuAuth::class . ':Purchase/MaterialTag,can_read')->group(function() {
            Route::get('/list', [\MesCore\Purchase\Controllers\MaterialTagController::class, 'list'])->name('list');
            Route::get('/formData', [\MesCore\Purchase\Controllers\MaterialTagController::class, 'formData'])->name('formData');
        });
        Route::post('/sheets', [\MesCore\Purchase\Controllers\MaterialTagController::class, 'sheets'])->middleware(MenuAuth::class . ':Purchase/MaterialTag,can_write')->name('sheets');
        Route::post('/reissue', [\MesCore\Purchase\Controllers\MaterialTagController::class, 'reissue'])->middleware(MenuAuth::class . ':Purchase/MaterialTag,can_write')->name('reissue');   // 새로 발행 ( 지금 표시 번호 · 11-24 )
    });
});
