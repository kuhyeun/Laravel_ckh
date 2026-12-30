<?php

namespace MesCore\Outsourcing\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Partner;
use MesCore\Production\Models\WorkOrder;
use MesCore\Production\Models\WorkOrderOp;
use MesCore\Production\Models\WorkOrderOpRun;
use MesCore\Production\Models\WorkOrderRunInput;
use MesCore\Production\Services\OpResultService;
use MesCore\Production\Services\RunInputService;
use MesCore\Production\Services\WipService;
use MesCore\Quality\Models\Inspection;
use MesCore\Quality\Services\DefectService;
use MesCore\Support\DateEdit;

/**
 * 외주관리 ( 14000 · 11-05 사용자 정의 )
 *
 *   외주 출고 : 대기 · 진행 중 작업지시의 외주 공정( 공정 구분 SUBCON )만
 *     출고 가능 = 기준 − 이미 출고 ( 기준 = 앞 수량 공정 실적 · 앞 공정이 없으면 지시 수량 ) — 기준이 0 이면 출고 불가
 *     외주처( 거래처 외주처 구분 ) · 외주 금액( 총 비용 · 입력 그대로 · 기록만 ) · 재공 : 앞 공정 −
 *     외주 발주서에서 나간 출고( subcon_order_line_idx · 11-23 ) : 외주처 · 공정이 발주와 같아야 · 금액 = 출고 수량 × 발주 단가 · 발주 남은 수량 초과는 경고만
 *   외주 입고 : 출고 건마다 남은 수량( 출고 − 입고 )까지 · 여러 번
 *     정책 quality.subcon_inspection = Y → 검사대기 → 외주관리 > 품질검사에서 합격 · 불합격 → 완료 / N → 바로 완료
 *     완료 = 합격분이 외주 공정 실적 ( OpResultService::addRun — 마지막 공정이면 제품 입고 · 재공 + ) · 불합격은 불량 기록만
 *   취소 : 출고 = 입고가 없을 때 / 입고 = 실적 취소( 뒤 공정이 쓰지 않았을 때 ) + 검사 · 불량 취소 표시
 *   공정 LOT 추적 지시( RUN — 실적LOT-설계 §4 · 5단계 ) : 출고 때 내보낼 LOT( 앞 공정 실적 LOT · 외주 공정 자재 LOT )를 고른다( 후보가 있으면 필수 · subcon_issue_lot )
 *     입고 완료 → 외주 공정 실적 = 새 LOT · 그 출고의 LOT 를 투입 LOT 로 자동 연결 ( 수량 = 출고 LOT 수량 × 합격 ÷ 출고 수량 · 기록용 )
 *   품목 외주 ( 11-26 · 작업지시 공정 없음 — SubconItemService ) : 품목 외주 발주 줄에서 출고 · 자재 LOT 바로 차감 · 입고 합격분 = 새 LOT 재고 입고
 */
