<?php

use Illuminate\Support\Facades\Route;
use MesCore\Outsourcing\Controllers\SubconController;
use MesCore\Outsourcing\Controllers\SubconMaterialController;
use MesCore\Outsourcing\Controllers\SubconOrderController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 외주 ( config('mes.modules') 의 Outsourcing · 12-09 Production 에서 분리 ) 엔드포인트
//   Production( 작업지시 · 공정 실적 · 자재출고 )이 함께 켜져야 한다

// 외주관리 ( 14000 — 외주 출고 · 입고 · 품질검사 · 이력 ) — 화면마다 그 메뉴 권한 ( 같은 기능을 화면별 이름으로 )
Route::prefix('outsourcing')->name('outsourcing.')->middleware([UserAuth::class])->group(function() {
    $auth = fn (string $page, string $act) => MenuAuth::class . ":Outsourcing/{$page},{$act}";

    Route::prefix('issue')->name('issue.')->group(function() use ($auth) {
        Route::middleware($auth('SubconIssue', 'can_read'))->group(function() {
            Route::get('/formData', [SubconController::class, 'formData'])->name('formData');
            Route::get('/candidates', [SubconController::class, 'candidates'])->name('candidates');
            Route::get('/inputCandidates', [SubconController::class, 'inputCandidates'])->name('inputCandidates');   // 내보낼 LOT ( 공정 LOT 추적 )
            Route::get('/itemLots', [SubconController::class, 'itemLots'])->name('itemLots');   // 품목 외주 : 보낼 자재 재고 LOT ( 11-26 )
            Route::get('/lotScan', [SubconController::class, 'lotScan'])->name('lotScan');      // 품목 외주 : 바코드 → 자재 LOT 재고
            Route::get('/issues', [SubconController::class, 'issues'])->name('issues');
        });
        Route::post('/save', [SubconController::class, 'issue'])->middleware($auth('SubconIssue', 'can_write'))->name('save');
        Route::post('/editDate', [SubconController::class, 'editIssueDate'])->middleware($auth('SubconIssue', 'can_write'))->name('editDate');   // 출고 일시만 수정 ( 11-25 )
        Route::post('/cancel', [SubconController::class, 'cancelIssue'])->middleware($auth('SubconIssue', 'can_delete'))->name('cancel');
    });

    Route::prefix('receipt')->name('receipt.')->group(function() use ($auth) {
        Route::middleware($auth('SubconReceipt', 'can_read'))->group(function() {
            Route::get('/formData', [SubconController::class, 'formData'])->name('formData');
            Route::get('/issues', [SubconController::class, 'issues'])->name('issues');
            Route::get('/receipts', [SubconController::class, 'receipts'])->name('receipts');
            Route::get('/inspection/{receiptIdx}', [SubconController::class, 'inspection'])->whereNumber('receiptIdx')->name('inspection');
        });
        Route::post('/save', [SubconController::class, 'receive'])->middleware($auth('SubconReceipt', 'can_write'))->name('save');
        Route::post('/editDate', [SubconController::class, 'editReceiptDate'])->middleware($auth('SubconReceipt', 'can_write'))->name('editDate');   // 입고 일시만 수정 ( 11-25 )
        Route::post('/cancel', [SubconController::class, 'cancelReceipt'])->middleware($auth('SubconReceipt', 'can_delete'))->name('cancel');
    });

    Route::prefix('inspection')->name('inspection.')->group(function() use ($auth) {
        Route::middleware($auth('SubconInspection', 'can_read'))->group(function() {
            Route::get('/formData', [SubconController::class, 'formData'])->name('formData');
            Route::get('/receipts', [SubconController::class, 'receipts'])->name('receipts');
            Route::get('/show/{receiptIdx}', [SubconController::class, 'inspection'])->whereNumber('receiptIdx')->name('show');
        });
        Route::post('/save/{receiptIdx}', [SubconController::class, 'inspect'])->whereNumber('receiptIdx')->middleware($auth('SubconInspection', 'can_write'))->name('save');
        Route::post('/editDate/{receiptIdx}', [SubconController::class, 'editInspectionDate'])->whereNumber('receiptIdx')->middleware($auth('SubconInspection', 'can_write'))->name('editDate');   // 검사일시만 수정 ( 11-25 )
        Route::post('/time/editDate/{inspectionIdx}', [\MesCore\Quality\Controllers\InspectionTimeController::class, 'editDate'])->whereNumber('inspectionIdx')->middleware($auth('SubconInspection', 'can_write'))->name('time.editDate');   // 검사 시작 · 종료일시 수정 ( 12-17 )
    });

    // 외주 발주 ( 14001 · 11-23 · docs/외주발주-설계.md ) — 발주서에서 [출고] 는 외주 출고 권한으로 ( 저장 주소 outsourcing.issue.save )
    Route::prefix('order')->name('order.')->group(function() use ($auth) {
        Route::middleware($auth('SubconOrder', 'can_read'))->group(function() {
            Route::get('/formData', [SubconOrderController::class, 'formData'])->name('formData');
            Route::get('/list', [SubconOrderController::class, 'list'])->name('list');
            Route::get('/show/{orderIdx}', [SubconOrderController::class, 'show'])->whereNumber('orderIdx')->name('show');
            Route::get('/candidates', [SubconController::class, 'candidates'])->name('candidates');   // 줄 후보 = 외주 출고 대상과 같은 목록
            Route::get('/sheets', [SubconOrderController::class, 'sheets'])->name('sheets');
        });
        Route::post('/save', [SubconOrderController::class, 'save'])->middleware($auth('SubconOrder', 'can_write'))->name('save');
        Route::post('/cancel', [SubconOrderController::class, 'cancel'])->middleware($auth('SubconOrder', 'can_delete'))->name('cancel');
    });

    Route::prefix('history')->name('history.')->middleware($auth('SubconHistory', 'can_read'))->group(function() {
        Route::get('/formData', [SubconController::class, 'formData'])->name('formData');
        Route::get('/list', [SubconController::class, 'history'])->name('list');
    });

    // 외주 건 자재 출고 ( 자재관리 > 출고관리 [외주] 탭 · 11-23 ) — 권한은 자재출고 메뉴
    Route::prefix('material')->name('material.')->group(function() {
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_read')->group(function() {
            Route::get('/cases', [SubconMaterialController::class, 'cases'])->name('cases');
            Route::get('/plan', [SubconMaterialController::class, 'plan'])->name('plan');
        });
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_write')->group(function() {
            Route::post('/add', [SubconMaterialController::class, 'add'])->name('add');
            Route::post('/save', [SubconMaterialController::class, 'save'])->name('save');
            Route::post('/quick', [SubconMaterialController::class, 'quick'])->name('quick');   // 재고관리 LOT 창 [출고 → 외주]
            Route::post('/remove', [SubconMaterialController::class, 'remove'])->name('remove');   // 출고 전 추가 자재 줄 지우기
            Route::post('/cancel', [SubconMaterialController::class, 'cancel'])->name('cancel');
        });
    });
});
