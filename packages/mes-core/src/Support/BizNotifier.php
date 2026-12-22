<?php

namespace MesCore\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderSheet;

/**
 * 업무 알림 ( 11-27 ) — 결재가 아닌 업무 사건을 그 화면 권한자에게 알린다 ( NotificationService::send — 일으킨 본인 · 끈 사람 빼고 )
 *   수주 등록 · 자재 발주 등록 · 작업지시 등록 · 수정( 누가 · 바뀐 항목 ) · 취소 · 자재 입고 · 외주 입고 · 생산완료 · 출하 등록( 출하대기 ) · 출하 처리
 *   받는 사람 = 그 화면 읽기 권한이 있는 사용 중 사용자 · 알림관리에서 사람마다 끈다
 *   저장 한 번에 알림 하나 ( 품목이 여럿이어도 ) · 트랜잭션이 끝난 뒤에 보낸다( afterCommit — 되돌려진 저장은 알리지 않는다 )
 *   알림을 못 보내도 업무는 그대로 ( 경고 로그만 )
 */
class BizNotifier {

    public const PAGE_SO       = 'Order/SalesOrderManage';
    public const PAGE_PO       = 'Purchase/PurchaseOrderManage';
    public const PAGE_WO       = 'Production/WorkOrderManage';
    public const PAGE_RECEIPT  = 'Purchase/ReceiptManage';
    public const PAGE_SUBCON   = 'Outsourcing/SubconReceipt';
    public const PAGE_SHIPMENT = 'Shipment/ShipmentManage';

    public function __construct(private NotificationService $notes) {}

    // ---- 수주 · 발주 ( 새로 등록할 때만 ) ----

    public function salesOrderCreated(object $o): void {
        $this->later(fn () => $this->toPage('SO_CREATED', self::PAGE_SO, $this->orderMsg($o, 'sales_order', '수주 등록', 'sales_order_line', 'sales_order_idx')));
    }

    public function purchaseOrderCreated(object $o): void {
        $this->later(fn () => $this->toPage('PO_CREATED', self::PAGE_PO, $this->orderMsg($o, 'purchase_order', '자재 발주', 'purchase_order_line', 'purchase_order_idx')));
    }

    /**
     * 수주 · 발주 삭제 / 취소 ( 11-27 ) — $do = deleteOrCancel ( 'deleted' | 'canceled' ) · 그 결과를 그대로 돌려준다
     *   지우면 품목 줄이 사라지므로 알림 내용은 지우기 전에 만들고, 보내는 것은 트랜잭션 뒤
     *   $type : 'SO' 수주 · 'PO' 발주
     */
    public function orderCanceled(object $o, string $type, callable $do): string {
        [$kind, $page, $noun, $lineTable, $key, $ref] = $type === 'SO'
            ? ['SO_CANCELED', self::PAGE_SO, '수주', 'sales_order_line', 'sales_order_idx', 'sales_order']
            : ['PO_CANCELED', self::PAGE_PO, '자재 발주', 'purchase_order_line', 'purchase_order_idx', 'purchase_order'];
        // 취소로 남긴 이유 ( 12-22 ) — 지울 수 없는 조건 그대로 ( SalesOrderLine · PurchaseOrderLine 의 hasDownstream · hasReference )
        $keptWhy = $type === 'SO' ? '생산계획 · 작업지시 · 출하 · 자재 발주와 연결되어 지우지 않고 취소로 남김' : '입고 기록이 있어 지우지 않고 취소로 남김';
        try {
            $msg = $this->orderMsg($o, $ref, "{$noun} 취소", $lineTable, $key);
        } catch (\Throwable $e) {
            $msg = null;
            Log::warning('업무 알림 내용을 만들지 못함 : ' . $e->getMessage());
        }
        $already = ($o->status ?? null) === 'CANCELED';   // 이미 취소된 건을 다시 삭제 → 알리지 않음
        $result  = $do();
        if ($msg && !($already && $result === 'canceled')) {
            // 알림 종류는 하나( 수주 취소 · 자재 발주 취소 ) — 제목 · 내용으로 삭제 / 취소를 나눈다 ( 12-22 )
            if ($result === 'deleted') {
                $msg['title']   = "{$noun} 삭제 · {$o->order_no}";
                $msg['keyword'] = null;   // 지워서 찾을 수 없다
            } else {
                $msg['body'] = "{$keptWhy} · {$msg['body']}";
            }
            $this->later(fn () => $this->toPage($kind, $page, $msg));
        }
        return $result;
    }

