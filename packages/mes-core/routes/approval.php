<?php

use Illuminate\Support\Facades\Route;
use MesCore\Approval\Controllers\ApprovalBoxController;
use MesCore\Approval\Controllers\ApprovalLineController;
use MesCore\Auth\Middleware\MenuAuth;
use MesCore\Auth\Middleware\UserAuth;

// 전자결재 ( 모듈 Approval · 12-21 ) 데이터 엔드포인트 — 페이지 렌더는 제네릭 라우터( url_path → page_component )
//   결재함 ( Approval/ApprovalBox ) : 보기 권한이면 목록 · 상세 · 승인 · 반려 · 회수 — 승인 · 반려는 지금 단계 결재자만, 회수는 올린 사람만 ( ApprovalService )
//   결재선 관리 ( Approval/ApprovalLineManage ) : 조회 can_read / 저장 can_write / 결재선 삭제 · 규정 빼기 can_delete

Route::prefix('approval')->name('approval.')->middleware([UserAuth::class])->group(function() {

    Route::prefix('box')->name('box.')->middleware(MenuAuth::class . ':Approval/ApprovalBox,can_read')->group(function() {
        Route::get('/list', [ApprovalBoxController::class, 'list'])->name('list');
        Route::get('/show/{docIdx}', [ApprovalBoxController::class, 'show'])->whereNumber('docIdx')->name('show');
        Route::post('/approve', [ApprovalBoxController::class, 'approve'])->name('approve');
        Route::post('/reject', [ApprovalBoxController::class, 'reject'])->name('reject');
        Route::post('/recall', [ApprovalBoxController::class, 'recall'])->name('recall');
    });

    Route::prefix('line')->name('line.')->group(function() {
        $read   = MenuAuth::class . ':Approval/ApprovalLineManage,can_read';
        $write  = MenuAuth::class . ':Approval/ApprovalLineManage,can_write';
        $delete = MenuAuth::class . ':Approval/ApprovalLineManage,can_delete';
        Route::middleware($read)->group(function() {
            Route::get('/formData', [ApprovalLineController::class, 'formData'])->name('formData');
            Route::get('/lines', [ApprovalLineController::class, 'lines'])->name('lines');
            Route::get('/rules', [ApprovalLineController::class, 'rules'])->name('rules');
        });
        Route::middleware($write)->group(function() {
            Route::post('/saveLine', [ApprovalLineController::class, 'saveLine'])->name('saveLine');
            Route::post('/saveRules', [ApprovalLineController::class, 'saveRules'])->name('saveRules');
        });
        Route::post('/deleteLine', [ApprovalLineController::class, 'deleteLine'])->middleware($delete)->name('deleteLine');
    });
});
