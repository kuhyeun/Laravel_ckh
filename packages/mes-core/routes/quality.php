<?php

use Illuminate\Support\Facades\Route;
use MesCore\Quality\Controllers\IncomingInspectionController;
use MesCore\Quality\Controllers\ShippingInspectionController;
use MesCore\Quality\Controllers\ProcessInspectionController;
use MesCore\Quality\Controllers\DefectHistoryController;
use MesCore\Quality\Controllers\InspectionDefectController;
use MesCore\Quality\Controllers\EquipmentDefectController;
use MesCore\Quality\Controllers\InspectionReportController;
use MesCore\Quality\Controllers\InspectionTimeController;
use MesCore\Quality\Controllers\NonconformController;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;

// 품질 ( config('mes.modules') 의 Quality ) 엔드포인트
//   입고검사는 입고관리에서도 같은 창을 연다 → 메뉴 권한은 컨트롤러가 검사 ( 입고검사 · 입고관리 어느 쪽이든 )
//   공정검사는 공정실적에서도 같은 창을 연다 → 보기 · 판정은 공정검사 · 공정실적 어느 쪽이든
//   출하검사도 출하 창에서 같은 창을 연다 → 보기는 출하검사 · 출하관리 · 출하이력, 판정 · 취소는 출하검사 쓰기

