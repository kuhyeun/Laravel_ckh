<?php

use Illuminate\Support\Facades\Route;
use MesCore\Basic\Controllers\CommonCodeController;
use MesCore\Basic\Controllers\ExcelLayoutController;
use MesCore\Basic\Controllers\SearchDefaultsController;
use MesCore\Basic\Controllers\GridSettingController;
use MesCore\Basic\Controllers\ItemSearchController;
use MesCore\Basic\Controllers\NotificationController;
use MesCore\Auth\Middleware\UserAuth;

// 업무 화면 공용 조회 API ( 로그인만 필요, 메뉴 권한과 무관 )
//   특정 메뉴에 속하지 않고 여러 화면이 함께 쓰는 기준 데이터 조회만 둔다 ( 등록·수정·삭제 금지 )

// 브라우저 탭 아이콘 ( 12-15 · 사이트설정 파비콘 ) — 로그인 화면도 쓰니 로그인 없이 · ?v=수정시각 이면 브라우저가 1년 저장
Route::get('/company-favicon', fn () => app(\MesCore\Config\Services\SiteConfigService::class)->imageResponse('favicon', request()->filled('v')))->name('companyFavicon');

Route::prefix('common')->name('common.')->middleware([UserAuth::class])->group(function() {
    Route::get('/codes', [CommonCodeController::class, 'codes'])->name('codes');

    // 자사 로고 ( 11-27 · 상단 · 모니터링 머리 — 자사정보관리 권한과 무관하게 보기만 · ?v= 는 캐시 깨기 · v 가 있으면 브라우저가 저장해 둔다 12-08 )
    Route::get('/company-logo', fn () => app(\MesCore\Config\Services\SiteConfigService::class)->imageResponse('logo', request()->filled('v')))->name('companyLogo');

    // 품목 고르기( ItemPicker 서버 모드 ) — 30개씩 · 찾기 · 고른 값 이름
    Route::get('/items/search', [ItemSearchController::class, 'search'])->name('items.search');

    // 공통 검색바( CMP-02 ) 기간 기본값 ( 정책 ui.search_range_* — 오늘 기준 )
    Route::get('/search-defaults', [SearchDefaultsController::class, 'defaults'])->name('searchDefaults');

    // 세션 연장 : 요청 자체가 세션의 마지막 활동 시각을 갱신한다 ( 만료 전 안내 배너의 [연장] )
    Route::post('/session/keep-alive', fn () => response()->json(['message' => 'Success']))->name('session.keepAlive');

    // 엑셀 양식 ( 업체 → 공통 순서로 파일을 찾는다 )
    Route::get('/excel/layouts', [ExcelLayoutController::class, 'layouts'])->name('excel.layouts');
    Route::get('/excel/template', [ExcelLayoutController::class, 'template'])->name('excel.template');

    // 그리드 열 설정 ( DataGrid setting-key ) — 예외로 쓰기가 있다 : 로그인한 사용자 자신의 화면 설정만 ( 업무 데이터 아님 )
    Route::get('/grid-setting', [GridSettingController::class, 'show'])->name('gridSetting.show');
    Route::post('/grid-setting', [GridSettingController::class, 'save'])->name('gridSetting.save');
    Route::post('/grid-setting/reset', [GridSettingController::class, 'reset'])->name('gridSetting.reset');

    // 내 알림 ( 상단 종 · 기준정보관리 > 알림관리 ) — 예외로 쓰기가 있다 : 로그인한 사용자 자신의 알림 읽음 표시만
    Route::prefix('notifications')->name('notifications.')->controller(NotificationController::class)->group(function () {
        Route::get('/summary', 'summary')->name('summary');
        Route::get('/form-data', 'formData')->name('formData');
        Route::get('/list', 'list')->name('list');
        Route::post('/read/{idx}', 'read')->whereNumber('idx')->name('read');
        Route::post('/read-all', 'readAll')->name('readAll');
    });
});
