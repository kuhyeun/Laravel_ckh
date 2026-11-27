<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 도면 버전 관리 ( 11-27 · DATA 관리 > 도면 버전 관리 11001 ) — 제품 품목마다 도면 버전 · 버전마다 첨부파일 여러 개 ( attachment ref_type drawing_version )
//   버전 번호 : 비우면 V1 · V2 … ( 그 품목의 V+숫자 중 가장 큰 수 + 1 ) · 직접 입력 가능 · 같은 품목 안에서 같은 번호 없음
//   최신 = 가장 나중에 등록한 버전 ( 번호는 직접 넣을 수 있어 순서를 알 수 없으므로 )
//   메뉴 11001( 「도면 버전 관리 ( 미개발 )」 · 페이지 없음 )에 화면을 붙인다
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('drawing_version')) {
            Schema::create('drawing_version', function (Blueprint $table) {
                $table->id('drawing_version_idx')->comment('도면 버전 IDX');
                $table->foreignId('item_idx')->comment('품목')->constrained(table: 'item', column: 'item_idx')->restrictOnDelete();
                $table->string('version_no', 30)->comment('버전 번호 ( 비우면 V1 · V2 … · 직접 입력 가능 )');
                $table->string('remark', 500)->nullable()->comment('비고 ( 변경 내용 )');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');
                $table->unique(['item_idx', 'version_no']);
                $table->comment('도면 버전 ( 파일은 attachment ref_type drawing_version )');
            });
        }

        // 메뉴 11001 에 화면을 붙인다 ( 이름의 「 ( 미개발 )」 을 뗀다 )
        DB::table('system_menu')->where('menu_code', '11001')->whereNull('page_component')->update([
            'menu_name'      => '도면 버전 관리',
            'url_path'       => '/document/drawing',
            'page_component' => 'Document/DrawingManage',
            'update_datetime' => now(),
        ]);
        if (class_exists(\MesCore\Menu\Services\MenuPermissionService::class)) {
            app(\MesCore\Menu\Services\MenuPermissionService::class)->bumpVersion();
        }
    }

    public function down(): void {
        Schema::dropIfExists('drawing_version');
    }
};
