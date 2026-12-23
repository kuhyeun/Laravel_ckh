<?php

use Illuminate\Support\Facades\Route;
use MesCore\Config\Controllers\ItemController;
use MesCore\Config\Controllers\PartnerController;
use MesCore\Config\Controllers\ProcessController;
use MesCore\Config\Controllers\EquipmentController;
use MesCore\Config\Controllers\EquipmentLayoutController;
use MesCore\Config\Controllers\WarehouseController;
use MesCore\Config\Controllers\RoutingController;
use MesCore\Config\Controllers\BomController;
use MesCore\Config\Controllers\InspectionItemController;
use MesCore\Config\Controllers\InspectionSpecController;
use MesCore\Config\Controllers\LeadTimeController;
use MesCore\Config\Controllers\LotRuleController;
use MesCore\Config\Controllers\SiteConfigController;
use MesCore\Config\Controllers\DocTemplateController;
use MesCore\Config\Controllers\NotificationPrefController;
use MesCore\Config\Controllers\NoticeController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 기준정보관리 ( Config 모듈 ) 데이터 엔드포인트
//   페이지 렌더는 제네릭 라우터( url_path → page_component )가 처리한다.
//   권한은 각 화면( page_component )의 메뉴 권한으로 검사 → 조회 can_read / 등록·수정 can_write
//   기준정보는 물리 삭제하지 않는다 → 삭제 라우트는 미사용 처리( is_use = N ), 권한은 can_delete

