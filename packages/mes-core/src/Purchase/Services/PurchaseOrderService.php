<?php

namespace MesCore\Purchase\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Models\Attachment;
use MesCore\Basic\Services\AttachmentService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Purchase\Models\PurchaseOrder;
use MesCore\Purchase\Models\PurchaseOrderLine;
use MesCore\Purchase\Models\PurchaseOrderLineSource;
use MesCore\Purchase\Models\PurchaseRequest;
use MesCore\Purchase\Models\PurchaseRequestLine;
use Illuminate\Support\Facades\Auth;
use MesCore\Support\Money;

/**
 * 발주 저장 · 채번 · 삭제 ( 트랜잭션 경계 ) — docs/screens/40-구매자재.md
 *
 *   수주( SalesOrderService )와 같은 규칙. 다른 것
 *     거래처 = 구매처 구분 · 사용 중 / 품목 = 자재 대분류( 제품은 경고 후 허용 )
 *     아래 단계 = 입고 ( 입고된 줄은 품목 변경 · 삭제 불가, 수량은 입고량 아래로 못 줄임 )
 *   전자결재 ( 12-21 · A안 ) : 발주 결재를 쓰면 확정은 결재 승인으로만 — 규칙은 OrderApprovalGate ( 저장 · 삭제 · 마감 · 다시 열기 )
 */
class PurchaseOrderService {
    use \MesCore\Support\FormatsQty, \MesCore\Support\OrderHeaderActions;   // str() · num() ( 코드 검사 C-1 )

    public const NO_PREFIX = 'PO-';
    public const APPROVAL  = 'PURCHASE_ORDER';   // 전자결재 문서 종류 ( 12-21 )

    private function gate(): \MesCore\Approval\Services\OrderApprovalGate {
        return app(\MesCore\Approval\Services\OrderApprovalGate::class);
    }

    public function __construct(private AttachmentService $attachments, private OrderMaterialDemand $demand, private PurchaseRequestService $requests) {}

