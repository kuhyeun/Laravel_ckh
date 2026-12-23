<?php

use Illuminate\Support\Facades\Route;
use MesCore\Production\Controllers\MaterialIssueController;
use MesCore\Production\Controllers\MonitorController;
use MesCore\Config\Controllers\EquipmentLayoutController;
use MesCore\Production\Controllers\OpHistoryController;
use MesCore\Production\Controllers\WipController;
use MesCore\Production\Controllers\OpResultController;
use MesCore\Production\Controllers\OrderLineBoardController;
use MesCore\Production\Controllers\ProductionPlanController;
use MesCore\Production\Controllers\ProductionScheduleController;
use MesCore\Production\Controllers\WorkOrderController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 생산 ( config('mes.modules') 의 Production ) 엔드포인트 — docs/screens/50-생산.md
//   권한 : 조회 can_read / 등록 · 수정 can_write / 취소 can_delete

// 바코드 · QR 스캔 ( 11-26 ) — 휴대폰 카메라로 연 QR 주소 /go/wo/{지시 번호} · /go/op/{공정 IDX} → 공정실적관리로
Route::middleware([UserAuth::class])->get('/go/{type}/{key}', [\MesCore\Production\Controllers\ScanController::class, 'go'])
    ->where('type', 'wo|op')->name('scan.go');

