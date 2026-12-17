<?php

namespace MesCore\Quality\Services;

use Illuminate\Support\Facades\DB;
use MesCore\Stock\Models\Lot;
use MesCore\Support\OpSeq;

/**
 * 불량( defect ) 조회 공용 ( 12-01 ) — 불량유형분석( DefectHistoryController ) · 검사불량이력( InspectionDefectController )이 같이 쓴다
 *   근거 : 입고 = 입고번호 · 공정 · 외주 = 작업지시번호 · 출하 = 출하번호 - 줄
 */
class DefectQuery {

    public const STAGES = ['IFL_FIRST' => '초물', 'IFL_MIDDLE' => '중물', 'IFL_LAST' => '종물'];

    public static function base() {
        return DB::table('defect as d')
            ->leftJoin('inspection as i', 'i.inspection_idx', '=', 'd.inspection_idx')
            ->leftJoin('item as it', 'it.item_idx', '=', 'd.item_idx')
            ->leftJoin('lot as l', fn ($j) => $j->on('l.lot_idx', '=', 'd.lot_idx')->where('d.lot_idx', '>', 0))
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'd.partner_idx')
            ->leftJoin('account_member as u', 'u.account_idx', '=', 'i.inspector_idx')
            ->leftJoin('system_code as c', fn ($j) => $j->on('c.system_code_key', '=', 'd.defect_type_code')->where('c.system_code_group_key', DefectService::TYPE_GROUP))
            ->leftJoin('work_order_op as o', 'o.work_order_op_idx', '=', 'd.work_order_op_idx')
            ->leftJoin('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
            ->leftJoin('process as pr', 'pr.process_idx', '=', 'o.process_idx')
            ->leftJoin('shipment_line as sl', 'sl.shipment_line_idx', '=', 'd.shipment_line_idx')
            ->leftJoin('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->leftJoin('stock_txn_line as tl', fn ($j) => $j->on('tl.stock_txn_line_idx', '=', 'i.ref_idx')->where('i.ref_type', 'stock_txn_line'))
            ->leftJoin('stock_txn as t', 't.stock_txn_idx', '=', 'tl.stock_txn_idx')
            ->leftJoin('equipment as eq', 'eq.equipment_idx', '=', 'd.equipment_idx')   // 불량 설비 ( 12-01 )
            ->select([
                'd.defect_idx', 'd.occurred_at', 'd.insp_type', 'd.qty', 'd.defect_type_code', 'd.reason', 'd.is_canceled', 'd.equipment_idx', 'd.equipment_src', 'eq.equipment_name',
                'i.insp_type as inspection_kind', 'i.started_at as insp_started_at', 'i.ended_at as insp_ended_at',   // 검사 시작 · 종료 ( 12-17 )
                'it.item_code', 'it.item_name', 'it.spec as item_spec', 'it.material as item_material', 'it.spec_unit', DB::raw(Lot::showSql('l') . ' as lot_no'), 'p.partner_name',
                'u.user_name as inspector_name', 'u.user_id as inspector_id', 'c.system_code_name as defect_type',
                'w.wo_no', 'o.seq as op_seq', 'pr.process_name', 'pr.system_key as process_system_key', 's.shipment_no', 'sl.line_no as shipment_line_no', 't.txn_no',
            ]);
    }

    // 검색 조건 ( SearchesKeyword applyKeyword 의 칸 )
    public static function keywordFields(): array {
        return [
            'item_code' => fn ($q, $kw) => $q->where('it.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('it.item_name', 'like', $kw),
            'lot_no'    => fn ($q, $kw) => Lot::whereNoLike($q, $kw, 'l'),
            'reason'    => fn ($q, $kw) => $q->where('d.reason', 'like', $kw),
        ];
    }

    public static function row($r): array {
        return [
            'defect_idx'       => $r->defect_idx,
            'occurred_at'      => substr((string) $r->occurred_at, 0, 16),
            'insp_type'        => $r->insp_type,
            'stage'            => self::STAGES[$r->inspection_kind] ?? null,
            'item_code'        => $r->item_code,
            'item_name'        => $r->item_name,
            'item_spec'        => $r->item_spec,
            'item_material'    => $r->item_material,
            'spec_unit'        => $r->spec_unit,
            'lot_no'           => $r->lot_no,
            'partner_name'     => $r->partner_name,
            'wo_no'            => $r->wo_no,
            'op_name'          => $r->process_name ? OpSeq::name($r->op_seq, OpSeq::isRmKey($r->process_system_key), $r->process_name) : null,
            'shipment_no'      => $r->shipment_no ? "{$r->shipment_no} - {$r->shipment_line_no}" : null,
            'txn_no'           => $r->txn_no,
            'qty'              => (float) $r->qty,
            'defect_type_code' => $r->defect_type_code,
            'defect_type'      => $r->defect_type ?? $r->defect_type_code ?? '( 없음 )',
            'reason'           => $r->reason,
            'inspector'        => $r->inspector_name ?: $r->inspector_id,
            'insp_started_at'  => $r->insp_started_at ? substr((string) $r->insp_started_at, 0, 16) : null,
            'insp_ended_at'    => $r->insp_ended_at ? substr((string) $r->insp_ended_at, 0, 16) : null,
            'ref_no'           => match ($r->insp_type) {
                'PROCESS', 'SUBCON' => $r->wo_no,   // 외주 검사 불량도 지시 공정에 붙는다
                'SHIPPING' => $r->shipment_no ? "{$r->shipment_no} - {$r->shipment_line_no}" : null,
                default    => $r->txn_no,
            },
            'is_canceled'      => $r->is_canceled === 'Y',
            'equipment_name'   => $r->equipment_name,
            'equipment_src'    => $r->equipment_src,   // RUN 실적 · MANUAL 선택 · AUTO 추정 · null 미지정
        ];
    }
}
