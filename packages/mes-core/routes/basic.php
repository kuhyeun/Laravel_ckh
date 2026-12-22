<?php

use Illuminate\Support\Facades\Route;
use MesCore\Basic\Controllers\SampleController;
use MesCore\Basic\Controllers\CodeController;
use MesCore\Basic\Controllers\ConfigController;
use MesCore\Basic\Controllers\MemberController;
use MesCore\Basic\Controllers\MemberAuthController;
use MesCore\Basic\Controllers\ActivityLogController;
use MesCore\Auth\Middleware\AdminAuth;
use MesCore\Auth\Middleware\LevelAuth;
use MesCore\Auth\Middleware\MenuAuth;

// 페이지 렌더는 제네릭 라우터( url_path 기반, CoreServiceProvider 의 Route::fallback )가 처리한다.
// 이 파일에는 데이터/도구 엔드포인트만 남긴다.

Route::middleware([AdminAuth::class])->group(function() {
    Route::prefix('basic')->name('basic.')->middleware(LevelAuth::class . ':1')->group(function() {

        // 시스템 설정 ( SystemConfig 페이지 ). 저장은 해당 페이지 권한(can_write) 검사
        // MenuAuth 는 page_component 로 menu_code 를 조회 → 코드가 바뀌어도 여기 안 고쳐도 됨
        Route::prefix('config')->name('config.')->group(function() {
            Route::get('/datas', [ConfigController::class, 'getData'])->name('datas');
            Route::post('/save', [ConfigController::class, 'save'])->middleware(MenuAuth::class . ':Basic/SystemConfig,can_write')->name('save');
            // 모듈 사용 ( 12-21 · 「모듈」 탭 ) — 저장은 시스템 계정만 ( 컨트롤러 )
            Route::get('/modules', [ConfigController::class, 'modules'])->middleware(MenuAuth::class . ':Basic/SystemConfig,can_read')->name('modules');
            Route::post('/modules', [ConfigController::class, 'saveModules'])->middleware(MenuAuth::class . ':Basic/SystemConfig,can_write')->name('modules.save');
        });
        
        // 활동 로그 ( ActivityLog 페이지 · 조회 전용 — 11-12 )
        Route::prefix('activity')->name('activity.')->middleware(MenuAuth::class . ':Basic/ActivityLog,can_read')->group(function() {
            Route::get('/formData', [ActivityLogController::class, 'formData'])->name('formData');
            Route::get('/list', [ActivityLogController::class, 'list'])->name('list');
            Route::get('/show/{idx}', [ActivityLogController::class, 'show'])->whereNumber('idx')->name('show');
            // 백업 파일 ( 12-22 · 보관 기간이 지나 옮긴 달별 파일 ) — 목록 · 내려받기( 풀어서 CSV )
            Route::get('/archives', [ActivityLogController::class, 'archives'])->name('archives');
            Route::get('/archives/{name}', [ActivityLogController::class, 'archiveDownload'])->where('name', '\d{4}-\d{2}\.csv\.gz')->name('archives.download');
        });

        // 공통 코드관리 ( CodeManage 페이지 ). 등록·수정·삭제는 해당 페이지 권한 검사
        Route::prefix('code')->name('code.')->group(function() {
            $codeWrite  = MenuAuth::class . ':Basic/CodeManage,can_write';
            $codeDelete = MenuAuth::class . ':Basic/CodeManage,can_delete';

            Route::get('/groups', [CodeController::class, 'groups'])->name('groups');
            Route::get('/codes',  [CodeController::class, 'codes'])->name('codes');

            Route::middleware($codeWrite)->group(function() {
                Route::post('/saveGroup', [CodeController::class, 'saveGroup'])->name('group.save');
                Route::post('/saveCodes', [CodeController::class, 'saveCodes'])->name('saveMany');
            });

            Route::middleware($codeDelete)->group(function() {
                Route::post('/deleteGroup', [CodeController::class, 'deleteGroup'])->name('group.del');
                Route::post('/deleteCodes', [CodeController::class, 'deleteCodes'])->name('del');
            });
        });

        // 사용자관리 ( Member 페이지 ). 조회=read / 등록·수정=write / 삭제=delete 권한 검사
        Route::prefix('mem')->name('mem.')->group(function() {
            $memRead   = MenuAuth::class . ':Basic/Member,can_read';
            $memWrite  = MenuAuth::class . ':Basic/Member,can_write';
            $memDelete = MenuAuth::class . ':Basic/Member,can_delete';

            Route::middleware($memRead)->group(function() {
                Route::get('/member/list', [MemberController::class, 'list'])->name('list');
            });
            Route::middleware($memWrite)->group(function() {
                Route::post('/member/save', [MemberController::class, 'save'])->name('save');
            });
            Route::middleware($memDelete)->group(function() {
                Route::post('/member/delete', [MemberController::class, 'delete'])->name('del');
                Route::post('/member/deleteMany', [MemberController::class, 'deleteMany'])->name('del.many');
            });
        });

        // 사용자 권한 관리 ( MemberAuth 페이지 ). 조회=read / 저장=write
        Route::prefix('memauth')->name('memauth.')->group(function() {
            $authRead  = MenuAuth::class . ':Basic/MemberAuth,can_read';
            $authWrite = MenuAuth::class . ':Basic/MemberAuth,can_write';

            Route::middleware($authRead)->group(function() {
                Route::get('/users', [MemberAuthController::class, 'users'])->name('users');
                Route::get('/menus/{accountIdx}', [MemberAuthController::class, 'menus'])->name('menus');
                Route::get('/templates', [MemberAuthController::class, 'templates'])->name('templates');
            });
            Route::middleware($authWrite)->group(function() {
                Route::post('/save', [MemberAuthController::class, 'save'])->name('save');
                Route::post('/applyTemplate', [MemberAuthController::class, 'applyTemplate'])->name('template.apply');
                Route::post('/saveTemplate', [MemberAuthController::class, 'saveTemplate'])->name('template.save');
                // 템플릿 관리 탭 ( 11-13 ) — 직접 고치기 · 복사 · 일괄 지정 · 개인 지정 초기화
                Route::post('/template/edit', [MemberAuthController::class, 'templateSave'])->name('template.edit');
                Route::post('/template/copy', [MemberAuthController::class, 'templateCopy'])->name('template.copy');
                Route::post('/template/assign', [MemberAuthController::class, 'assignTemplate'])->name('template.assign');
                Route::post('/overrides/reset', [MemberAuthController::class, 'resetOverrides'])->name('overrides.reset');
            });
            Route::middleware($authRead)->get('/template/menus', [MemberAuthController::class, 'templateMenus'])->name('template.menus');
            Route::middleware(MenuAuth::class . ':Basic/MemberAuth,can_delete')->post('/template/delete', [MemberAuthController::class, 'templateDelete'])->name('template.del');
        });
    });

    // 샘플 API 테스트 엔드포인트 ( ApiSample 페이지가 호출 )
    Route::middleware(LevelAuth::class . ':0')->prefix('dev')->name('dev.')->group(function() {
        Route::get('/apiGet', [SampleController::class, 'apiGet'])->name('apiGet');
        Route::post('/apiPost', [SampleController::class, 'apiPost'])->name('apiPost');
    });
});
