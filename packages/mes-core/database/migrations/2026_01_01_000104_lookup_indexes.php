<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 조회 인덱스 ( 12-30 · 코드 점검 ) — 이 칸을 맨 앞으로 하는 인덱스가 없어 조회마다 표 전체를 읽던 곳
//   defect.work_order_op_idx  : 공정실적 상세 · 실적 이력 · LOT 추적
//   defect.lot_idx            : LOT 추적 ( 자재 · 제품 목록 · 흐름도 )
//   stock_balance.lot_idx     : LOT 추적 · 물품표 · 현품표 · 재고조정 ( uk 는 item_idx 가 맨 앞 )
//   shipment_pick.lot_idx     : LOT 추적 제품 목록 ( 기존 인덱스는 item_idx 가 맨 앞 )
//   lot.parent_lot_idx        : LOT 흐름도 ( 분리 · 합치기 )
//   work_order.lot_idx        : LOT 흐름도 ( LOT → 작업지시 )
//   work_order_op.status      : 모니터링 ( 10초마다 ) · 대시보드 ( 진행 중 공정 )
//   notification.read_at      : 오래된 알림 정리
//   이미 같은 이름의 인덱스가 있으면 건너뛴다 ( 업체 DB 에 손으로 걸어 둔 경우 )
return new class extends Migration {

    private const INDEXES = [
        ['defect',        ['work_order_op_idx', 'is_canceled'], 'defect_work_order_op_idx_is_canceled_index'],
        ['defect',        ['lot_idx'],                          'defect_lot_idx_index'],
        ['stock_balance', ['lot_idx'],                          'stock_balance_lot_idx_index'],
        ['shipment_pick', ['lot_idx'],                          'shipment_pick_lot_idx_index'],
        ['lot',           ['parent_lot_idx'],                   'lot_parent_lot_idx_index'],
        ['work_order',    ['lot_idx'],                          'work_order_lot_idx_index'],
        ['work_order_op', ['status'],                           'work_order_op_status_index'],
        ['notification',  ['read_at'],                          'notification_read_at_index'],
    ];

    public function up(): void {
        foreach (self::INDEXES as [$t, $cols, $name]) {
            if (!Schema::hasTable($t) || !Schema::hasColumns($t, $cols) || Schema::hasIndex($t, $name)) {
                continue;
            }
            Schema::table($t, fn (Blueprint $table) => $table->index($cols, $name));
        }
    }

    public function down(): void {
        foreach (self::INDEXES as [$t, , $name]) {
            if (Schema::hasTable($t) && Schema::hasIndex($t, $name)) {
                Schema::table($t, fn (Blueprint $table) => $table->dropIndex($name));
            }
        }
    }
};