Route::prefix('production')->name('production.')->middleware([UserAuth::class])->group(function() {

    // 스캔한 코드 풀기 ( 11-26 · 화면 어디서든 — 권한은 컨트롤러가 이동할 메뉴로 본다 )
    Route::get('/scan/resolve', [\MesCore\Production\Controllers\ScanController::class, 'resolve'])->name('scan.resolve');

    // 모니터링 화면 설정 ( 11-26 · 장 넘김 시간 ) — 읽기는 누구나 · 저장은 시스템 계정만 ( 컨트롤러가 본다 )
    Route::get('/monitor/settings', [\MesCore\Production\Controllers\MonitorSettingController::class, 'show'])->name('monitor.settings');
    Route::post('/monitor/settings', [\MesCore\Production\Controllers\MonitorSettingController::class, 'save'])->name('monitor.settingsSave');
    // 모니터링 아래 공지 ( 11-27 · 오늘 게시할 공지 · 흐름 시간 — 로그인한 누구나 · 고치는 곳은 기준정보관리 > 공지사항 )
    Route::get('/monitor/notices', [\MesCore\Config\Controllers\NoticeController::class, 'showing'])->name('monitor.notices');
    // 긴급 공지 ( 11-27 · 모니터링이 10초마다 — 지금 띄우는 것 하나 )
    Route::get('/monitor/urgent', [\MesCore\Config\Controllers\NoticeController::class, 'urgentNow'])->name('monitor.urgent');

    // 조회 범위와 권한은 각 화면에 고정한다. 위치별 상태정보의 기존 URL도 유지한다.
    foreach ([
        'overview' => 'ProductionOverview',
        'rate' => 'EquipmentRate',
        'result' => 'ProductionResult',
        'info' => 'ProductionInfo',
        'status' => 'EquipmentStatus',
        'location' => 'LocationStatus',
    ] as $screen => $page) {
        Route::middleware(MenuAuth::class . ":Monitor/{$page},can_read")
            ->get("/monitor/{$screen}", [MonitorController::class, 'show'])
            ->defaults('screen', $screen)->name("monitor.{$screen}");
    }

    Route::prefix('monitor/location')->name('monitor.location.')
        ->middleware(MenuAuth::class . ':Monitor/LocationStatus,can_read')->group(function() {
            Route::get('/layout', [EquipmentLayoutController::class, 'layout'])->name('layout');
            Route::post('/stream', [EquipmentLayoutController::class, 'stream'])->name('stream');
            Route::get('/models', [EquipmentLayoutController::class, 'models'])->name('models');
            Route::get('/models/{id}', [EquipmentLayoutController::class, 'model'])->where('id', '[a-f0-9]{64}')->name('models.show');
        });

    // 생산일정 ( Production/ProductionSchedule ) — 조회 전용 간트
    Route::middleware(MenuAuth::class . ':Production/ProductionSchedule,can_read')
        ->get('/schedule/list', [ProductionScheduleController::class, 'list'])->name('schedule.list');

    // 생산계획관리 ( 테이블 ) ( Production/ProductionPlanTable · 12-17 ) — 계획 · 작업지시를 줄로 · 날짜를 오른쪽으로
    Route::middleware(MenuAuth::class . ':Production/ProductionPlanTable,can_read')
        ->get('/plan-table/list', [ProductionPlanController::class, 'table'])->name('planTable.list');

    // 생산계획 ( Production/ProductionPlan ) — 월 달력 · 목록 · 끌어 옮기기 · [공정] · [자재]( 수주 줄 것을 같이 고침 ) — docs/생산계획-설계.md
    Route::prefix('plan')->name('plan.')->group(function() {
        $read   = MenuAuth::class . ':Production/ProductionPlan,can_read';
        $write  = MenuAuth::class . ':Production/ProductionPlan,can_write';
        $delete = MenuAuth::class . ':Production/ProductionPlan,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [ProductionPlanController::class, 'list'])->name('list');
            Route::get('/show/{planIdx}', [ProductionPlanController::class, 'show'])->whereNumber('planIdx')->name('show');
            Route::get('/orderLines', [ProductionPlanController::class, 'orderLines'])->name('orderLines');
            Route::get('/orderBoard', [OrderLineBoardController::class, 'list'])->defaults('kind', 'plan')->name('orderBoard');   // [수주 목록] 탭 ( 12-16 )
            Route::get('/lineSetup/{lineIdx}', [ProductionPlanController::class, 'lineSetup'])->whereNumber('lineIdx')->name('lineSetup');
        });
        Route::middleware($write)->group(function() {
            Route::post('/save', [ProductionPlanController::class, 'save'])->name('save');
            Route::post('/move', [ProductionPlanController::class, 'move'])->name('move');
            Route::post('/saveLineSetup', [ProductionPlanController::class, 'saveLineSetup'])->name('saveLineSetup');
        });
        Route::middleware($delete)->group(function() {
            Route::post('/delete', [ProductionPlanController::class, 'delete'])->name('del');
        });
    });

    // 작업지시 ( Production/WorkOrderManage ) — 목록 · 조회 · 저장 · 취소는 지시서 단위, 줄 취소는 품목 줄 하나
    Route::prefix('work-order')->name('workOrder.')->group(function() {
        $read   = MenuAuth::class . ':Production/WorkOrderManage,can_read';
        $write  = MenuAuth::class . ':Production/WorkOrderManage,can_write';
        $delete = MenuAuth::class . ':Production/WorkOrderManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [WorkOrderController::class, 'list'])->name('list');
            Route::get('/show/{sheetIdx}', [WorkOrderController::class, 'show'])->whereNumber('sheetIdx')->name('show');
            Route::get('/dateLogs/{sheetIdx}', [WorkOrderController::class, 'dateLogs'])->whereNumber('sheetIdx')->name('dateLogs');   // 날짜 변경 이력 ( 11-27 )
            Route::get('/formData', [WorkOrderController::class, 'formData'])->name('formData');
            Route::get('/flowSheets', [WorkOrderController::class, 'flowSheets'])->name('flowSheets');   // 공정흐름표 ( 11-26 · 고른 작업지시서 )
            Route::get('/routingOps/{routingIdx}', [WorkOrderController::class, 'routingOps'])->whereNumber('routingIdx')->name('routingOps');
            Route::get('/itemDefaults', [WorkOrderController::class, 'itemDefaults'])->name('itemDefaults');
            Route::get('/soLines', [WorkOrderController::class, 'soLines'])->name('soLines');
            Route::get('/orderBoard', [OrderLineBoardController::class, 'list'])->defaults('kind', 'workOrder')->name('orderBoard');   // [수주 목록] 탭 ( 12-16 )
            Route::get('/planSheet', [WorkOrderController::class, 'planSheet'])->name('planSheet');   // 생산계획표 ( 11-19 )
            Route::get('/planSheetData', [WorkOrderController::class, 'planSheetData'])->name('planSheetData');   // 생산계획표 팀 · 담당자 · 설비 ( 11-20 )
            Route::get('/planSheetJobs', [WorkOrderController::class, 'planSheetJobs'])->name('planSheetJobs');   // 생산계획표 작업 ( 11-20 )
        });

        Route::middleware($write)->group(function() {
            Route::post('/save', [WorkOrderController::class, 'save'])->name('save');
            Route::post('/editDate', [WorkOrderController::class, 'editDate'])->name('editDate');   // 완료 지시서의 날짜만 ( 11-25 )
        });

        Route::middleware($delete)->group(function() {
            Route::post('/cancel', [WorkOrderController::class, 'cancel'])->name('cancel');
            Route::post('/cancelLine', [WorkOrderController::class, 'cancelLine'])->name('cancelLine');
        });
    });

    // 공정실적 ( Production/OpResult — 메뉴 생산관리 > 공정실적관리 4002 ) — 실적 입력 · 완료 · 출고 can_write / 실적 취소 · 완료 취소 · 출고 취소 can_delete
    Route::prefix('op-result')->name('opResult.')->group(function() {
        $read   = MenuAuth::class . ':Production/OpResult,can_read';
        $write  = MenuAuth::class . ':Production/OpResult,can_write';
        $delete = MenuAuth::class . ':Production/OpResult,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/list', [OpResultController::class, 'list'])->name('list');
            Route::get('/show/{woIdx}', [OpResultController::class, 'show'])->whereNumber('woIdx')->name('show');
            Route::get('/formData', [OpResultController::class, 'formData'])->name('formData');
            Route::get('/flowSheets', [OpResultController::class, 'flowSheets'])->name('flowSheets');   // 공정흐름표 ( 11-26 · 작업지시 창 )
            Route::get('/inputCandidates', [OpResultController::class, 'inputCandidates'])->name('inputCandidates');
            Route::get('/run/idles/{runIdx}', [OpResultController::class, 'idles'])->whereNumber('runIdx')->name('run.idles');   // 유휴 ( 12-01 )
            // 원자재출고 공정의 [출고] — 자재출고와 같은 처리를 공정실적 권한으로
            Route::get('/issuePlan/{woIdx}', [MaterialIssueController::class, 'plan'])->whereNumber('woIdx')->name('issuePlan');
            Route::get('/issueHistory/{woIdx}', [MaterialIssueController::class, 'history'])->whereNumber('woIdx')->name('issueHistory');
            Route::get('/returnPlan/{woIdx}', [MaterialIssueController::class, 'returnPlan'])->whereNumber('woIdx')->name('returnPlan');
        });
        Route::middleware($write)->group(function() {
            Route::post('/addRun', [OpResultController::class, 'addRun'])->name('addRun');
            // 작업 시작 / 종료 · 유휴 ( 12-01 )
            Route::post('/session/start', [OpResultController::class, 'sessionStart'])->name('session.start');
            Route::post('/session/cancel', [OpResultController::class, 'sessionCancel'])->name('session.cancel');
            Route::post('/session/idleStart', [OpResultController::class, 'sessionIdleStart'])->name('session.idleStart');   // 진행 중 유휴 ( 12-04 )
            Route::post('/session/idleStop', [OpResultController::class, 'sessionIdleStop'])->name('session.idleStop');
            Route::post('/run/idleAdd', [OpResultController::class, 'idleAdd'])->name('run.idleAdd');
            Route::post('/run/idleDelete', [OpResultController::class, 'idleDelete'])->name('run.idleDelete');
            Route::post('/run/editDate', [OpResultController::class, 'editRunDate'])->name('run.editDate');   // 실적 작업 시간만 수정 ( 11-25 )
            // 투입 LOT ( 공정 LOT 추적 — 실적LOT-설계 §5 ) : 나중에 더하기 · 해제
            Route::post('/addInputs', [OpResultController::class, 'addInputs'])->name('addInputs');
            Route::post('/cancelInput', [OpResultController::class, 'cancelInput'])->name('cancelInput');
            Route::post('/complete', [OpResultController::class, 'complete'])->name('complete');
            Route::post('/completeAll', [OpResultController::class, 'completeAll'])->name('completeAll');   // 모든 공정 완료 ( 11-12 )
            Route::post('/repairWip', [OpResultController::class, 'repairWip'])->name('repairWip');         // 현물 전환 ( 12-09 · 취소는 현물수정관리 )
            Route::post('/issueSave', [MaterialIssueController::class, 'save'])->name('issueSave');
            Route::post('/issueExtraAdd', [MaterialIssueController::class, 'extraAdd'])->name('issueExtraAdd');           // BOM 외 자재 줄 ( 11-13 )
            Route::post('/issueExtraRemove', [MaterialIssueController::class, 'extraRemove'])->name('issueExtraRemove');
            Route::post('/issueScan', [MaterialIssueController::class, 'scan'])->name('issueScan');                       // 바코드 · QR 스캔 ( 11-18 )
            Route::post('/returnSave', [MaterialIssueController::class, 'returnSave'])->name('returnSave');
            Route::post('/leftoverSave', [MaterialIssueController::class, 'leftoverSave'])->name('leftoverSave');   // 잔재 입고 ( 11-12 )
            Route::post('/issueEditDate', [MaterialIssueController::class, 'editDate'])->name('issue.editDate');   // 출고 · 반납 · 잔재 입고 일시만 수정 ( 11-25 )
        });
        Route::middleware($delete)->group(function() {
            Route::post('/issueCancel', [MaterialIssueController::class, 'cancel'])->name('issueCancel');
            Route::post('/returnCancel', [MaterialIssueController::class, 'returnCancel'])->name('returnCancel');
            Route::post('/leftoverCancel', [MaterialIssueController::class, 'leftoverCancel'])->name('leftoverCancel');
            Route::post('/cancelRun', [OpResultController::class, 'cancelRun'])->name('cancelRun');
            Route::post('/cancelComplete', [OpResultController::class, 'cancelComplete'])->name('cancelComplete');
            Route::post('/cancelLineDone', [OpResultController::class, 'cancelLineDone'])->name('cancelLineDone');
        });
    });

    // 재공관리 ( Production/WipManage — 메뉴 자재관리 > 재공관리 3010 ) — 조회만 · 공정 사이 반제품 ( WipService )
    Route::prefix('wip')->name('wip.')->middleware(MenuAuth::class . ':Production/WipManage,can_read')->group(function() {
        Route::get('/history', [WipController::class, 'history'])->name('history');
        Route::get('/formData', [WipController::class, 'formData'])->name('formData');
    });

    // 생산실적현황 ( Production/OpHistory — 메뉴 생산관리 > 생산실적현황 4003 ) — 조회만
    Route::prefix('op-history')->name('opHistory.')->middleware(MenuAuth::class . ':Production/OpHistory,can_read')->group(function() {
        Route::get('/list', [OpHistoryController::class, 'list'])->name('list');
        Route::get('/summary', [OpHistoryController::class, 'summary'])->name('summary');
        Route::get('/schedule', [OpHistoryController::class, 'schedule'])->name('schedule');   // 일정 ( 간트 · 11-23 )
        Route::get('/detail/{woIdx}', [OpHistoryController::class, 'detail'])->whereNumber('woIdx')->name('detail');
        Route::get('/formData', [OpHistoryController::class, 'formData'])->name('formData');
    });

    // 자재출고 ( Production/MaterialIssue — 메뉴는 자재관리 > 출고관리 3004 ) — 출고 · 출고 취소 · 반납 · 반납 취소 모두 can_write
    Route::prefix('material-issue')->name('materialIssue.')->group(function() {
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_read')->group(function() {
            Route::get('/list', [MaterialIssueController::class, 'list'])->name('list');
            Route::get('/plan/{woIdx}', [MaterialIssueController::class, 'plan'])->whereNumber('woIdx')->name('plan');
            Route::get('/history/{woIdx}', [MaterialIssueController::class, 'history'])->whereNumber('woIdx')->name('history');
            Route::get('/returnPlan/{woIdx}', [MaterialIssueController::class, 'returnPlan'])->whereNumber('woIdx')->name('returnPlan');
        });
        Route::middleware(MenuAuth::class . ':Production/MaterialIssue,can_write')->group(function() {
            Route::post('/save', [MaterialIssueController::class, 'save'])->name('save');
            Route::post('/extraAdd', [MaterialIssueController::class, 'extraAdd'])->name('extraAdd');           // BOM 외 자재 줄 ( 11-13 )
            Route::post('/extraRemove', [MaterialIssueController::class, 'extraRemove'])->name('extraRemove');
            Route::post('/scan', [MaterialIssueController::class, 'scan'])->name('scan');                       // 바코드 · QR 스캔 ( 11-18 )
            Route::post('/cancel', [MaterialIssueController::class, 'cancel'])->name('cancel');
            Route::post('/returnSave', [MaterialIssueController::class, 'returnSave'])->name('returnSave');
            Route::post('/returnCancel', [MaterialIssueController::class, 'returnCancel'])->name('returnCancel');
            Route::post('/leftoverSave', [MaterialIssueController::class, 'leftoverSave'])->name('leftoverSave');       // 잔재 입고 ( 11-12 )
            Route::post('/leftoverCancel', [MaterialIssueController::class, 'leftoverCancel'])->name('leftoverCancel');
            Route::post('/editDate', [MaterialIssueController::class, 'editDate'])->name('editDate');   // 출고 · 반납 · 잔재 입고 일시만 수정 ( 11-25 )
        });
    });
});
