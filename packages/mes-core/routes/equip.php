<?php

use Illuminate\Support\Facades\Route;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Equip\Controllers\ToolController;
use MesCore\Equip\Controllers\GaugeController;
use MesCore\Equip\Controllers\EquipmentCheckController;

// 설비관리 ( 모듈 Equip ) 데이터 엔드포인트 — 페이지 렌더는 제네릭 라우터( url_path → page_component )
//   공구 관리 ( Equip/ToolManage · 9003 · 11-30 ) — 재고 엔진을 쓰므로 Material 모듈이 함께 켜져야 한다
//   권한 : 조회 can_read / 등록 · 수정 · 입고 · 출고 · 취소 can_write / 삭제( 미사용 ) can_delete

Route::prefix('equip')->name('equip.')->middleware([UserAuth::class])->group(function() {

    Route::prefix('tool')->name('tool.')->group(function() {
        $read   = MenuAuth::class . ':Equip/ToolManage,can_read';
        $write  = MenuAuth::class . ':Equip/ToolManage,can_write';
        $delete = MenuAuth::class . ':Equip/ToolManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/formData', [ToolController::class, 'formData'])->name('formData');
            Route::get('/list', [ToolController::class, 'list'])->name('list');
            Route::get('/show/{itemIdx}', [ToolController::class, 'show'])->whereNumber('itemIdx')->name('show');
            Route::get('/history', [ToolController::class, 'history'])->name('history');
            Route::get('/requests', [ToolController::class, 'requests'])->name('requests');   // 구매요청 내역 ( 3단계 )
        });

        Route::middleware($write)->group(function() {
            Route::post('/save', [ToolController::class, 'save'])->name('save');
            Route::post('/in', [ToolController::class, 'stockIn'])->name('in');
            Route::post('/out', [ToolController::class, 'stockOut'])->name('out');
            Route::post('/cancel', [ToolController::class, 'cancel'])->name('cancel');
            Route::post('/request', [ToolController::class, 'requestSave'])->name('request');               // 구매요청 등록
            Route::post('/requestCancel', [ToolController::class, 'requestCancel'])->name('requestCancel');   // 내 요청 취소 ( 발주 전 )
        });

        Route::middleware($delete)->group(function() {
            Route::post('/delete', [ToolController::class, 'delete'])->name('del');
        });
    });

    // 설비보전관리 ( Equip/EquipmentCheck · 9001 · 12-01 ) — 설비 등록은 기준정보관리 · 점검 이력 더하기 · 지우기는 쓰기 권한
    Route::prefix('maintenance')->name('maintenance.')->group(function() {
        $read  = MenuAuth::class . ':Equip/EquipmentCheck,can_read';
        $write = MenuAuth::class . ':Equip/EquipmentCheck,can_write';
        Route::middleware($read)->group(function() {
            Route::get('/formData', [EquipmentCheckController::class, 'formData'])->name('formData');
            Route::get('/list', [EquipmentCheckController::class, 'list'])->name('list');
            Route::get('/show/{equipmentIdx}', [EquipmentCheckController::class, 'show'])->whereNumber('equipmentIdx')->name('show');
        });
        Route::middleware($write)->group(function() {
            Route::post('/checkAdd', [EquipmentCheckController::class, 'checkAdd'])->name('checkAdd');
            Route::post('/checkDelete', [EquipmentCheckController::class, 'checkDelete'])->name('checkDelete');
        });
    });

    // 계측기 관리 ( Equip/GaugeManage · 9002 · 12-01 ) — 점검 이력 더하기 · 지우기는 쓰기 권한 / 계측기 삭제( 미사용 )는 삭제 권한
    Route::prefix('gauge')->name('gauge.')->group(function() {
        $read   = MenuAuth::class . ':Equip/GaugeManage,can_read';
        $write  = MenuAuth::class . ':Equip/GaugeManage,can_write';
        $delete = MenuAuth::class . ':Equip/GaugeManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/formData', [GaugeController::class, 'formData'])->name('formData');
            Route::get('/list', [GaugeController::class, 'list'])->name('list');
            Route::get('/show/{gaugeIdx}', [GaugeController::class, 'show'])->whereNumber('gaugeIdx')->name('show');
        });
        Route::middleware($write)->group(function() {
            Route::post('/save', [GaugeController::class, 'save'])->name('save');
            Route::post('/checkAdd', [GaugeController::class, 'checkAdd'])->name('checkAdd');
            Route::post('/checkDelete', [GaugeController::class, 'checkDelete'])->name('checkDelete');
        });
        Route::middleware($delete)->group(function() {
            Route::post('/delete', [GaugeController::class, 'delete'])->name('del');
        });
    });
});