    /**
     * @param array $data 검증된 요청 ( 머리 + lines[] )
     * @return array{0: PurchaseOrder, 1: string[]} [ 저장된 발주, 경고 ]
     */
    public function save(array $data, ?PurchaseOrder $order): array {
        $order    = $order ?? new PurchaseOrder();
        $isNew    = !$order->exists;   // 알림 : 자재 발주 등록 ( 11-27 )
        // 전자결재 ( 12-21 ) : 결재 중이면 막고 · 확정은 결재로만 · 승인받은 내용과 비교할 값
        $data['status'] = $this->gate()->statusOnSave(self::APPROVAL, $order, $data['status'] ?? null);
        $sigBefore = $order->exists ? $this->gate()->signature($order) : null;
        $existing = $order->exists ? $order->lines()->get()->keyBy('purchase_order_line_idx') : collect();
        $lines    = array_values($data['lines']);
        $errors   = [];
        $warnings = [];

        // 구매처 : 구매처 구분이 켜진 사용 중 거래처 ( 수정할 때 원래 값이면 통과 )
        if ((int) $order->partner_idx !== (int) $data['partner_idx']) {
            $partner = Partner::find($data['partner_idx']);
            if (!$partner || $partner->is_supplier !== 'Y' || $partner->is_use !== 'Y') {
                $errors['partner_idx'] = ['구매처로 쓸 수 있는 사용 중 거래처가 아닙니다.'];   // E_PO_PARTNER_NOT_SUPPLIER
            } elseif ($order->exists && $existing->contains(fn ($l) => $l->hasDownstream())) {
                $errors['partner_idx'] = ['입고가 시작된 발주는 구매처를 바꿀 수 없습니다.'];   // E_PO_LINE_LOCKED
            }
        }

        $items = Item::whereIn('item_idx', array_column($lines, 'item_idx'))->get()->keyBy('item_idx');
        $keep  = [];

        // 출처 수주 줄 ( 수주 자재에서 ) : 그 수주 줄의 수주 자재( 주 자재 )여야 한다 · 같은 ( 수주 줄 · 자재 )는 한 줄만
        //   줄마다 출처 여러 개( 11-24 · sources [ { sales_order_line_idx, qty } ] ) — 예전 sales_order_line_idx 하나는 sources 하나로( 몫 = 줄 수량 )
        foreach ($lines as $i => $row) {
            $srcs = [];
            foreach (($row['sources'] ?? []) as $s) {
                $srcs[(int) $s['sales_order_line_idx']] = ['sales_order_line_idx' => (int) $s['sales_order_line_idx'], 'qty' => isset($s['qty']) && $s['qty'] !== '' ? (float) $s['qty'] : null];
            }
            if (!$srcs && !empty($row['sales_order_line_idx'])) {
                $srcs[(int) $row['sales_order_line_idx']] = ['sales_order_line_idx' => (int) $row['sales_order_line_idx'], 'qty' => null];
            }
            // 몫이 없으면 : 출처 하나 = 줄 수량
            if (count($srcs) === 1) {
                $k = array_key_first($srcs);
                $srcs[$k]['qty'] ??= (float) $row['qty'];
            }
            $lines[$i]['_sources'] = array_values($srcs);
        }
        // 출처 구매요청 ( 11-30 · 공구 요청 ) — requests [ { purchase_request_line_idx, qty } ] · 몫이 없으면 요청 하나 = 줄 수량
        foreach ($lines as $i => $row) {
            $reqs = [];
            foreach (($row['requests'] ?? []) as $r) {
                $reqs[(int) $r['purchase_request_line_idx']] = ['purchase_request_line_idx' => (int) $r['purchase_request_line_idx'], 'qty' => isset($r['qty']) && $r['qty'] !== '' ? (float) $r['qty'] : null];
            }
            if (count($reqs) === 1) {
                $k = array_key_first($reqs);
                $reqs[$k]['qty'] ??= (float) $row['qty'];
            }
            $lines[$i]['_requests'] = array_values($reqs);
        }
        $reqLineIdxs = collect($lines)->flatMap(fn ($r) => array_column($r['_requests'], 'purchase_request_line_idx'))->all();
        $reqLines    = PurchaseRequestLine::with('request')->whereIn('purchase_request_line_idx', $reqLineIdxs ?: [0])->get()->keyBy('purchase_request_line_idx');
        $reqOrdered  = $this->requests->orderedByLine($reqLineIdxs, $order->exists ? $order->purchase_order_idx : null);
        $oldReq      = $order->exists
            ? DB::table('purchase_order_line_request')->whereIn('purchase_order_line_idx', $existing->keys()->all() ?: [0])->get(['purchase_order_line_idx', 'purchase_request_line_idx'])
                ->groupBy('purchase_order_line_idx')->map(fn ($g) => $g->pluck('purchase_request_line_idx')->map(fn ($x) => (int) $x)->all())
            : collect();
        $seenReq = [];

        $pairs = [];
        foreach ($lines as $row) {
            foreach ($row['_sources'] as $s) {
                $pairs[] = [$s['sales_order_line_idx'], (int) $row['item_idx']];
            }
        }
        $demand = collect($this->demand->rows(null, $order->exists ? $order->purchase_order_idx : null, true, $pairs))
            ->keyBy(fn ($d) => $d['sales_order_line_idx'] . ':' . $d['item_idx']);
        $oldSource = $order->exists
            ? PurchaseOrderLineSource::whereIn('purchase_order_line_idx', $existing->keys())->get(['purchase_order_line_idx', 'sales_order_line_idx'])
                ->groupBy('purchase_order_line_idx')->map(fn ($g) => $g->pluck('sales_order_line_idx')->map(fn ($x) => (int) $x)->all())
            : collect();
        $seenPair = [];
        foreach ($lines as $i => $row) {
            $old  = !empty($row['purchase_order_line_idx']) ? $existing->get($row['purchase_order_line_idx']) : null;
            $item = $items->get($row['item_idx']);
            if (!empty($row['purchase_order_line_idx']) && !$old) {
                $errors["lines.{$i}.item_idx"] = ['이 발주의 품목이 아닙니다. 다시 열어 주세요.'];
                continue;
            }
            if ($old) {
                $keep[] = $old->purchase_order_line_idx;
            }

            // 품목 : 사용 중 품목 ( 자재 · 제품 — 제품은 경고 ). 기존 줄의 원래 품목이면 통과
            $sameItem = $old && (int) $old->item_idx === (int) $row['item_idx'];
            if (!$sameItem && (!$item || $item->is_use !== 'Y')) {
                $errors["lines.{$i}.item_idx"] = ['발주할 수 있는 품목이 아닙니다. ( 사용 중 품목 )'];   // E_PO_ITEM_NOT_MATERIAL
                continue;
            }

            if ($old && $old->hasDownstream()) {
                if (!$sameItem) {
                    $errors["lines.{$i}.item_idx"] = ['입고가 시작된 품목은 다른 품목으로 바꿀 수 없습니다.'];
                } elseif ((float) $row['qty'] < $old->minQty()) {
                    $errors["lines.{$i}.qty"] = ['입고된 수량( ' . $this->num($old->minQty()) . ' )보다 줄일 수 없습니다.'];
                }
            }

            $label = $item ? $item->item_code : '#' . ($i + 1);

            $remainSum = 0.0;
            foreach ($row['_sources'] as $s) {
                $key  = $s['sales_order_line_idx'] . ':' . (int) $row['item_idx'];
                $d    = $demand->get($key);
                $kept = $old && in_array($s['sales_order_line_idx'], $oldSource[$old->purchase_order_line_idx] ?? [], true) && $sameItem;
                if (!$d && $kept) {
                    // 이미 저장된 줄 그대로 ( 11-10 반제품 전개 전에 반제품으로 담은 줄 등 — 지금 소요에는 없지만 막지 않는다 )
                } elseif (!$d) {
                    $errors["lines.{$i}.item_idx"] = ['이 수주 품목의 자재가 아닙니다. 수주 자재에서 다시 담으세요.'];
                } elseif (isset($seenPair[$key])) {
                    $errors["lines.{$i}.item_idx"] = ["같은 수주 품목 · 자재( {$d['order_no']} #{$d['line_no']} )가 두 번 들어 있습니다. 하나로 합치세요."];
                } elseif (!$kept && ($d['order_status'] ?? 'CONFIRMED') !== 'CONFIRMED') {
                    $errors["lines.{$i}.item_idx"] = ['확정 상태 수주의 자재만 담을 수 있습니다.'];
                } elseif (count($row['_sources']) === 1 && (float) $row['qty'] > $d['remain_qty'] + 1e-9) {
                    $warnings[] = "{$label} : {$d['order_no']} #{$d['line_no']} 의 남은 소요( " . $this->num($d['remain_qty']) . ' )보다 많이 발주합니다.';   // W_PO_OVER_DEMAND
                }
                $remainSum += (float) ($d['remain_qty'] ?? 0);
                $seenPair[$key] = true;
            }
            // 출처 구매요청 ( 11-30 ) : 같은 품목 · 발주할 수 있는 요청( 요청 · 일부 발주 — 이미 이 줄에 걸린 것은 통과 ) · 한 요청 품목은 한 줄만 · 남은 수량보다 많으면 알림
            foreach ($row['_requests'] as $q) {
                $rl   = $reqLines->get($q['purchase_request_line_idx']);
                $kept = $old && in_array($q['purchase_request_line_idx'], $oldReq[$old->purchase_order_line_idx] ?? [], true);
                if (!$rl) {
                    $errors["lines.{$i}.item_idx"] = ['구매요청을 찾을 수 없습니다. 다시 담으세요.'];
                } elseif ((int) $rl->item_idx !== (int) $row['item_idx']) {
                    $errors["lines.{$i}.item_idx"] = ["구매요청( {$rl->request?->request_no} )의 품목과 다릅니다."];
                } elseif (isset($seenReq[$q['purchase_request_line_idx']])) {
                    $errors["lines.{$i}.item_idx"] = ["같은 구매요청 품목( {$rl->request?->request_no} )이 두 번 들어 있습니다. 하나로 합치세요."];
                } elseif (!$kept && !in_array($rl->request?->status, PurchaseRequest::OPEN_STATUSES, true)) {
                    $errors["lines.{$i}.item_idx"] = ["구매요청 {$rl->request?->request_no} 은 " . (PurchaseRequest::STATUSES[$rl->request?->status] ?? '') . ' 상태라 발주할 수 없습니다.'];
                } else {
                    $remain = (float) $rl->qty - ($reqOrdered[$rl->purchase_request_line_idx] ?? 0);
                    if ((float) $q['qty'] > $remain + 1e-9) {
                        $warnings[] = "{$label} : 구매요청 {$rl->request?->request_no} 의 남은 수량( " . $this->num(max(0, $remain)) . ' )보다 많이 발주합니다.';
                    }
                }
                $seenReq[$q['purchase_request_line_idx']] = true;
            }
            // 합쳐서 담은 줄 : 발주 수량이 묶은 수주들의 남은 소요 합보다 많으면 알림 ( 재고로 메운 몫은 줄어 있는 게 맞다 )
            if (count($row['_sources']) > 1 && (float) $row['qty'] > $remainSum + 1e-9) {
                $warnings[] = "{$label} : 묶은 수주 " . count($row['_sources']) . "건의 남은 소요 합( " . $this->num($remainSum) . ' )보다 많이 발주합니다.';
            }
            if ($row['due_date'] < $data['order_date']) {
                $warnings[] = "{$label} : 입고 예정일이 발주일보다 앞입니다.";   // W_DUE_BEFORE_ORDER
            } elseif (($data['status'] ?? 'CONFIRMED') === 'CONFIRMED' && $row['due_date'] < now()->toDateString()
                && (!$old || $old->due_date?->toDateString() !== $row['due_date'])) {
                $warnings[] = "{$label} : 입고 예정일이 이미 지났습니다.";   // W_DUE_PAST ( 바꾼 줄만 )
            }
            // 발주는 조달 구분이 구매인 품목만 ( 11-13 — 자재 · 제품 상관없이 · 사급 자재 · 만들어 쓰는 제품은 발주하지 않는다 ) · 이미 저장된 줄은 그대로
            if ($item && $item->procure_type !== 'BUY' && !$sameItem) {
                $errors["lines.{$i}.item_idx"] = [$item->procure_type === 'SUPPLIED'
                    ? '사급 자재는 발주할 수 없습니다. ( 품목관리의 조달 구분 )'
                    : '구매품으로 지정되지 않은 품목입니다. ( 품목관리에서 조달 구분을 구매로 )'];   // E_PO_ITEM_NOT_BUY
            }
            if ((float) ($row['unit_price'] ?? 0) == 0) {
                $warnings[] = "{$label} : 단가가 0 입니다.";   // W_PRICE_ZERO
            }
        }

        foreach ($existing as $idx => $old) {
            if (!in_array($idx, $keep, true) && $old->hasDownstream()) {
                $errors['lines'] = ["입고가 시작된 품목( {$old->item?->item_code} )은 지울 수 없습니다. 수량을 줄이세요."];
            } elseif (!in_array($idx, $keep, true) && $old->hasReference()) {
                $errors['lines'] = ["입고 기록( 검사대기 · 취소 포함 )이 있는 품목( {$old->item?->item_code} )은 지울 수 없습니다."];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $beforeReq = $order->exists ? $this->requests->requestIdxsOfOrders([$order->purchase_order_idx]) : [];
        DB::transaction(function () use ($order, $data, $lines, $existing, $beforeReq) {
            $order->fill([
                'order_date'  => $data['order_date'],
                'partner_idx' => $data['partner_idx'],
                'order_name'  => $data['order_name'] ?? null,
                'remark'      => $data['remark'] ?? null,
            ]);
            if (in_array($data['status'] ?? null, PurchaseOrder::EDITABLE_STATUSES, true)
                && in_array($order->status ?? 'CONFIRMED', PurchaseOrder::EDITABLE_STATUSES, true)) {
                $order->status = $data['status'];
            }
            if (!$order->exists) {
                $order->order_no = $this->nextOrderNo($data['order_date']);
            }
            $order->save();

            $total = 0;
            $keep  = [];
            foreach ($lines as $n => $row) {
                $line = !empty($row['purchase_order_line_idx'])
                    ? $existing->get($row['purchase_order_line_idx'])
                    : new PurchaseOrderLine(['purchase_order_idx' => $order->purchase_order_idx]);

                // decimal 캐스트에는 문자열로 넘긴다 ( float 은 brick/math 에서 경고 )
                $price  = (float) ($row['unit_price'] ?? 0);
                $amount = Money::mulRound($row['qty'], $row['unit_price'] ?? 0, 0);   // 십진수 계산 ( float 반올림 오차 — 12-30 )
                $line->fill([
                    'line_no'    => $n + 1,
                    'item_idx'   => $row['item_idx'],
                    'qty'        => (string) $row['qty'],
                    'unit_price' => (string) $price,
                    'amount'     => (string) $amount,
                    'due_date'   => $row['due_date'],
                    'remark'     => $row['remark'] ?? null,
                ])->save();

                // 출처 수주 줄 ( 여러 개 · 11-24 ) — 몫 = 그 수주의 「처리한」 소요 ( 합쳐서 담은 줄은 남은 소요 그대로 — 재고로 메운 몫 포함 · 다시 발주 대상으로 안 뜨게 )
                $sols = array_column($row['_sources'], 'sales_order_line_idx');
                PurchaseOrderLineSource::where('purchase_order_line_idx', $line->purchase_order_line_idx)
                    ->whereNotIn('sales_order_line_idx', $sols ?: [0])->delete();
                foreach ($row['_sources'] as $s) {
                    PurchaseOrderLineSource::updateOrCreate(
                        ['purchase_order_line_idx' => $line->purchase_order_line_idx, 'sales_order_line_idx' => $s['sales_order_line_idx']],
                        ['qty' => (string) ($s['qty'] ?? $row['qty'])]
                    );
                }

                // 출처 구매요청 ( 11-30 )
                $rls = array_column($row['_requests'], 'purchase_request_line_idx');
                DB::table('purchase_order_line_request')->where('purchase_order_line_idx', $line->purchase_order_line_idx)
                    ->whereNotIn('purchase_request_line_idx', $rls ?: [0])->delete();
                foreach ($row['_requests'] as $q) {
                    DB::table('purchase_order_line_request')->updateOrInsert(
                        ['purchase_order_line_idx' => $line->purchase_order_line_idx, 'purchase_request_line_idx' => $q['purchase_request_line_idx']],
                        ['qty' => $this->str((float) ($q['qty'] ?? $row['qty'])), 'create_account_idx' => Auth::id() ?? 0]
                    );
                }

                $total += $amount;
                $keep[] = $line->purchase_order_line_idx;
            }

            PurchaseOrderLine::where('purchase_order_idx', $order->purchase_order_idx)
                ->whereNotIn('purchase_order_line_idx', $keep ?: [0])
                ->delete();

            $order->total_amount = (string) $total;
            $order->save();

            // 구매요청 상태 ( 일부 발주 · 발주 완료 … ) — 빠진 요청도 다시 ( 11-30 )
            $this->requests->refresh(array_merge($beforeReq, $this->requests->requestIdxsOfOrders([$order->purchase_order_idx])));
        });

        if ($w = $this->gate()->afterSave(self::APPROVAL, $order, $sigBefore, '발주')) {
            $warnings[] = $w;
        }

        if ($isNew) {
            app(\MesCore\Support\BizNotifier::class)->purchaseOrderCreated($order);
        }

        return [$order->fresh(['partner', 'lines.item']), array_values(array_unique($warnings))];
    }

    // PO-YYMMDD-NNN ( 발주일 기준 날짜별 순번 ). 같은 날짜의 마지막 번호를 잠그고 +1
    public function nextOrderNo(string $orderDate): string {
        return \MesCore\Support\DocNumber::next(self::NO_PREFIX . date('ymd', strtotime($orderDate)) . '-', 'purchase_order', 'order_no');
    }

    /**
     * @return string 'deleted' | 'canceled'
     */
    public function delete(PurchaseOrder $order): string {
        $reqs = $this->requests->requestIdxsOfOrders([$order->purchase_order_idx]);   // 지우면 연결이 사라지므로 먼저 ( 11-30 )
        $this->gate()->close(self::APPROVAL, $order);   // 결재 중이면 닫는다 ( 12-21 )
        // 알림 : 발주 취소 ( 삭제 · 취소 — 11-27 )
        $result = app(\MesCore\Support\BizNotifier::class)->orderCanceled($order, 'PO', fn () => $this->deleteOrCancel($order, 'purchase_order'));   // Support/OrderHeaderActions
        $this->requests->refresh($reqs);   // 구매요청이 다시 「요청」으로
        return $result;
    }

    // 상태 바꾸기 ( 목록의 [마감] · 수정 화면의 [다시 열기] )
    public function changeStatus(PurchaseOrder $order, string $to): void {
        if ($to === 'CLOSED') {
            $this->gate()->close(self::APPROVAL, $order);   // 결재 중이면 닫는다 ( 12-21 )
        }
        $this->changeHeaderStatus($order, $to);   // Support/OrderHeaderActions
        if ($to === 'CONFIRMED' && $this->gate()->reopenStatus(self::APPROVAL, $order) === 'DRAFT') {
            $order->forceFill(['status' => 'DRAFT'])->save();   // 결재를 쓰는데 승인받지 않은 건은 미확정으로 연다 ( 12-21 )
        }
        $this->requests->refresh($this->requests->requestIdxsOfOrders([$order->purchase_order_idx]));   // 다시 열기 · 마감 → 구매요청 다시 계산 ( 11-30 )
    }

    // 날짜만 고치기 ( 완료 발주의 [수정] · 11-25 ) — 발주일 + 줄 입고 예정일. 상태 · 발주번호는 그대로
    public function editDates(PurchaseOrder $order, array $input): array {
        return $this->editHeaderDates($order, $input, ['order' => '발주일', 'due' => '입고 예정일', 'noun' => '발주']);   // Support/OrderHeaderActions
    }
}
