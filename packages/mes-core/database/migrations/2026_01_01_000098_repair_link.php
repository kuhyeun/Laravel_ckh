<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// 현물수정 재설계 2차 1단계 ( 12-15 ) — docs/현물수정-재설계-2차.md
//   현장 순서 = 현물수정 수주 먼저 · 현물은 나중에 들어와 수주 줄에 연결 ( 어느 쪽이 먼저든 )
//   repair_link            : 현물 입고 줄( stock_txn_line · IN_REPAIR 의 + 줄 ) ↔ 현물수정 수주 줄 · 수량
//                            입고 줄 하나를 여러 수주 줄에 나눠 연결 · 같은 두 줄은 한 행( 다시 연결하면 수량 + )
//                            issued_qty = 그 연결분 중 생산( 첫 수량 공정 종료 )에 자동 출고된 수량 — 해제 · 입고 취소를 막는 기준
//   work_order_op.repair_qty : 공정 중 현물 전환 — 그 공정 실적 중 현물로 넘긴 수량 ( 실적 숫자는 그대로 · 다음 공정 한도에서 뺀다 )
//   wip_txn.kind REPAIR    : 재공 이력 「현물 전환」 ( 그 공정 −수량 ) · repair_line_idx = 현물 입고 줄 ( 전환 공정 하나 = 입고 줄 하나 · 취소 때 되돌림 )
//   자동 출고 ( 5단계 ) : 현물수정 지시의 현물품 투입 공정 실적 저장 때 연결된 현물 LOT 을 출고( ISSUE_WO )
//     stock_txn.repair_run_idx       = 그 출고를 만든 실적 ( 실적 취소 때 같이 취소 )
//     stock_txn_line.repair_link_idx = 그 출고 줄이 쓴 연결 ( 취소 때 연결의 issued_qty 를 되돌림 )
//   기존 데이터는 리셋 → 1차 방식 호환 없음
return new class extends Migration {

    public function up(): void {
        if (!Schema::hasTable('repair_link')) {
            Schema::create('repair_link', function (Blueprint $table) {
                $table->id('repair_link_idx')->comment('현물 연결 IDX');
                $table->unsignedBigInteger('stock_txn_line_idx')->comment('현물 입고 줄 ( IN_REPAIR 의 + 줄 )');
                $table->unsignedBigInteger('sales_order_line_idx')->comment('현물수정 수주 줄');
                $table->decimal('qty', 18, 6)->comment('연결 수량');
                $table->decimal('issued_qty', 18, 6)->default(0)->comment('생산에 출고된 수량 ( 첫 수량 공정 종료 때 자동 출고 )');
                $table->integer('create_account_idx')->comment('등록자');
                $table->timestamp('create_datetime')->useCurrent()->comment('등록일');
                $table->integer('update_account_idx')->nullable()->comment('수정자');
                $table->timestamp('update_datetime')->nullable()->useCurrentOnUpdate()->comment('수정일');

                $table->unique(['stock_txn_line_idx', 'sales_order_line_idx']);
                $table->index('sales_order_line_idx');
                $table->comment('현물 입고 줄 ↔ 현물수정 수주 줄 연결');
            });
        }
        if (Schema::hasTable('work_order_op') && !Schema::hasColumn('work_order_op', 'repair_qty')) {
            Schema::table('work_order_op', function (Blueprint $table) {
                $table->decimal('repair_qty', 18, 6)->default(0)->after('qty')->comment('공정 중 현물 전환 수량 ( 다음 공정 한도에서 뺀다 )');
            });
        }
        if (Schema::hasTable('wip_txn')) {
            DB::statement("ALTER TABLE wip_txn MODIFY kind ENUM('MAKE','FEED','REPAIR') NOT NULL COMMENT 'MAKE 생산( + ) / FEED 다음 공정 투입( − ) / REPAIR 현물 전환( − )'");
            if (!Schema::hasColumn('wip_txn', 'repair_line_idx')) {
                Schema::table('wip_txn', function (Blueprint $table) {
                    $table->unsignedBigInteger('repair_line_idx')->nullable()->after('subcon_issue_idx')->comment('원인 현물 입고 줄 ( REPAIR · stock_txn_line )');
                    $table->index('repair_line_idx');
                });
            }
        }
        $this->addIssueCols();
    }

    private function addIssueCols(): void {
        if (Schema::hasTable('stock_txn') && !Schema::hasColumn('stock_txn', 'repair_run_idx')) {
            Schema::table('stock_txn', function (Blueprint $table) {
                $table->unsignedBigInteger('repair_run_idx')->nullable()->after('repair_work_order_idx')->comment('현물 자동 출고를 만든 실적 ( ISSUE_WO )');
                $table->index('repair_run_idx');
            });
        }
        if (Schema::hasTable('stock_txn_line') && !Schema::hasColumn('stock_txn_line', 'repair_link_idx')) {
            Schema::table('stock_txn_line', function (Blueprint $table) {
                $table->unsignedBigInteger('repair_link_idx')->nullable()->after('work_order_material_idx')->comment('현물 자동 출고가 쓴 연결 ( repair_link )');
                $table->index('repair_link_idx');
            });
        }
    }

    public function down(): void {
        foreach (['stock_txn' => 'repair_run_idx', 'stock_txn_line' => 'repair_link_idx'] as $t => $c) {
            if (Schema::hasColumn($t, $c)) {
                Schema::table($t, fn (Blueprint $table) => $table->dropColumn($c));
            }
        }
        if (Schema::hasColumn('wip_txn', 'repair_line_idx')) {
            Schema::table('wip_txn', fn (Blueprint $table) => $table->dropColumn('repair_line_idx'));
        }
        if (Schema::hasTable('wip_txn')) {
            DB::table('wip_txn')->where('kind', 'REPAIR')->delete();
            DB::statement("ALTER TABLE wip_txn MODIFY kind ENUM('MAKE','FEED') NOT NULL COMMENT 'MAKE 생산( + ) / FEED 다음 공정 투입( − )'");
        }
        if (Schema::hasColumn('work_order_op', 'repair_qty')) {
            Schema::table('work_order_op', fn (Blueprint $table) => $table->dropColumn('repair_qty'));
        }
        Schema::dropIfExists('repair_link');
    }
};