class SubconService {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )

    public const RECEIPT_STATUSES = ['WAIT' => '검사대기', 'DONE' => '입고 완료', 'CANCELED' => '취소'];
    public const INSP_REF_TYPE = 'subcon_receipt';
    private const EPS = 0.000001;

    public function __construct(
        private OpResultService $results,
        private WipService $wip,
        private DefectService $defects,
        private PolicyService $policy,
        private RunInputService $inputs,
        private SubconMaterialService $caseMaterials,   // 외주 건 자재 LOT → 입고 LOT 연결 ( 11-24 )
        private SubconItemService $items,               // 품목 외주 ( 11-26 )
    ) {}

    public function inspectionOn(): bool {
        return (bool) $this->policy->get('quality.subcon_inspection');
    }

    // ---- 출고 ----

    /** 출고할 수 있는 수량 ( 기준 − 이미 출고 ) · 기준 */
    //   $issued : 미리 읽어 둔 출고 합계 ( 목록이 한꺼번에 읽어 넘긴다 — 없으면 여기서 읽는다 )
    public function available(WorkOrder $wo, Collection $ops, WorkOrderOp $op, ?float $issued = null): array {
        $base   = (float) ($this->results->baseQty($wo, $ops, $op) ?? 0);
        $issued ??= (float) DB::table('subcon_issue')->where('work_order_op_idx', $op->work_order_op_idx)->where('is_canceled', 'N')->sum('qty');
        return ['base' => $base, 'issued' => $issued, 'available' => max(0, $base - $issued)];
    }

    public function issue(array $d): object {
        if (empty($d['work_order_op_idx'])) {
            return $this->issueItem($d);
        }
        return DB::transaction(function () use ($d) {
            [$wo, $ops, $op] = $this->lockOp((int) $d['work_order_op_idx']);
            if (!$op->isSubconOp()) {
                throw ValidationException::withMessages(['work_order_op_idx' => ['외주 공정이 아닙니다.']]);
            }
            if (!in_array($wo->status, ['WAIT', 'RUN'], true) || $op->status === 'DONE') {
                throw ValidationException::withMessages(['work_order_op_idx' => ['대기 · 진행 중인 작업지시의 끝나지 않은 공정만 외주 출고할 수 있습니다.']]);
            }
            if (!Partner::whereKey($d['partner_idx'])->where('is_subcon', 'Y')->where('is_use', 'Y')->exists()) {
                throw ValidationException::withMessages(['partner_idx' => ['사용 중인 외주처를 고르세요.']]);
            }
            $qty = (float) $d['qty'];
            // 외주 발주서에서 출고 ( 11-23 ) — 외주처 · 공정이 발주와 같아야 · 금액 = 수량 × 발주 단가 · 발주 남은 수량 초과는 경고만
            $orderLine = null;
            $orderWarn = [];
            if (!empty($d['subcon_order_line_idx'])) {
                $orderLine = DB::table('subcon_order_line as l')->join('subcon_order as o', 'o.subcon_order_idx', '=', 'l.subcon_order_idx')
                    ->where('l.subcon_order_line_idx', (int) $d['subcon_order_line_idx'])->first(['l.*', 'o.partner_idx', 'o.status as order_status', 'o.order_no']);
                if (!$orderLine || $orderLine->order_status === 'CANCELED') {
                    throw ValidationException::withMessages(['subcon_order_line_idx' => ['취소되었거나 없는 외주 발주입니다. 새로고침하세요.']]);
                }
                if ((int) $orderLine->work_order_op_idx !== (int) $op->work_order_op_idx || (int) $orderLine->partner_idx !== (int) $d['partner_idx']) {   // 품목 외주 줄( 공정 없음 )도 여기서 걸린다
                    throw ValidationException::withMessages(['subcon_order_line_idx' => ["{$orderLine->order_no} 의 외주처 · 공정과 다릅니다."]]);
                }
                $onLine = (float) DB::table('subcon_issue')->where('subcon_order_line_idx', $orderLine->subcon_order_line_idx)->where('is_canceled', 'N')->sum('qty');
                if ($onLine + $qty > (float) $orderLine->qty + self::EPS) {
                    $orderWarn[] = "{$orderLine->order_no} 발주 {$this->num((float) $orderLine->qty)} · 이미 출고 {$this->num($onLine)} — 발주보다 많이 출고했습니다.";
                }
                $d['amount'] = round($qty * (float) $orderLine->unit_price, 2);
            }
            $av  = $this->available($wo, $ops, $op);
            if ($av['base'] <= self::EPS) {
                throw ValidationException::withMessages(['qty' => ['앞 공정 실적이 없습니다. 앞 공정에서 만든 수량이 있어야 외주 출고할 수 있습니다.']]);   // E_SUBCON_NO_BASE
            }
            if ($qty > $av['available'] + self::EPS) {
                throw ValidationException::withMessages(['qty' => ["출고할 수 있는 수량은 {$this->num($av['available'])} 입니다. ( 기준 {$this->num($av['base'])} − 이미 출고 {$this->num($av['issued'])} )"]]);   // E_SUBCON_OVER
            }
            // 출고 제품 LOT ( RUN 방식 · 앞 공정 실적 LOT · 후보가 있으면 필수 ) — 자재 LOT 는 외주 건 자재 출고로 ( 입고 때 연결 · 11-24 )
            [$lots, $warnings] = $wo->isRunLot()
                ? $this->inputs->normalize($wo, $ops, $op, $d['inputs'] ?? [], true, [WorkOrderRunInput::TYPE_RUN])
                : [[], []];
            // 이미 외주로 내보낸 앞 공정 LOT ( 12-14 ) — 출고만 하고 입고 전이면 실적 연결이 없어 후보에 남은 것처럼 보였다 → 남은 수량까지만
            if ($lots) {
                $sent  = $this->sentLots($op->work_order_op_idx);
                $runQty = collect($this->inputs->candidates($wo, $ops, $op)['runs'])->keyBy('lot_idx');
                foreach ($lots as $l) {
                    if ($l['input_type'] !== WorkOrderRunInput::TYPE_RUN || !isset($runQty[$l['lot_idx']])) continue;
                    $c    = $runQty[$l['lot_idx']];
                    $done = (float) ($sent[$l['lot_idx']] ?? 0);
                    if ($done + (float) $l['qty'] > (float) $c['qty'] + self::EPS) {
                        $left = max(0, (float) $c['qty'] - $done);
                        throw ValidationException::withMessages(['inputs' => [$left <= self::EPS
                            ? "{$c['lot_no']} 은 이미 외주로 다 내보낸 LOT 입니다. ( 실적 {$this->num((float) $c['qty'])} · 외주 출고 {$this->num($done)} )"
                            : "{$c['lot_no']} 은 {$this->num($left)} 까지 내보낼 수 있습니다. ( 실적 {$this->num((float) $c['qty'])} · 이미 외주 출고 {$this->num($done)} )"]]);
                    }
                }
            }

            $at    = Carbon::parse($d['issued_at']);
            $idx = DB::table('subcon_issue')->insertGetId([
                'issue_no'           => $this->nextNo('subcon_issue', 'issue_no', 'SC', $at),
                'work_order_idx'     => $wo->work_order_idx,
                'work_order_op_idx'  => $op->work_order_op_idx,
                'partner_idx'        => (int) $d['partner_idx'],
                'subcon_order_line_idx' => $orderLine ? (int) $orderLine->subcon_order_line_idx : null,
                'qty'                => $this->str($qty),
                'amount'             => round((float) ($d['amount'] ?? 0), 2),   // 외주 총 비용 ( 계산 없이 입력 그대로 )
                'issued_at'          => $at,
                'remark'             => $d['remark'] ?? null,
                'create_account_idx' => Auth::id() ?? 0,
                'create_datetime'    => now(),
            ]);
            foreach ($lots as $l) {
                DB::table('subcon_issue_lot')->insert([
                    'subcon_issue_idx' => $idx, 'input_type' => $l['input_type'], 'lot_idx' => $l['lot_idx'], 'qty' => $this->str($l['qty']),
                    'create_account_idx' => Auth::id() ?? 0, 'create_datetime' => now(),
                ]);
            }
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $idx)->first();
            $issue->warnings = array_merge($warnings, $orderWarn);
            $this->wip->recordSubconIssue($wo, $ops, $op, $issue);
            return $issue;
        });
    }

    // 품목 외주 출고 ( 11-26 ) — 품목 외주 발주 줄에서만 · 외주처 = 발주 외주처 · 금액 = 수량 × 단가 · 발주 남은 수량 초과는 경고만
    private function issueItem(array $d): object {
        return DB::transaction(function () use ($d) {
            if (empty($d['subcon_order_line_idx'])) {
                throw ValidationException::withMessages(['subcon_order_line_idx' => ['품목 외주는 외주 발주서에서 출고합니다.']]);
            }
            $orderLine = DB::table('subcon_order_line as l')->join('subcon_order as o', 'o.subcon_order_idx', '=', 'l.subcon_order_idx')
                ->where('l.subcon_order_line_idx', (int) $d['subcon_order_line_idx'])->lockForUpdate()
                ->first(['l.*', 'o.partner_idx', 'o.status as order_status', 'o.order_no', 'o.order_kind']);
            if (!$orderLine || $orderLine->order_status === 'CANCELED') {
                throw ValidationException::withMessages(['subcon_order_line_idx' => ['취소되었거나 없는 외주 발주입니다. 새로고침하세요.']]);
            }
            if ($orderLine->order_kind !== 'ITEM' || !$orderLine->item_idx) {
                throw ValidationException::withMessages(['subcon_order_line_idx' => ["{$orderLine->order_no} 은 품목 외주 발주가 아닙니다."]]);
            }
            if ((int) $orderLine->partner_idx !== (int) $d['partner_idx']) {
                throw ValidationException::withMessages(['partner_idx' => ["{$orderLine->order_no} 의 외주처와 다릅니다."]]);
            }
            if (!Partner::whereKey($d['partner_idx'])->where('is_subcon', 'Y')->where('is_use', 'Y')->exists()) {
                throw ValidationException::withMessages(['partner_idx' => ['사용 중인 외주처를 고르세요.']]);
            }
            $qty  = (float) $d['qty'];
            $warn = [];
            $onLine = (float) DB::table('subcon_issue')->where('subcon_order_line_idx', $orderLine->subcon_order_line_idx)->where('is_canceled', 'N')->sum('qty');
            if ($onLine + $qty > (float) $orderLine->qty + self::EPS) {
                $warn[] = "{$orderLine->order_no} 발주 {$this->num((float) $orderLine->qty)} · 이미 출고 {$this->num($onLine)} — 발주보다 많이 출고했습니다.";
            }
            $d['amount'] = round($qty * (float) $orderLine->unit_price, 2);
            $at = Carbon::parse($d['issued_at']);
            [$issue, $w] = $this->items->issue($d, $orderLine, $this->nextNo('subcon_issue', 'issue_no', 'SC', $at));
            $issue->warnings = array_merge($w, $warn);
            return $issue;
        });
    }

    public function cancelIssue(int $issueIdx): void {
        DB::transaction(function () use ($issueIdx) {
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $issueIdx)->lockForUpdate()->first();
            if (!$issue || $issue->is_canceled === 'Y') {
                throw ValidationException::withMessages(['subcon_issue_idx' => ['이미 취소되었거나 없는 출고입니다.']]);
            }
            if (DB::table('subcon_receipt')->where('subcon_issue_idx', $issueIdx)->where('status', '!=', 'CANCELED')->exists()) {
                throw ValidationException::withMessages(['subcon_issue_idx' => ["{$issue->issue_no} 은 입고가 있어 취소할 수 없습니다. 입고를 먼저 취소하세요."]]);
            }
            DB::table('subcon_issue')->where('subcon_issue_idx', $issueIdx)->update(['is_canceled' => 'Y', 'canceled_by' => Auth::id(), 'canceled_at' => now(), 'update_account_idx' => Auth::id()]);
            if ($issue->work_order_op_idx) {
                $this->wip->reverseSubconIssue($issue);
            } else {
                $this->items->cancelIssue($issue);   // 품목 외주 : 자재 재고 되돌림
            }
        });
    }

    /** 출고 건의 입고 현황 */
    public function issueState(int $issueIdx): array {
        $r = DB::table('subcon_receipt')->where('subcon_issue_idx', $issueIdx)->where('status', '!=', 'CANCELED')
            ->selectRaw('COALESCE(SUM(qty),0) as received, COALESCE(SUM(pass_qty),0) as passed, COALESCE(SUM(fail_qty),0) as failed, SUM(status = "WAIT") as waiting')->first();
        return ['received' => (float) $r->received, 'passed' => (float) $r->passed, 'failed' => (float) $r->failed, 'waiting' => (int) $r->waiting];
    }

    // ---- 입고 ----

    public function receive(array $d): object {
        return DB::transaction(function () use ($d) {
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $d['subcon_issue_idx'])->lockForUpdate()->first();
            if (!$issue || $issue->is_canceled === 'Y') {
                throw ValidationException::withMessages(['subcon_issue_idx' => ['취소되었거나 없는 출고입니다.']]);
            }
            $qty  = (float) $d['qty'];
            $left = (float) $issue->qty - $this->issueState($issue->subcon_issue_idx)['received'];
            if ($qty > $left + self::EPS) {
                throw ValidationException::withMessages(['qty' => ["입고할 수 있는 수량은 {$this->num(max(0, $left))} 입니다. ( 출고 {$this->num((float) $issue->qty)} − 이미 입고 )"]]);   // E_SUBCON_RCV_OVER
            }
            if ($issue->work_order_op_idx) {
                [$wo, $ops, $op] = $this->lockOp((int) $issue->work_order_op_idx);
                if ($this->results->receivesOnRun($ops, $op) && empty($d['warehouse_idx'])) {
                    throw ValidationException::withMessages(['warehouse_idx' => ['마지막 공정입니다. 제품을 넣을 창고를 고르세요.']]);
                }
            } elseif (empty($d['warehouse_idx']) || !\MesCore\Config\Models\Warehouse::whereKey($d['warehouse_idx'])->where('is_use', 'Y')->exists()) {
                throw ValidationException::withMessages(['warehouse_idx' => ['입고할 창고를 고르세요. ( 사용 중 창고 )']]);   // 품목 외주 ( 11-26 )
            }
            $at  = Carbon::parse($d['received_at']);
            $idx = DB::table('subcon_receipt')->insertGetId([
                'receipt_no'         => $this->nextNo('subcon_receipt', 'receipt_no', 'SR', $at),
                'subcon_issue_idx'   => $issue->subcon_issue_idx,
                'qty'                => $this->str($qty),
                'status'             => 'WAIT',
                'received_at'        => $at,
                'warehouse_idx'      => !empty($d['warehouse_idx']) ? (int) $d['warehouse_idx'] : null,
                'remark'             => $d['remark'] ?? null,
                'create_account_idx' => Auth::id() ?? 0,
                'create_datetime'    => now(),
            ]);
            if (!$this->inspectionOn()) {
                $this->complete($idx, $qty, 0.0, $at, Auth::id());   // 검사 안 씀 → 바로 실적
            }
            app(\MesCore\Support\BizNotifier::class)->subconReceived($idx);   // 알림 : 외주 입고 ( 트랜잭션 뒤 · 11-27 )
            return DB::table('subcon_receipt')->where('subcon_receipt_idx', $idx)->first();
        });
    }

    /** 외주 검사 ( 검사대기 → 합격 · 불합격 → 입고 완료 ) */
    public function inspect(int $receiptIdx, array $d): object {
        return DB::transaction(function () use ($receiptIdx, $d) {
            $rc = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->lockForUpdate()->first();
            if (!$rc || $rc->status !== 'WAIT') {
                throw ValidationException::withMessages(['receipt' => ['검사대기 상태가 아닙니다. 목록을 새로고침하세요.']]);
            }
            $pass = (float) $d['pass_qty'];
            $fail = (float) ($d['fail_qty'] ?? 0);
            if (abs($pass + $fail - (float) $rc->qty) > self::EPS) {
                throw ValidationException::withMessages(['pass_qty' => ["합격과 불합격을 더하면 입고 수량( {$this->num((float) $rc->qty)} )이 되어야 합니다."]]);
            }
            $this->defects->validateRows($fail, $d);   // 불량 여러 줄 ( 11-12 )
            $at = Carbon::parse($d['inspected_at']);
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $rc->subcon_issue_idx)->first();
            $wo    = $issue->work_order_idx ? WorkOrder::find($issue->work_order_idx) : null;   // 품목 외주면 없음

            $inspection = Inspection::create([
                'insp_type'     => 'SUBCON',
                'ref_type'      => self::INSP_REF_TYPE,
                'ref_idx'       => $rc->subcon_receipt_idx,
                'mode'          => 'SIMPLE',
                'result'        => $fail <= self::EPS ? 'PASS' : ($pass <= self::EPS ? 'FAIL' : 'PARTIAL'),
                'pass_qty'      => $this->str($pass),
                'fail_qty'      => $this->str($fail),
                'inspected_at'  => $at,
                ...\MesCore\Quality\Services\InspectionTime::values($d),   // 검사 시작 · 종료 ( 12-17 )
                'inspector_idx' => $d['inspector_idx'],
                'remark'        => $d['remark'] ?? null,
            ]);
            $this->defects->recordRows($inspection, [
                'item_idx'          => $wo?->item_idx ?? $issue->item_idx,
                'lot_idx'           => $wo?->lot_idx ?? 0,
                'partner_idx'       => $issue->partner_idx,
                'work_order_op_idx' => $issue->work_order_op_idx,
                'occurred_at'       => $at,
            ], $fail, $d);
            DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->update(['inspection_idx' => $inspection->inspection_idx]);
            $this->complete($receiptIdx, $pass, $fail, $at, (int) $d['inspector_idx']);
            return DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->first();
        });
    }

    /**
     * 검사일시 수정 ( 11-25 · DateEdit ) — 판정 · 수량 · 검사자는 그대로 · 불량 발생일시를 같이
     *   검사한 입고는 완료 · 실적 시각 = 검사일시 → 입고 완료 시각 · 외주 공정 실적( 재공 이력 · 제품 입고 원장 · 실적 LOT 입고일 — OpResultService::editRunDate )도 함께
     *   입고 일시보다 이를 수 없다 ( 입고 일시 수정은 거꾸로 검사일시보다 늦출 수 없다 )
     * @return string[] 경고
     */
    public function editInspectionDate(int $receiptIdx, Carbon $at, \MesCore\Quality\Services\InspectionDateService $dates): array {
        return DB::transaction(function () use ($receiptIdx, $at, $dates) {
            $rc = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->lockForUpdate()->first();
            if (!$rc || $rc->status !== 'DONE' || !$rc->inspection_idx) {
                throw ValidationException::withMessages(['inspected_at' => ['검사완료된 외주 입고가 아닙니다. 새로고침하세요.']]);
            }
            $inspection = $dates->lock((int) $rc->inspection_idx, ['SUBCON']);
            DateEdit::order(Carbon::parse($rc->received_at), $at, 'inspected_at', '검사일시가 입고 일시( ' . substr((string) $rc->received_at, 0, 16) . ' )보다 이릅니다.');

            $warnings = [];
            $before   = ['subcon_receipt.done_at' => $rc->done_at];
            if ($rc->run_idx && ($run = WorkOrderOpRun::with('op')->find($rc->run_idx)) && $run->is_canceled === 'N') {
                $before['run.worked_at'] = $run->worked_at?->format('Y-m-d H:i:s');
                $warnings = $this->results->editRunDate($run, $run->started_at, $at, true);
            }
            $warnings = array_merge($warnings, $this->items->moveTxn($rc->stock_txn_idx ? (int) $rc->stock_txn_idx : null, $at, $rc->lot_idx ? (int) $rc->lot_idx : null, 'inspected_at'));   // 품목 외주 입고 전표
            $dates->move($inspection, $at, $before);   // 활동 로그 _before 는 이것으로 ( 실적 쪽 remember 를 덮는다 — 실적 시각도 $before 에 )
            DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->update(['done_at' => $at, 'update_account_idx' => Auth::id()]);
            return $warnings;
        });
    }

    // 입고 취소 : 완료면 실적 취소( 뒤 공정이 쓰지 않았을 때 ) · 검사 · 불량 취소 표시
    public function cancelReceipt(int $receiptIdx): void {
        DB::transaction(function () use ($receiptIdx) {
            $rc = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->lockForUpdate()->first();
            if (!$rc || $rc->status === 'CANCELED') {
                throw ValidationException::withMessages(['receipt' => ['이미 취소되었거나 없는 입고입니다.']]);
            }
            $this->items->cancelReceipt($rc);   // 품목 외주 : 입고 LOT 재고 되돌림 ( 전표가 없으면 그대로 )
            if ($rc->run_idx && ($run = WorkOrderOpRun::find($rc->run_idx)) && $run->is_canceled === 'N') {
                $this->results->cancelRun($run, true);
            }
            if ($rc->inspection_idx && ($insp = Inspection::find($rc->inspection_idx))) {
                $insp->fill(['is_canceled' => 'Y'])->save();
                $this->defects->cancel($insp);
            }
            DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)
                ->update(['status' => 'CANCELED', 'canceled_by' => Auth::id(), 'canceled_at' => now(), 'update_account_idx' => Auth::id()]);
        });
    }

    // ---- 날짜 수정 ( 11-25 · DateEdit — 수량 · 외주처 · LOT · 금액은 그대로 ) ----

    // 출고 일시 : 재공 이력( 앞 공정 − )도 함께 · 입고가 있으면 가장 이른 입고 일시까지 ( 출고 번호는 그대로 )
    public function editIssueDate(int $issueIdx, Carbon $at): array {
        return DB::transaction(function () use ($issueIdx, $at) {
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $issueIdx)->lockForUpdate()->first();
            if (!$issue || $issue->is_canceled === 'Y') {
                throw ValidationException::withMessages(['issued_at' => ['취소되었거나 없는 출고입니다.']]);
            }
            $this->notFuture($at, 'issued_at');
            $first = DB::table('subcon_receipt')->where('subcon_issue_idx', $issueIdx)->where('status', '!=', 'CANCELED')->min('received_at');
            if ($first) {
                DateEdit::order($at, Carbon::parse($first), 'issued_at', '출고 일시가 입고 일시( ' . substr((string) $first, 0, 16) . ' )보다 늦습니다.');
            }
            DateEdit::remember(['issue_no' => $issue->issue_no, 'issued_at' => substr((string) $issue->issued_at, 0, 16)]);

            DB::table('subcon_issue')->where('subcon_issue_idx', $issueIdx)->update(['issued_at' => $at, 'update_account_idx' => Auth::id()]);
            $warnings = $this->items->moveTxn($issue->stock_txn_idx ? (int) $issue->stock_txn_idx : null, $at, null, 'issued_at');   // 품목 외주 : 자재 출고 전표
            // 재공 이력 : 이 출고의 줄 ( 취소 반대 줄은 취소 시각이라 그대로 )
            DB::table('wip_txn')->where('subcon_issue_idx', $issueIdx)->where('is_reversal', 'N')->update(['occurred_at' => $at]);
            return $warnings;
        });
    }

    /**
     * 입고 일시 — 출고 일시 이후 · 검사했으면 검사 일시까지
     *   검사 없이 완료된 입고 = 입고 일시가 곧 완료 · 실적 시각 → 완료 시각 · 외주 공정 실적( 재공 이력 · 제품 입고 원장 · 실적 LOT 입고일 )도 함께
     *   검사한 입고 = 완료 · 실적 시각은 검사 일시 ( 검사 쪽에서 ) → 입고 일시만
     * @return string[] 경고
     */
    public function editReceiptDate(int $receiptIdx, Carbon $at): array {
        return DB::transaction(function () use ($receiptIdx, $at) {
            $rc = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->lockForUpdate()->first();
            if (!$rc || $rc->status === 'CANCELED') {
                throw ValidationException::withMessages(['received_at' => ['취소되었거나 없는 입고입니다.']]);
            }
            $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $rc->subcon_issue_idx)->first();
            $this->notFuture($at, 'received_at');
            DateEdit::order(Carbon::parse($issue->issued_at), $at, 'received_at', '입고 일시가 출고 일시( ' . substr((string) $issue->issued_at, 0, 16) . ' )보다 이릅니다.');
            $insp = $rc->inspection_idx ? Inspection::find($rc->inspection_idx) : null;
            if ($insp && $insp->is_canceled !== 'Y' && $insp->inspected_at) {
                DateEdit::order($at, $insp->inspected_at, 'received_at', '입고 일시가 검사 일시( ' . $insp->inspected_at->format('Y-m-d H:i') . ' )보다 늦습니다.');
            }
            $before   = ['receipt_no' => $rc->receipt_no, 'received_at' => substr((string) $rc->received_at, 0, 16), 'done_at' => $rc->done_at ? substr((string) $rc->done_at, 0, 16) : null];
            $set      = ['received_at' => $at, 'update_account_idx' => Auth::id()];
            $warnings = [];
            if ($rc->status === 'DONE' && !$rc->inspection_idx) {
                $set['done_at'] = $at;
                if ($rc->run_idx && ($run = WorkOrderOpRun::with('op')->find($rc->run_idx)) && $run->is_canceled === 'N') {
                    $warnings = $this->results->editRunDate($run, $run->started_at, $at, true);
                    $before  += (array) request()->attributes->get(DateEdit::BEFORE, []);   // 실적 · 전표 쪽 _before ( editRunDate 가 남긴 것 )
                }
                $warnings = array_merge($warnings, $this->items->moveTxn($rc->stock_txn_idx ? (int) $rc->stock_txn_idx : null, $at, $rc->lot_idx ? (int) $rc->lot_idx : null, 'received_at'));   // 품목 외주 입고 전표
            }
            DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->update($set);
            DateEdit::remember($before);
            return $warnings;
        });
    }

    // 미래 시각도 받는다 ( 12-03 — 전에는 「아직 오지 않은 시각」 으로 막았다 · 부르는 곳은 그대로 두고 검사만 뺐다 )
    private function notFuture(Carbon $at, string $field): void {
    }

    // ---- 내부 ----

    // 입고 완료 : 합격분 → 외주 공정 실적 ( 0 이면 실적 없음 )
    private function complete(int $receiptIdx, float $pass, float $fail, Carbon $at, ?int $operator): void {
        $rc    = DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->first();
        $issue = DB::table('subcon_issue')->where('subcon_issue_idx', $rc->subcon_issue_idx)->first();
        $runIdx = null;
        $stockIn = ['lot_idx' => null, 'stock_txn_idx' => null];
        if ($pass > self::EPS && !$issue->work_order_op_idx) {
            $stockIn = $this->items->receive($rc, $issue, $pass, $at);   // 품목 외주 : 새 LOT 로 재고 입고 ( 11-26 )
        } elseif ($pass > self::EPS) {
            $op = WorkOrderOp::find($issue->work_order_op_idx);
            [$run] = $this->results->addRun($op, [
                'equipment_idx' => null,
                'operator_idx'  => $operator ?: (Auth::id() ?? 0),
                'qty'           => $this->str($pass),
                'worked_at'     => $at->format('Y-m-d H:i:s'),
                'remark'        => "외주 입고 {$rc->receipt_no}",
                'warehouse_idx' => $rc->warehouse_idx,
            ], true);
            $runIdx = $run->run_idx;
            $this->linkIssueLots($run, $issue, $pass);
            $this->caseMaterials->linkRun($run, $issue);   // 이 외주 건으로 나간 자재 LOT ( 11-24 )
        }
        DB::table('subcon_receipt')->where('subcon_receipt_idx', $receiptIdx)->update([
            'status' => 'DONE', 'pass_qty' => $this->str($pass), 'fail_qty' => $this->str($fail), 'run_idx' => $runIdx, 'done_at' => $at, 'update_account_idx' => Auth::id(),
            'lot_idx' => $stockIn['lot_idx'], 'stock_txn_idx' => $stockIn['stock_txn_idx'],
        ]);
    }

    // 외주 입고로 생긴 실적 LOT ← 그 출고에서 내보낸 LOT ( RUN 방식 · 수량 = 출고 LOT 수량 × 이번 합격 ÷ 출고 수량 )
    private function linkIssueLots(WorkOrderOpRun $run, object $issue, float $pass): void {
        if (!$run->lot_idx) {
            return;
        }
        $lots = DB::table('subcon_issue_lot')->where('subcon_issue_idx', $issue->subcon_issue_idx)->get();
        if ($lots->isEmpty()) {
            return;
        }
        $ratio = (float) $issue->qty > self::EPS ? $pass / (float) $issue->qty : 1.0;
        $this->inputs->save($run, $lots->map(fn ($l) => [
            'input_type' => $l->input_type, 'lot_idx' => (int) $l->lot_idx, 'qty' => round((float) $l->qty * $ratio, 6),
        ])->all());
    }

    // 이 외주 공정으로 이미 내보낸 앞 공정 실적 LOT ( 12-14 · 취소 뺀 출고 ) — lot_idx → 수량
    public function sentLots(int $opIdx): array {
        return DB::table('subcon_issue_lot as x')->join('subcon_issue as i', 'i.subcon_issue_idx', '=', 'x.subcon_issue_idx')
            ->where('i.work_order_op_idx', $opIdx)->where('i.is_canceled', 'N')->where('x.input_type', WorkOrderRunInput::TYPE_RUN)
            ->groupBy('x.lot_idx')->selectRaw('x.lot_idx, SUM(x.qty) as n')->pluck('n', 'x.lot_idx')->map(fn ($n) => (float) $n)->all();
    }

    // 외주 출고에서 내보낸 LOT ( 화면 ) — subcon_issue_idx → [ lot_no · qty · 종류 ]
    public function issueLots(array $issueIdxs): array {
        if (!$issueIdxs) return [];
        return DB::table('subcon_issue_lot as s')->join('lot as l', 'l.lot_idx', '=', 's.lot_idx')->whereIn('s.subcon_issue_idx', $issueIdxs)
            ->orderBy('s.subcon_issue_lot_idx')->get(['s.subcon_issue_idx', 's.input_type', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('l') . ' as lot_no'), 's.qty'])
            ->groupBy('subcon_issue_idx')
            ->map(fn ($g) => $g->map(fn ($r) => ['input_type' => $r->input_type, 'lot_no' => $r->lot_no, 'qty' => (float) $r->qty])->values()->all())
            ->all();
    }

    /** @return array{0: WorkOrder, 1: Collection, 2: WorkOrderOp} */
    private function lockOp(int $opIdx): array {
        $op = WorkOrderOp::find($opIdx);
        if (!$op) {
            throw ValidationException::withMessages(['work_order_op_idx' => ['없는 공정입니다.']]);
        }
        $wo  = WorkOrder::whereKey($op->work_order_idx)->lockForUpdate()->first();
        $ops = WorkOrderOp::with('process')->where('work_order_idx', $wo->work_order_idx)->orderBy('seq')->get();
        return [$wo, $ops, $ops->firstWhere('work_order_op_idx', $opIdx)];
    }

    private function nextNo(string $table, string $col, string $prefix, Carbon $date): string {
        return \MesCore\Support\DocNumber::next($prefix . '-' . $date->format('ymd') . '-', $table, $col);
    }
}