    private function orderMsg(object $o, string $refType, string $title, string $lineTable, string $key): array {
        $partner = DB::table('partner')->where('partner_idx', $o->partner_idx)->value('partner_name');
        $items   = DB::table("{$lineTable} as l")->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->where("l.{$key}", $o->{$key})->orderBy('l.line_no')->get(['i.item_code', 'i.item_name'])->map(fn ($i) => ItemLabel::main($i));
        $itemTxt = $items->count() ? $items->first() . ($items->count() > 1 ? ' 외 ' . ($items->count() - 1) . '건' : '') : null;
        return [
            'title' => "{$title} · {$o->order_no}",
            'body'  => implode(' · ', array_filter([$partner, $o->order_name ?? null, $itemTxt, "{$this->actorName()} 님"])),
            'keyword' => $o->order_no, 'ref_type' => $refType, 'ref_idx' => (int) $o->{$key},
        ];
    }

    // ---- 작업지시 ----

    /** 작업지시서 비교용 사진 ( 수정 알림의 「바뀐 것」 ) — 항목 이름 → 값 */
    public function woSnapshot(int $sheetIdx): array {
        $sheet = DB::table('work_order_sheet')->where('sheet_idx', $sheetIdx)->first(['start_date', 'due_date', 'manager_idx', 'remark']);
        if (!$sheet) return [];
        $lines = DB::table('work_order')->where('sheet_idx', $sheetIdx)->where('status', '!=', 'CANCELED')
            ->orderBy('work_order_idx')->get(['work_order_idx', 'item_idx', 'target_qty']);
        $ops = DB::table('work_order_op')->whereIn('work_order_idx', $lines->pluck('work_order_idx')->all() ?: [0])
            ->orderBy('work_order_idx')->orderBy('seq')
            ->get(['work_order_op_idx', 'work_order_idx', 'process_idx', 'start_date', 'due_date', 'insp_first', 'insp_middle', 'insp_last', 'remark']);
        $opIdxs = $ops->pluck('work_order_op_idx')->all() ?: [0];
        $eqs = DB::table('work_order_op_equipment')->whereIn('work_order_op_idx', $opIdxs)->orderBy('sort_order')->get()->groupBy('work_order_op_idx');
        $wks = DB::table('work_order_op_worker')->whereIn('work_order_op_idx', $opIdxs)->orderBy('sort_order')->get()->groupBy('work_order_op_idx');

        $byWo = $ops->groupBy('work_order_idx');
        $pick = fn (callable $f) => $lines->mapWithKeys(fn ($l) => [$l->work_order_idx => ($byWo[$l->work_order_idx] ?? collect())->map($f)->values()->all()])->all();
        return [
            '착수 · 기한'   => [(string) $sheet->start_date, (string) $sheet->due_date],
            '담당자'        => (int) $sheet->manager_idx,
            '비고'          => (string) $sheet->remark,
            '품목'          => $lines->map(fn ($l) => "{$l->work_order_idx}:{$l->item_idx}")->all(),
            '수량'          => $lines->mapWithKeys(fn ($l) => [$l->work_order_idx => (float) $l->target_qty])->all(),
            '공정'          => $pick(fn ($o) => (int) $o->process_idx),
            '작업자 · 설비' => $pick(fn ($o) => [
                ($eqs[$o->work_order_op_idx] ?? collect())->pluck('equipment_idx')->map(fn ($x) => (int) $x)->all(),
                ($wks[$o->work_order_op_idx] ?? collect())->pluck('worker_idx')->map(fn ($x) => (int) $x)->all(),
            ]),
            '공정 기간'     => $pick(fn ($o) => [(string) $o->start_date, (string) $o->due_date]),
            '검사'          => $pick(fn ($o) => "{$o->insp_first}{$o->insp_middle}{$o->insp_last}"),
            '공정 비고'     => $pick(fn ($o) => (string) $o->remark),
        ];
    }