Route::prefix('quality')->name('quality.')->middleware([UserAuth::class])->group(function() {

    Route::prefix('incoming')->name('incoming.')->group(function() {
        Route::get('/list', [IncomingInspectionController::class, 'list'])->name('list');
        Route::get('/show/{lineIdx}', [IncomingInspectionController::class, 'show'])->whereNumber('lineIdx')->name('show');
        Route::post('/complete/{lineIdx}', [IncomingInspectionController::class, 'complete'])->whereNumber('lineIdx')->name('complete');
        Route::post('/cancel/{lineIdx}', [IncomingInspectionController::class, 'cancel'])->whereNumber('lineIdx')->name('cancel');
        Route::post('/editDate/{lineIdx}', [IncomingInspectionController::class, 'editDate'])->whereNumber('lineIdx')->name('editDate');   // 검사일시 수정 ( 11-25 )
    });

    Route::prefix('shipping')->name('shipping.')->group(function() {
        Route::get('/list', [ShippingInspectionController::class, 'list'])->name('list');
        Route::get('/formData', [ShippingInspectionController::class, 'formData'])->name('formData');
        Route::get('/show/{lineIdx}', [ShippingInspectionController::class, 'show'])->whereNumber('lineIdx')->name('show');
        Route::post('/complete/{lineIdx}', [ShippingInspectionController::class, 'complete'])->whereNumber('lineIdx')->name('complete');
        Route::post('/cancel/{lineIdx}', [ShippingInspectionController::class, 'cancel'])->whereNumber('lineIdx')->name('cancel');
        Route::post('/editDate/{lineIdx}', [ShippingInspectionController::class, 'editDate'])->whereNumber('lineIdx')->name('editDate');   // 검사일시 수정 ( 11-25 · 출하 뒤에도 )
    });

    Route::prefix('process')->name('process.')->group(function() {
        Route::get('/list', [ProcessInspectionController::class, 'list'])->name('list');
        Route::get('/show/{opIdx}', [ProcessInspectionController::class, 'show'])->whereNumber('opIdx')->name('show');
        Route::post('/complete/{opIdx}', [ProcessInspectionController::class, 'complete'])->whereNumber('opIdx')->name('complete');
        Route::post('/stage/{opIdx}', [ProcessInspectionController::class, 'stage'])->whereNumber('opIdx')->name('stage');
        Route::post('/cancelStage/{inspectionIdx}', [ProcessInspectionController::class, 'cancelStage'])->whereNumber('inspectionIdx')->name('cancelStage');
        Route::post('/cancel/{opIdx}', [ProcessInspectionController::class, 'cancel'])->whereNumber('opIdx')->name('cancel');   // 완료 취소 ( 회차는 그대로 )
        Route::post('/finish/{opIdx}', [ProcessInspectionController::class, 'finish'])->whereNumber('opIdx')->name('finish');   // [검사 완료] ( 11-23 )
        Route::post('/cancelRound/{inspectionIdx}', [ProcessInspectionController::class, 'cancelRound'])->whereNumber('inspectionIdx')->name('cancelRound');   // 회차 취소 ( 11-23 )
        Route::post('/editDate/{inspectionIdx}', [ProcessInspectionController::class, 'editDate'])->whereNumber('inspectionIdx')->name('editDate');   // 회차 · 초중종 기록의 검사일시 수정 ( 11-25 )
        // 검사기준서 보기 · 인쇄 ( 11-18 — 기준서관리 권한 없이 공정검사 권한으로 )
        Route::get('/specs', [ProcessInspectionController::class, 'specs'])->name('specs');
        Route::get('/specSheets', [ProcessInspectionController::class, 'specSheets'])->name('specSheets');   // 공정검사 · 공정실적 어느 쪽 권한으로도 ( 11-19 )
    });

    // 검사 시작 · 종료일시 수정 ( 12-17 · 모든 검사 공통 ) — 권한은 컨트롤러가 검사 종류의 화면으로
    Route::post('/time/editDate/{inspectionIdx}', [InspectionTimeController::class, 'editDate'])->whereNumber('inspectionIdx')->name('time.editDate');

    // 검사성적서 보기 · 인쇄 ( 11-23 — 권한은 컨트롤러가 검사 종류의 화면으로 )
    Route::prefix('report')->name('report.')->group(function() {
        Route::get('/show/{inspectionIdx}', [InspectionReportController::class, 'show'])->whereNumber('inspectionIdx')->name('show');
        Route::get('/sheets', [InspectionReportController::class, 'sheets'])->name('sheets');
    });

    // 품목별 불량이력 ( Quality/DefectHistory )
    Route::prefix('defect')->name('defect.')->middleware(MenuAuth::class . ':Quality/DefectHistory,can_read')->group(function() {
        Route::get('/list', [DefectHistoryController::class, 'list'])->name('list');
        Route::get('/formData', [DefectHistoryController::class, 'formData'])->name('formData');
        // 불량유형( 코드관리 DEFECT_TYPE ) 등록 · 수정 · 삭제 ( 12-08 )
        Route::get('/types', [DefectHistoryController::class, 'types'])->name('types');
        Route::post('/typeSave', [DefectHistoryController::class, 'typeSave'])->middleware(MenuAuth::class . ':Quality/DefectHistory,can_write')->name('typeSave');
        Route::post('/typeDelete', [DefectHistoryController::class, 'typeDelete'])->middleware(MenuAuth::class . ':Quality/DefectHistory,can_delete')->name('typeDelete');
    });

    // 검사불량이력 ( Quality/InspectionDefect — 6005 · 6006 · 6007 · 6008 · 조회만 ) — 볼 수 있는 검사는 컨트롤러가 메뉴 권한으로 거른다
    Route::prefix('inspDefect')->name('inspDefect.')->middleware(MenuAuth::class . ':Quality/InspectionDefect,can_read')->group(function() {
        Route::get('/formData', [InspectionDefectController::class, 'formData'])->name('formData');
        Route::get('/list', [InspectionDefectController::class, 'list'])->name('list');
        Route::get('/summary', [InspectionDefectController::class, 'summary'])->name('summary');
        Route::get('/inspectors', [InspectionDefectController::class, 'inspectors'])->name('inspectors');   // 검사자별 합계 ( 12-17 )
    });

    // 부적합품 처리 ( Quality/NonconformManage · 6012 · 12-09 ) — 재생산은 작업지시 · 생산계획 저장이 맡는다
    Route::prefix('nonconform')->name('nonconform.')->middleware(MenuAuth::class . ':Quality/NonconformManage,can_read')->group(function() {
        Route::get('/list', [NonconformController::class, 'list'])->name('list');
        Route::get('/show/{defectIdx}', [NonconformController::class, 'show'])->whereNumber('defectIdx')->name('show');
        Route::post('/scrap', [NonconformController::class, 'scrap'])->middleware(MenuAuth::class . ':Quality/NonconformManage,can_write')->name('scrap');
        Route::post('/cancel', [NonconformController::class, 'cancel'])->middleware(MenuAuth::class . ':Quality/NonconformManage,can_delete')->name('cancel');
    });

    // 설비별 불량분석 ( Quality/EquipmentDefect · 6009 · 조회만 )
    Route::prefix('equipDefect')->name('equipDefect.')->middleware(MenuAuth::class . ':Quality/EquipmentDefect,can_read')->group(function() {
        Route::get('/formData', [EquipmentDefectController::class, 'formData'])->name('formData');
        Route::get('/summary', [EquipmentDefectController::class, 'summary'])->name('summary');
        Route::get('/detail/{equipmentIdx}', [EquipmentDefectController::class, 'detail'])->whereNumber('equipmentIdx')->name('detail');
    });
});