Route::prefix('config')->name('config.')->middleware([UserAuth::class])->group(function() {

    // 품목관리 ( Config/ItemManage )
    Route::prefix('item')->name('item.')->group(function() {
        $itemRead   = MenuAuth::class . ':Config/ItemManage,can_read';
        $itemWrite  = MenuAuth::class . ':Config/ItemManage,can_write';
        $itemDelete = MenuAuth::class . ':Config/ItemManage,can_delete';

        Route::middleware($itemRead)->group(function() {
            Route::get('/list', [ItemController::class, 'list'])->name('list');
            Route::get('/show/{itemIdx}', [ItemController::class, 'show'])->whereNumber('itemIdx')->name('show');
            Route::get('/bom/{itemIdx}', [ItemController::class, 'bom'])->whereNumber('itemIdx')->name('bom');   // 품목 상세 [BOM] · [사용처] 탭 ( 12-22 · 조회만 )
            Route::get('/bomTree/{itemIdx}', [ItemController::class, 'bomTree'])->whereNumber('itemIdx')->name('bomTree');   // 그 탭의 트리 ( BomTree readonly )
            // 품목 모달용 : 라우팅 · 자재 선택지 + 주 자재( BOM ) 현황
            Route::get('/formData', [ItemController::class, 'formData'])->name('formData');
            Route::get('/routingTemplate/{routingIdx}', [ItemController::class, 'routingTemplate'])->whereNumber('routingIdx')->name('routingTemplate');
        });

        Route::middleware($itemWrite)->group(function() {
            Route::post('/save', [ItemController::class, 'save'])->name('save');
            Route::post('/quickMaterial', [ItemController::class, 'quickMaterial'])->name('quickMaterial');
            Route::post('/quickItemMaterial', [ItemController::class, 'quickItemMaterial'])->name('quickItemMaterial');   // 수주 [자재] 창의 재질 칸 ( 12-17 )
            Route::post('/quickSpec', [ItemController::class, 'quickSpec'])->name('quickSpec');
            // 엑셀 일괄 등록 ( 검증 · 반영 )
            Route::post('/import/validate', [ItemController::class, 'importValidate'])->name('import.validate');
            Route::post('/import/commit', [ItemController::class, 'importCommit'])->name('import.commit');
        });

        Route::middleware($itemDelete)->group(function() {
            Route::post('/delete', [ItemController::class, 'deleteMany'])->name('del');
        });
    });

    // 거래처관리 ( Config/PartnerManage )
    Route::prefix('partner')->name('partner.')->group(function() {
        $partnerRead   = MenuAuth::class . ':Config/PartnerManage,can_read';
        $partnerWrite  = MenuAuth::class . ':Config/PartnerManage,can_write';
        $partnerDelete = MenuAuth::class . ':Config/PartnerManage,can_delete';

        Route::middleware($partnerRead)->group(function() {
            Route::get('/list', [PartnerController::class, 'list'])->name('list');
            Route::get('/show/{partnerIdx}', [PartnerController::class, 'show'])->whereNumber('partnerIdx')->name('show');
            // 거래처 폼의 정책 칸 ( 입고검사 덮어쓰기 )
            Route::get('/policies', [PartnerController::class, 'policies'])->name('policies');
        });

        Route::middleware($partnerWrite)->group(function() {
            Route::post('/save', [PartnerController::class, 'save'])->name('save');
            // 엑셀 일괄 등록 ( 검증 · 반영 )
            Route::post('/import/validate', [PartnerController::class, 'importValidate'])->name('import.validate');
            Route::post('/import/commit', [PartnerController::class, 'importCommit'])->name('import.commit');
        });

        Route::middleware($partnerDelete)->group(function() {
            Route::post('/delete', [PartnerController::class, 'deleteMany'])->name('del');
        });
    });

    // 공정관리 ( Config/ProcessManage )
    Route::prefix('process')->name('process.')->group(function() {
        $processRead   = MenuAuth::class . ':Config/ProcessManage,can_read';
        $processWrite  = MenuAuth::class . ':Config/ProcessManage,can_write';
        $processDelete = MenuAuth::class . ':Config/ProcessManage,can_delete';

        Route::middleware($processRead)->group(function() {
            Route::get('/list', [ProcessController::class, 'list'])->name('list');
            Route::get('/show/{processIdx}', [ProcessController::class, 'show'])->whereNumber('processIdx')->name('show');
            // 공정 화면의 설비 선택지 ( 설비관리 권한 없이도 조회 가능 )
            Route::get('/equipments', [ProcessController::class, 'equipmentOptions'])->name('equipments');
            Route::get('/partners', [ProcessController::class, 'partnerOptions'])->name('partners');   // 기본 외주처 선택지 ( 11-25 )
            Route::get('/equipUsage', [ProcessController::class, 'equipUsage'])->name('equipUsage');   // 후보에서 빼려는 설비를 지정한 공정 줄 ( 11-30 )
        });

        Route::middleware($processWrite)->group(function() {
            Route::post('/save', [ProcessController::class, 'save'])->name('save');
        });

        Route::middleware($processDelete)->group(function() {
            Route::post('/delete', [ProcessController::class, 'deleteMany'])->name('del');
        });
    });

    // BOM관리 ( Config/BomManage )
    Route::prefix('bom')->name('bom.')->group(function() {
        $bomRead  = MenuAuth::class . ':Config/BomManage,can_read';
        $bomWrite = MenuAuth::class . ':Config/BomManage,can_write';

        Route::middleware($bomRead)->group(function() {
            Route::get('/items', [BomController::class, 'items'])->name('items');
            Route::get('/versions/{itemIdx}', [BomController::class, 'versions'])->whereNumber('itemIdx')->name('versions');
            Route::get('/show/{bomIdx}', [BomController::class, 'show'])->whereNumber('bomIdx')->name('show');
            Route::get('/routingLines/{itemIdx}', [BomController::class, 'routingLines'])->whereNumber('itemIdx')->name('routingLines');
            Route::get('/tree/{itemIdx}', [BomController::class, 'tree'])->whereNumber('itemIdx')->name('tree');   // 트리 보기 ( 11-12 )
        });

        Route::middleware($bomWrite)->group(function() {
            Route::post('/save', [BomController::class, 'save'])->name('save');
            Route::post('/saveTree', [BomController::class, 'saveTree'])->name('saveTree');   // 트리에서 저장 ( 11-12 )
            Route::post('/activate', [BomController::class, 'activate'])->name('activate');
            Route::post('/approve', [BomController::class, 'approve'])->name('approve');
            Route::post('/copyVersion', [BomController::class, 'copyVersion'])->name('copyVersion');
        });
    });

    // 공정라우팅관리 ( Config/RoutingManage )
    Route::prefix('routing')->name('routing.')->group(function() {
        $routingRead   = MenuAuth::class . ':Config/RoutingManage,can_read';
        $routingWrite  = MenuAuth::class . ':Config/RoutingManage,can_write';
        $routingDelete = MenuAuth::class . ':Config/RoutingManage,can_delete';

        Route::middleware($routingRead)->group(function() {
            Route::get('/list', [RoutingController::class, 'list'])->name('list');
            Route::get('/show/{routingIdx}', [RoutingController::class, 'show'])->whereNumber('routingIdx')->name('show');
            // 라우팅 화면의 공정 선택지 ( 공정관리 권한 없이도 조회 가능 )
            Route::get('/processes', [RoutingController::class, 'processOptions'])->name('processes');
            Route::get('/derived/{routingIdx}', [RoutingController::class, 'derived'])->whereNumber('routingIdx')->name('derived');   // 이 틀을 쓰는 품목
        });

        Route::middleware($routingWrite)->group(function() {
            Route::post('/save', [RoutingController::class, 'save'])->name('save');
            Route::post('/applyToItems', [RoutingController::class, 'applyToItems'])->name('applyToItems');   // 틀 → 품목 라우팅 일괄 반영
        });

        Route::middleware($routingDelete)->group(function() {
            Route::post('/delete', [RoutingController::class, 'deleteMany'])->name('del');
        });
    });

    // 창고관리 ( Config/WarehouseManage )
    Route::prefix('warehouse')->name('warehouse.')->group(function() {
        $warehouseRead   = MenuAuth::class . ':Config/WarehouseManage,can_read';
        $warehouseWrite  = MenuAuth::class . ':Config/WarehouseManage,can_write';
        $warehouseDelete = MenuAuth::class . ':Config/WarehouseManage,can_delete';

        Route::middleware($warehouseRead)->group(function() {
            Route::get('/list', [WarehouseController::class, 'list'])->name('list');
        });

        Route::middleware($warehouseWrite)->group(function() {
            Route::post('/save', [WarehouseController::class, 'save'])->name('save');
        });

        Route::middleware($warehouseDelete)->group(function() {
            Route::post('/delete', [WarehouseController::class, 'deleteMany'])->name('del');
        });
    });

    // 설비관리 ( Config/EquipmentManage )
    Route::prefix('equipment')->name('equipment.')->group(function() {
        $equipmentRead   = MenuAuth::class . ':Config/EquipmentManage,can_read';
        $equipmentWrite  = MenuAuth::class . ':Config/EquipmentManage,can_write';
        $equipmentDelete = MenuAuth::class . ':Config/EquipmentManage,can_delete';

        Route::middleware($equipmentRead)->group(function() {
            Route::get('/list', [EquipmentController::class, 'list'])->name('list');
            Route::get('/layout', [EquipmentLayoutController::class, 'layout'])->name('layout');
            Route::get('/models', [EquipmentLayoutController::class, 'models'])->name('models');
            Route::get('/models/{id}', [EquipmentLayoutController::class, 'model'])->where('id', '[a-f0-9]{64}')->name('models.show');
        });

        Route::middleware($equipmentWrite)->group(function() use ($equipmentDelete) {
            Route::post('/save', [EquipmentController::class, 'save'])->name('save');
            Route::post('/layout', [EquipmentLayoutController::class, 'save'])->name('layout.save');
            Route::post('/layout/manage', [EquipmentLayoutController::class, 'manage'])->name('layout.manage');
            Route::post('/models', [EquipmentLayoutController::class, 'upload'])->name('models.upload');
            Route::delete('/models/{id}', [EquipmentLayoutController::class, 'delete'])
                ->middleware($equipmentDelete)->where('id', '[a-f0-9]{64}')->name('models.delete');
        });

        Route::middleware($equipmentDelete)->group(function() {
            Route::post('/delete', [EquipmentController::class, 'deleteMany'])->name('del');
        });
    });

    // 검사항목관리 ( Config/InspectionItemManage )
    Route::prefix('inspection-item')->name('inspection_item.')->group(function() {
        $inspectionItemRead   = MenuAuth::class . ':Config/InspectionItemManage,can_read';
        $inspectionItemWrite  = MenuAuth::class . ':Config/InspectionItemManage,can_write';
        $inspectionItemDelete = MenuAuth::class . ':Config/InspectionItemManage,can_delete';

        Route::middleware($inspectionItemRead)->group(function() {
            Route::get('/list', [InspectionItemController::class, 'list'])->name('list');
        });

        Route::middleware($inspectionItemWrite)->group(function() {
            Route::post('/save', [InspectionItemController::class, 'save'])->name('save');
        });

        Route::middleware($inspectionItemDelete)->group(function() {
            Route::post('/delete', [InspectionItemController::class, 'deleteMany'])->name('del');
        });
    });

    // 검사기준서관리 ( Config/InspectionSpecManage )
    Route::prefix('inspection-spec')->name('inspection_spec.')->group(function() {
        $inspectionSpecRead   = MenuAuth::class . ':Config/InspectionSpecManage,can_read';
        $inspectionSpecWrite  = MenuAuth::class . ':Config/InspectionSpecManage,can_write';
        $inspectionSpecDelete = MenuAuth::class . ':Config/InspectionSpecManage,can_delete';

        Route::middleware($inspectionSpecRead)->group(function() {
            Route::get('/list', [InspectionSpecController::class, 'list'])->name('list');
            Route::get('/show/{specIdx}', [InspectionSpecController::class, 'show'])->whereNumber('specIdx')->name('show');
            // 기준서 화면용 : 품목 · 검사항목 마스터 선택지
            Route::get('/options', [InspectionSpecController::class, 'options'])->name('options');
            Route::get('/sheets', [InspectionSpecController::class, 'sheets'])->name('sheets');   // [인쇄] ( 문서 양식의 검사기준서 · 11-18 )
        });

        Route::middleware($inspectionSpecWrite)->group(function() {
            Route::post('/save', [InspectionSpecController::class, 'save'])->name('save');
        });

        Route::middleware($inspectionSpecDelete)->group(function() {
            Route::post('/delete', [InspectionSpecController::class, 'deleteMany'])->name('del');
        });
    });

    // 제조리드타임관리 ( Config/LeadTimeManage )
    Route::prefix('lead-time')->name('lead_time.')->group(function() {
        $leadTimeRead   = MenuAuth::class . ':Config/LeadTimeManage,can_read';
        $leadTimeWrite  = MenuAuth::class . ':Config/LeadTimeManage,can_write';
        $leadTimeDelete = MenuAuth::class . ':Config/LeadTimeManage,can_delete';

        Route::middleware($leadTimeRead)->group(function() {
            Route::get('/list', [LeadTimeController::class, 'list'])->name('list');
            // 등록 모달용 품목 선택지
            Route::get('/items', [LeadTimeController::class, 'itemOptions'])->name('items');
        });

        Route::middleware($leadTimeWrite)->group(function() {
            Route::post('/save', [LeadTimeController::class, 'save'])->name('save');
        });

        Route::middleware($leadTimeDelete)->group(function() {
            Route::post('/delete', [LeadTimeController::class, 'deleteMany'])->name('del');
        });
    });

    // 기타 설정 ( Config/EtcSetting · 11-27 ) — LOT 규칙 · 라벨 양식 · 문서 양식 탭 · 권한은 이 메뉴 하나
    //   tabs : 보일 탭 ( 기능 스위치 ) · 예전 메뉴 주소( /config/lot-rule · /config/label-template · /config/doc-template )는 그 탭으로 보낸다
    Route::get('/etc/tabs', [\MesCore\Config\Controllers\EtcSettingController::class, 'tabs'])->middleware(MenuAuth::class . ':Config/EtcSetting,can_read')->name('etc.tabs');
    Route::get('/lot-rule', fn () => redirect('/config/etc?tab=lot'))->name('etc.oldLot');
    Route::get('/label-template', fn () => redirect('/config/etc?tab=label'))->name('etc.oldLabel');
    Route::get('/doc-template', fn () => redirect('/config/etc?tab=doc'))->name('etc.oldDoc');

    // LOT 규칙 ( 기타 설정 탭 · 전에는 Config/LotRuleManage 메뉴 )
    Route::prefix('lot-rule')->name('lot_rule.')->group(function() {
        $lotRuleRead   = MenuAuth::class . ':Config/EtcSetting,can_read';
        $lotRuleWrite  = MenuAuth::class . ':Config/EtcSetting,can_write';
        $lotRuleDelete = MenuAuth::class . ':Config/EtcSetting,can_delete';

        Route::middleware($lotRuleRead)->group(function() {
            Route::get('/list', [LotRuleController::class, 'list'])->name('list');
        });

        Route::middleware($lotRuleWrite)->group(function() {
            Route::post('/save', [LotRuleController::class, 'save'])->name('save');
        });

        Route::middleware($lotRuleDelete)->group(function() {
            Route::post('/delete', [LotRuleController::class, 'deleteMany'])->name('del');
        });
    });

    // 사이트설정 ( Config/SiteConfig ) — 회사 정보 · 거래명세서 · 직인 / 로고 이미지
    Route::prefix('site')->name('site.')->group(function() {
        $siteRead  = MenuAuth::class . ':Config/SiteConfig,can_read';
        $siteWrite = MenuAuth::class . ':Config/SiteConfig,can_write';

        Route::middleware($siteRead)->group(function() {
            Route::get('/data', [SiteConfigController::class, 'data'])->name('data');
            Route::get('/image/{kind}', [SiteConfigController::class, 'image'])->whereIn('kind', \MesCore\Config\Services\SiteConfigService::IMAGES)->name('image');
        });

        Route::middleware($siteWrite)->group(function() {
            Route::post('/save', [SiteConfigController::class, 'save'])->name('save');
            Route::post('/image/{kind}', [SiteConfigController::class, 'uploadImage'])->whereIn('kind', \MesCore\Config\Services\SiteConfigService::IMAGES)->name('image.upload');
            Route::post('/image/{kind}/delete', [SiteConfigController::class, 'deleteImage'])->whereIn('kind', \MesCore\Config\Services\SiteConfigService::IMAGES)->name('image.delete');
        });
    });

    // 문서 양식 ( 기타 설정 탭 · 11-18 · 11-27 권한 = Config/EtcSetting ) — A4 문서( 발주서 · 출하지시서 ) 배치
    Route::prefix('doc-template')->name('docTemplate.')->group(function() {
        Route::get('/list', [DocTemplateController::class, 'list'])->middleware(MenuAuth::class . ':Config/EtcSetting,can_read')->name('list');
        Route::post('/save', [DocTemplateController::class, 'save'])->middleware(MenuAuth::class . ':Config/EtcSetting,can_write')->name('save');
        Route::post('/delete', [DocTemplateController::class, 'delete'])->middleware(MenuAuth::class . ':Config/EtcSetting,can_delete')->name('del');
    });

    // 공지사항 ( Config/NoticeManage · 11-27 ) — 모니터링 화면 아래 흐르는 공지 · 흐름 시간 ( 목록에서 뺀 공지 삭제는 컨트롤러가 삭제 권한을 본다 )
    Route::prefix('notice')->name('notice.')->group(function() {
        Route::get('/data', [NoticeController::class, 'data'])->middleware(MenuAuth::class . ':Config/NoticeManage,can_read')->name('data');
        Route::post('/save', [NoticeController::class, 'save'])->middleware(MenuAuth::class . ':Config/NoticeManage,can_write')->name('save');
        // 긴급 공지 ( 11-27 ) — 띄우기 · 내리기
        Route::post('/urgent', [NoticeController::class, 'urgent'])->middleware(MenuAuth::class . ':Config/NoticeManage,can_write')->name('urgent');
        Route::post('/urgent/stop', [NoticeController::class, 'urgentStop'])->middleware(MenuAuth::class . ':Config/NoticeManage,can_write')->name('urgentStop');
        Route::get('/urgent/history', [NoticeController::class, 'urgentHistory'])->middleware(MenuAuth::class . ':Config/NoticeManage,can_read')->name('urgentHistory');   // 지난 긴급 공지 창 ( 12-03 )
    });

    // 알림관리 ( Config/NotificationManage · 11-23 ) — 사용자 × 알림 종류 받기 설정 ( 내 알림 목록은 common.notifications.* )
    Route::prefix('notification-pref')->name('notificationPref.')->group(function() {
        Route::get('/list', [NotificationPrefController::class, 'list'])->middleware(MenuAuth::class . ':Config/NotificationManage,can_read')->name('list');
        Route::post('/save', [NotificationPrefController::class, 'save'])->middleware(MenuAuth::class . ':Config/NotificationManage,can_write')->name('save');
    });
});