    /** 작업지시서 저장 뒤 — $before 가 없으면 등록, 있으면 바뀐 항목이 있을 때만 수정 알림 */
    public function woSaved(WorkOrderSheet $sheet, ?array $before): void {
        $this->later(function () use ($sheet, $before) {
            $actor = $this->actorName();
            if ($before === null) {
                $lines = DB::table('work_order as w')->join('item as i', 'i.item_idx', '=', 'w.item_idx')
                    ->where('w.sheet_idx', $sheet->sheet_idx)->where('w.status', '!=', 'CANCELED')->orderBy('w.line_no')->pluck('i.item_name');
                $items = $lines->count() ? $lines->first() . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '';
                $due   = $sheet->due_date ? ' · 기한 ' . substr((string) $sheet->due_date, 5, 5) : '';
                $this->toPage('WO_CREATED', self::PAGE_WO, [
                    'title' => "작업지시 등록 · {$sheet->sheet_no}", 'body' => "{$actor} 님 · {$items}{$due}",
                    'keyword' => $sheet->sheet_no, 'ref_type' => 'work_order_sheet', 'ref_idx' => (int) $sheet->sheet_idx,
                ]);
                return;
            }
            $after   = $this->woSnapshot((int) $sheet->sheet_idx);
            $changed = array_keys(array_filter($after, fn ($v, $k) => json_encode($v) !== json_encode($before[$k] ?? null), ARRAY_FILTER_USE_BOTH));
            if (!$changed) return;   // 바뀐 것 없는 저장
            $this->toPage('WO_UPDATED', self::PAGE_WO, [
                'title' => "작업지시 수정 · {$sheet->sheet_no}", 'body' => "{$actor} 님이 수정 · 바뀐 것 : " . implode(', ', $changed),
                'keyword' => $sheet->sheet_no, 'ref_type' => 'work_order_sheet', 'ref_idx' => (int) $sheet->sheet_idx,
            ]);
        });
    }

    /**
     * 작업지시 취소 ( 11-27 ) — $wo 가 있으면 줄 취소( $semi = 함께 처리한 반제품 지시 메모 ), 없으면 지시서 전체 취소( $count = 취소한 줄 수 )
     */
    public function woCanceled(WorkOrderSheet $sheet, ?WorkOrder $wo, array $semi = [], int $count = 0): void {
        $this->later(function () use ($sheet, $wo, $semi, $count) {
            $actor = $this->actorName();
            if ($wo) {
                $item = DB::table('item')->where('item_idx', $wo->item_idx)->value('item_name');
                $body = "{$actor} 님이 취소 · {$wo->wo_no}" . ($item ? " ( {$item} )" : '') . ($semi ? ' · 반제품 지시 : ' . implode(', ', $semi) : '');
                $kw   = $wo->wo_no;
                $title = "작업지시 취소 · {$wo->wo_no}";
            } else {
                $body  = "{$actor} 님이 지시서 전체 취소 · 품목 {$count}건";
                $kw    = $sheet->sheet_no;
                $title = "작업지시 취소 · {$sheet->sheet_no}";
            }
            $this->toPage('WO_CANCELED', self::PAGE_WO, [
                'title' => $title, 'body' => $body,
                'keyword' => $kw, 'ref_type' => 'work_order_sheet', 'ref_idx' => (int) $sheet->sheet_idx,
            ]);
        });
    }

    /** 생산완료 — 작업지시 품목 줄의 공정이 모두 끝났을 때 ( $qty = 제품 입고 수량 합 ) */
    public function prodDone(WorkOrder $wo, float $qty, ?string $warehouseName): void {
        $this->later(function () use ($wo, $qty, $warehouseName) {
            $item = DB::table('item')->where('item_idx', $wo->item_idx)->first(['item_code', 'item_name', 'spec_unit']);
            $body = trim(ItemLabel::main($item) . ' · 완료 ' . $this->num($qty) . ' ' . ($item->spec_unit ?? '')) . ($warehouseName ? " · {$warehouseName} 입고" : '');
            $this->toPage('PROD_DONE', self::PAGE_WO, [
                'title' => "생산완료 · {$wo->wo_no}", 'body' => $body,
                'keyword' => $wo->wo_no, 'ref_type' => 'work_order', 'ref_idx' => (int) $wo->work_order_idx,
            ]);
        });
    }

