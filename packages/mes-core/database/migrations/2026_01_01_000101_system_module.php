<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 모듈 사용 ( 12-21 · 시스템 설정 > 모듈 ) — 업체마다 켜고 끄는 모듈을 DB 로 ( 전에는 config/mes.php modules — 바꾸려면 파일 수정 · 다시 빌드 )
//   모듈 = 최상위 메뉴의 module_code · 줄이 없으면 config/mes.php modules 에 있을 때 켜짐 ( 새 설치 기본값 )
//   기존 서버 : 지금 메뉴의 모듈을 mes.php 기준으로 채운다 → 지금 보이는 메뉴 그대로 ( 목록에 없던 모듈은 꺼짐 )
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('system_module')) {
            Schema::create('system_module', function (Blueprint $table) {
                $table->string('module_code', 50)->primary()->comment('모듈 코드 ( 메뉴 module_code )');
                $table->char('is_use', 1)->default('Y')->comment('Y 사용 / N 안 씀 ( 메뉴 · 권한에서 뺀다 )');
                $table->integer('update_account_idx')->nullable();
                $table->dateTime('update_datetime')->nullable();
                $table->comment('모듈 사용 ( 시스템 설정 > 모듈 )');
            });
        }
        \MesCore\Menu\Services\ModuleService::fillMissing();
    }

    public function down(): void {
        Schema::dropIfExists('system_module');
    }
};
