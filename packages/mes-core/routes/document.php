<?php

use Illuminate\Support\Facades\Route;
use MesCore\Document\Controllers\DocumentController;
use MesCore\Document\Controllers\DrawingController;
use MesCore\Auth\Middleware\UserAuth;
use MesCore\Auth\Middleware\MenuAuth;

// DATA 관리 ( Document 모듈 ) 데이터 엔드포인트
//   페이지 렌더는 제네릭 라우터( url_path → page_component )가 처리한다
//   문서관리 파일의 올리기 · 받기 · 삭제는 공용 첨부 API( routes/attachment.php — ref_type doc_folder )

Route::prefix('document')->name('document.')->middleware([UserAuth::class])->group(function() {

    // 문서관리 ( Document/DocumentManage ) — 폴더 만들기 · 이름 바꾸기 · 삭제 · 파일 옮기기 ( 폴더 옮기기는 없음 — 사용자 결정 11-10 )
    Route::prefix('docs')->name('docs.')->group(function() {
        $docRead   = MenuAuth::class . ':Document/DocumentManage,can_read';
        $docWrite  = MenuAuth::class . ':Document/DocumentManage,can_write';
        $docDelete = MenuAuth::class . ':Document/DocumentManage,can_delete';

        Route::middleware($docRead)->group(function() {
            Route::get('/folders', [DocumentController::class, 'folders'])->name('folders');
        });
        Route::middleware($docWrite)->group(function() {
            Route::post('/folder/save', [DocumentController::class, 'save'])->name('folder.save');
            Route::post('/files/move', [DocumentController::class, 'moveFiles'])->name('files.move');
        });
        Route::middleware($docDelete)->group(function() {
            Route::post('/folder/delete', [DocumentController::class, 'delete'])->name('folder.delete');
        });
    });

    // CAD DATA 관리 · NC DATA 관리 ( 12-01 · 품목별 파일 — 파일은 공용 첨부 API ref_type item_cad · item_nc )
    Route::get('/cad/items', [\MesCore\Document\Controllers\ItemDataController::class, 'cadItems'])->middleware(MenuAuth::class . ':Document/CadDataManage,can_read')->name('cad.items');
    Route::get('/nc/items', [\MesCore\Document\Controllers\ItemDataController::class, 'ncItems'])->middleware(MenuAuth::class . ':Document/NcDataManage,can_read')->name('nc.items');

    // 성적서 관리 ( Document/CertManage · 12-01 ) — [수주] 파일 올리기 · 지우기는 공용 첨부 API( sales_order 에 이 화면 권한도 등록 ) · [LOT] 조회 · 받기만
    Route::prefix('cert')->name('cert.')->middleware(MenuAuth::class . ':Document/CertManage,can_read')->group(function() {
        Route::get('/orders', [\MesCore\Document\Controllers\CertController::class, 'orders'])->name('orders');
        Route::get('/lots', [\MesCore\Document\Controllers\CertController::class, 'lots'])->name('lots');
        Route::get('/lotGroups', [\MesCore\Document\Controllers\CertController::class, 'lotGroups'])->name('lotGroups');   // LOT 목록 ( 12-02 )
        Route::get('/download/{attachmentIdx}', [\MesCore\Document\Controllers\CertController::class, 'download'])->whereNumber('attachmentIdx')->name('download');
    });

    // 도면 버전 관리 ( Document/DrawingManage · 11-27 ) — 파일 올리기 · 받기 · 삭제는 공용 첨부 API( ref_type drawing_version )
    Route::prefix('drawing')->name('drawing.')->group(function() {
        $read   = MenuAuth::class . ':Document/DrawingManage,can_read';
        $write  = MenuAuth::class . ':Document/DrawingManage,can_write';
        $delete = MenuAuth::class . ':Document/DrawingManage,can_delete';

        Route::middleware($read)->group(function() {
            Route::get('/items', [DrawingController::class, 'items'])->name('items');
            Route::get('/versions/{itemIdx}', [DrawingController::class, 'versions'])->whereNumber('itemIdx')->name('versions');
        });
        Route::post('/save', [DrawingController::class, 'save'])->middleware($write)->name('save');
        Route::post('/delete', [DrawingController::class, 'delete'])->middleware($delete)->name('delete');
    });
});