    // ---- 입고 ----

    /** 자재 입고 등록 ( 발주 입고 · 수동 입고 ) */
    public function receiptCreated(object $txn): void {
        $this->later(function () use ($txn) {
            $lines   = DB::table('stock_txn_line as l')->join('item as i', 'i.item_idx', '=', 'l.item_idx')
                ->where('l.stock_txn_idx', $txn->stock_txn_idx)->orderBy('l.line_no')->get(['i.item_name', 'l.insp_mode', 'l.line_status']);
            $partner = DB::table('partner')->where('partner_idx', $txn->partner_idx)->value('partner_name');
            $wait    = $lines->where('line_status', 'WAIT')->count();
            $items   = $lines->count() ? $lines->first()->item_name . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '';
            $this->toPage('RECEIPT_CREATED', self::PAGE_RECEIPT, [
                'title' => "자재 입고 · {$txn->txn_no}",
                'body'  => implode(' · ', array_filter([$partner, $items, $wait ? "검사대기 {$wait}건" : null, "{$this->actorName()} 님"])),
                'keyword' => $txn->txn_no, 'ref_type' => 'stock_txn', 'ref_idx' => (int) $txn->stock_txn_idx,
            ]);
        });
    }

    /** 외주 입고 등록 */
    public function subconReceived(int $receiptIdx): void {
        $this->later(function () use ($receiptIdx) {
            $r = DB::table('subcon_receipt as r')->join('subcon_issue as s', 's.subcon_issue_idx', '=', 'r.subcon_issue_idx')
                ->leftJoin('partner as p', 'p.partner_idx', '=', 's.partner_idx')
                ->leftJoin('work_order as w', 'w.work_order_idx', '=', 's.work_order_idx')
                ->leftJoin('work_order_op as o', 'o.work_order_op_idx', '=', 's.work_order_op_idx')
                ->leftJoin('process as pr', 'pr.process_idx', '=', 'o.process_idx')
                ->leftJoin('item as i', 'i.item_idx', '=', DB::raw('COALESCE(s.item_idx, w.item_idx)'))
                ->where('r.subcon_receipt_idx', $receiptIdx)
                ->first(['r.receipt_no', 'r.qty', 'r.status', 'p.partner_name', 'w.wo_no', 'pr.process_name', 's.work_name', 'i.item_name', 'i.item_code', 'i.spec_unit']);
            if (!$r) return;
            $what = $r->wo_no ? "{$r->wo_no} · {$r->process_name}" : trim(ItemLabel::main($r) . ($r->work_name ? " · {$r->work_name}" : ''));
            $this->toPage('SUBCON_RECEIVED', self::PAGE_SUBCON, [
                'title' => '외주 입고 · ' . ($r->partner_name ?? $r->receipt_no),
                'body'  => implode(' · ', array_filter([$what, trim($this->num((float) $r->qty) . ' ' . ($r->spec_unit ?? '')), $r->status === 'WAIT' ? '검사대기' : null, "{$this->actorName()} 님"])),
                'keyword' => $r->wo_no ?: $r->item_code, 'ref_type' => 'subcon_receipt', 'ref_idx' => $receiptIdx,
            ]);
        });
    }

    // ---- 출하 ----

    /** 출하 등록 ( 출하대기 ) */
    public function shipmentCreated(object $s): void {
        $this->later(fn () => $this->toPage('SHIP_CREATED', self::PAGE_SHIPMENT, $this->shipMsg($s, '출하 등록( 출하대기 )',
            $s->plan_date ? '출하 예정 ' . substr((string) $s->plan_date, 0, 10) : null)));
    }

    /** 출하 처리 ( 출하 완료 ) */
    public function shipmentDone(object $s): void {
        $this->later(fn () => $this->toPage('SHIP_DONE', self::PAGE_SHIPMENT, $this->shipMsg($s, '출하 완료',
            $s->shipped_at ? '출하 ' . substr((string) $s->shipped_at, 0, 16) : null)));
    }

    /** 출하 취소 ( 11-27 ) — $wasDone : 출하완료 건을 취소( 재고 되돌림 ) */
    public function shipmentCanceled(object $s, bool $wasDone): void {
        $this->later(fn () => $this->toPage('SHIP_CANCELED', self::PAGE_SHIPMENT, $this->shipMsg($s, '출하 취소',
            $wasDone ? '출하완료 건 취소 — 재고 되돌림' : '출하대기 취소')));
    }

    private function shipMsg(object $s, string $title, ?string $when): array {
        $partner = DB::table('partner')->where('partner_idx', $s->partner_idx)->value('partner_name');
        $items   = DB::table('shipment_line as l')->join('item as i', 'i.item_idx', '=', 'l.item_idx')
            ->where('l.shipment_idx', $s->shipment_idx)->orderBy('l.shipment_line_idx')->pluck('i.item_name');
        $itemTxt = $items->count() ? $items->first() . ($items->count() > 1 ? ' 외 ' . ($items->count() - 1) . '건' : '') : null;
        return [
            'title' => "{$title} · {$s->shipment_no}",
            'body'  => implode(' · ', array_filter([$partner, $itemTxt, $when, "{$this->actorName()} 님"])),
            'keyword' => $s->shipment_no, 'ref_type' => 'shipment', 'ref_idx' => (int) $s->shipment_idx,
        ];
    }

    // ---- 공통 ----

    private function toPage(string $kind, string $page, array $msg): void {
        $this->notes->send($kind, $this->notes->usersWithPage($page, 'can_read'), $msg + ['page' => $page]);
    }

    // ---- 공구 구매요청 ( 11-30 ) ----

    // 요청 등록 → 구매관리 쓰기 권한자 ( 발주할 사람 )
    public function purchaseRequested(object $r): void {
        $this->later(function () use ($r) {
            $lines = DB::table('purchase_request_line as l')->join('item as i', 'i.item_idx', '=', 'l.item_idx')
                ->where('l.purchase_request_idx', $r->purchase_request_idx)->orderBy('l.line_no')->get(['i.item_code', 'i.item_name', 'l.qty', 'i.spec_unit']);
            $first = $lines->first();
            $items = $first ? ItemLabel::main($first) . " {$this->num((float) $first->qty)} {$first->spec_unit}" . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '';
            $need  = $r->need_date ? ' · 필요일 ' . (is_string($r->need_date) ? $r->need_date : $r->need_date->toDateString()) : '';
            $this->notes->send('TOOL_REQUEST_CREATED', $this->notes->usersWithPage(self::PAGE_PO, 'can_write'), [
                'title' => "공구 구매요청 · {$r->request_no}", 'body' => "{$this->actorName()} 님 · {$items}{$need}",
                'page' => self::PAGE_PO, 'ref_type' => 'purchase_request', 'ref_idx' => (int) $r->purchase_request_idx,
            ]);
        });
    }

    // 반려 → 요청한 사람
    public function purchaseRequestRejected(object $r): void {
        $this->later(fn () => $this->notes->send('TOOL_REQUEST_REJECTED', [(int) $r->request_account_idx], [
            'title' => "공구 구매요청 반려 · {$r->request_no}", 'body' => "{$this->actorName()} 님 · 사유 : {$r->reject_reason}",
            'page' => 'Equip/ToolManage', 'ref_type' => 'purchase_request', 'ref_idx' => (int) $r->purchase_request_idx,
        ]));
    }

    // 트랜잭션이 끝난 뒤 ( 밖이면 바로 ) — 알림 때문에 업무가 실패하지 않게
    private function later(callable $fn): void {
        DB::afterCommit(function () use ($fn) {
            try {
                $fn();
            } catch (\Throwable $e) {
                Log::warning('업무 알림을 보내지 못함 : ' . $e->getMessage());
            }
        });
    }

    private function actorName(): string {
        $u = Auth::user();
        return $u ? ($u->user_name ?: $u->user_id) : '시스템';
    }

    private function num(float $v): string {
        return rtrim(rtrim(number_format($v, 3, '.', ','), '0'), '.');
    }
}
