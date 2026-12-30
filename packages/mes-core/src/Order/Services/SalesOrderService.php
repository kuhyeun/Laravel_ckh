<?php

namespace MesCore\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Models\Attachment;
use MesCore\Basic\Services\AttachmentService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Config\Services\RoutingService;
use MesCore\Config\Services\BomService;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Support\Money;

/**
 * 수주 저장 · 채번 · 삭제 ( 트랜잭션 경계 ) — docs/screens/30-수주.md
 *
 *   저장 : 머리 + 줄 한 트랜잭션. 요청에 없는 기존 줄은 지우고, 기존 줄 IDX 는 유지 ( 작업지시 · 출하가 가리킨다 )
 *   금액 : 줄 금액 = 수량 × 단가( 원 단위 반올림 ), 머리 합계 = 줄 금액 합 — 서버가 계산한다
 *   잠금 : 아래 단계( 생산 · 출하 )가 붙은 줄은 품목 변경 · 삭제 불가, 수량은 생산 · 출하량 아래로 못 줄임 ( §6 )
 *   삭제 : 아래 단계가 없으면 지운다( 줄 · 첨부까지 ), 있으면 취소 상태로
 *   공정 : 줄마다 수주 라우팅( ③ )을 항상 만든다 — 품목 라우팅( ② ) 복사 + 이 수주에서 고친 공정 · 변경 이력 ( docs/라우팅-3단계-설계.md )
 *          그 줄로 작업지시( 취소 제외 )가 생기면 공정은 잠긴다
 *   자재 : 줄마다 수주 자재( 품목 BOM 복사 + 대체 자재 )를 항상 만든다 — 공정과 같은 규칙( 잠금 · 이력 ) · docs/대체자재-수주자재-설계.md
 *          투입 지점은 수주 공정 줄 ( 화면은 수주 공정의 순서 routing_seq 로 보낸다 — 공정을 먼저 저장하고 잇는다 )
 */
class SalesOrderService {
    use \MesCore\Support\FormatsQty, \MesCore\Support\OrderHeaderActions;   // str() · num() ( 코드 검사 C-1 )

    public const NO_PREFIX = 'SO-';
    public const APPROVAL  = 'SALES_ORDER';   // 전자결재 문서 종류 ( 12-21 · A안 — 승인 = 확정 · OrderApprovalGate )

    private function gate(): \MesCore\Approval\Services\OrderApprovalGate {
        return app(\MesCore\Approval\Services\OrderApprovalGate::class);
    }

    public function __construct(private AttachmentService $attachments, private RoutingService $routings, private BomService $boms) {}

    /**
     * @param array $data 검증된 요청 ( 머리 + lines[] )
     * @return array{0: SalesOrder, 1: string[]} [ 저장된 수주, 경고 ]
     */
    public function save(array $data, ?SalesOrder $order): array {
        $order    = $order ?? new SalesOrder();
        $isNew    = !$order->exists;   // 알림 : 수주 등록 ( 11-27 )
        // 전자결재 ( 12-21 · A안 ) : 결재 중이면 막고 · 확정은 결재로만 · 승인받은 내용과 비교할 값
        $data['status'] = $this->gate()->statusOnSave(self::APPROVAL, $order, $data['status'] ?? null);
        $sigBefore = $order->exists ? $this->gate()->signature($order) : null;
        $existing = $order->exists ? $order->lines()->get()->keyBy('sales_order_line_idx') : collect();
        $lines    = array_values($data['lines']);
        $errors   = [];
        $warnings = [];

        // 고객사 : 고객사 구분이 켜진 사용 중 거래처 ( 수정할 때 원래 값이면 통과 )
        $partnerChanged = (int) $order->partner_idx !== (int) $data['partner_idx'];
        if ($partnerChanged) {
            $partner = Partner::find($data['partner_idx']);
            if (!$partner || $partner->is_customer !== 'Y' || $partner->is_use !== 'Y') {
                $errors['partner_idx'] = ['고객사로 쓸 수 있는 사용 중 거래처가 아닙니다.'];   // E_ORDER_PARTNER_NOT_CUSTOMER
            } elseif ($order->exists && $existing->contains(fn ($l) => $l->hasDownstream())) {
                $errors['partner_idx'] = ['생산 · 출하가 시작된 수주는 고객사를 바꿀 수 없습니다.'];   // E_ORDER_LINE_LOCKED
            }
        }

        $items = Item::whereIn('item_idx', array_column($lines, 'item_idx'))->get()->keyBy('item_idx');
        $keep  = [];
        foreach ($lines as $i => $row) {
            $old  = !empty($row['sales_order_line_idx']) ? $existing->get($row['sales_order_line_idx']) : null;
            $item = $items->get($row['item_idx']);
            if (!empty($row['sales_order_line_idx']) && !$old) {
                $errors["lines.{$i}.item_idx"] = ['이 수주의 품목이 아닙니다. 다시 열어 주세요.'];
                continue;
            }
            if ($old) {
                $keep[] = $old->sales_order_line_idx;
            }

            // 품목 : 사용 중 제품 · 판매 여부가 켜진 자재 ( 11-27 — 세트 구성품 ) · 세트 자체는 X ( 화면이 구성품으로 펼친다 ) · 기존 줄의 원래 품목이면 통과
            $sameItem = $old && (int) $old->item_idx === (int) $row['item_idx'];
            if (!$sameItem && (!$item || !in_array($item->item_type, ['PRODUCT', 'MATERIAL'], true) || $item->is_use !== 'Y')) {
                $errors["lines.{$i}.item_idx"] = [$item?->item_type === 'SET' ? '세트는 구성 품목으로 펼쳐서 넣습니다.' : '수주할 수 있는 품목이 아닙니다. ( 사용 중인 제품 · 판매 자재 )'];   // E_ORDER_ITEM_NOT_PRODUCT
                continue;
            }
            // 판매 여부가 꺼진 제품( 안 파는 반제품 등 )은 수주하지 않는다 ( 11-13 · 기존 줄은 그대로 )
            if (!$sameItem && $item->is_sale !== 'Y') {
                $errors["lines.{$i}.item_idx"] = ['판매하지 않는 품목입니다. ( 품목관리의 판매 여부 )'];   // E_ORDER_ITEM_NOT_SALE
                continue;
            }

            // 아래 단계가 붙은 줄
            if ($old && $old->hasDownstream()) {
                if (!$sameItem) {
                    $errors["lines.{$i}.item_idx"] = ['생산 · 출하가 시작된 품목은 다른 품목으로 바꿀 수 없습니다.'];
                } elseif ((float) $row['qty'] < $old->minQty()) {
                    $errors["lines.{$i}.qty"] = ['생산 · 출하( 출하대기 포함 )된 수량( ' . $this->num($old->minQty()) . ' )보다 줄일 수 없습니다.'];
                }
            }

            // 경고
            $label = $item ? "{$item->item_code}" : '#' . ($i + 1);
            if ($row['due_date'] < $data['order_date']) {
                $warnings[] = "{$label} : 납품일이 수주일보다 앞입니다.";   // W_DUE_BEFORE_ORDER
            } elseif (($data['status'] ?? 'CONFIRMED') === 'CONFIRMED' && $row['due_date'] < now()->toDateString()
                && (!$old || $old->due_date?->toDateString() !== $row['due_date'])) {
                $warnings[] = "{$label} : 납품일이 이미 지났습니다.";   // W_DUE_PAST ( 바꾼 줄만 )
            }
            if ($item && $item->item_kind === 'SEMI' && !$sameItem) {
                $warnings[] = "{$label} : 반제품입니다. 반제품 출하는 예외적인 경우입니다.";   // W_ITEM_SEMI
            }
            if ((float) ($row['unit_price'] ?? 0) == 0) {
                $warnings[] = "{$label} : 단가가 0 입니다.";   // W_PRICE_ZERO
            }

            // 공정 : 작업지시가 생긴 줄은 잠김 · 검사 · 선행 승인 규칙은 라우팅과 같다 ( 공정 없음은 허용 — 작업지시에서 넣는다 )
            if (isset($row['routing_lines'])) {
                if ($old && $old->directedQty() > 0) {
                    $errors["lines.{$i}.routing_lines"] = ['작업지시가 생성된 품목의 공정은 바꿀 수 없습니다.'];
                } else {
                    try {
                        $own = $old ? $this->routings->orderLineRouting($old->sales_order_line_idx) : null;
                        foreach ($this->routings->assertLines(array_values($row['routing_lines']), $own, "lines.{$i}.routing_lines", true) as $w) {
                            $warnings[] = "{$label} : {$w}";
                        }
                    } catch (ValidationException $e) {
                        $errors += $e->errors();
                    }
                }
            }

            // 자재 : 공정과 같은 잠금 · 자기 자신 · 순환 · 대체 자재 규칙
            if (isset($row['material_lines'])) {
                if ($old && $old->directedQty() > 0) {
                    $errors["lines.{$i}.material_lines"] = ['작업지시가 생성된 품목의 자재는 바꿀 수 없습니다.'];
                } else {
                    try {
                        $this->boms->assertLines((int) $row['item_idx'], array_values($row['material_lines']), "lines.{$i}.material_lines");
                    } catch (ValidationException $e) {
                        $errors += $e->errors();
                    }
                    $errors += $this->materialOnlyErrors($row, $old, "lines.{$i}.material_lines");
                }
            }
        }

        // 지워지는 기존 줄 중 아래 단계가 붙은 것
        foreach ($existing as $idx => $old) {
            if (!in_array($idx, $keep, true) && $old->hasDownstream()) {
                $errors['lines'] = ["생산 · 출하가 시작된 품목( {$old->item?->item_code} )은 지울 수 없습니다. 수량을 줄이세요."];
            } elseif (!in_array($idx, $keep, true) && $old->hasReference()) {
                $errors['lines'] = ["작업지시 · 출하 · 발주 기록( 취소 포함 )이 있는 품목( {$old->item?->item_code} )은 지울 수 없습니다."];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        // 변경 이력 ( 11-30 · 수주이력관리 ) — 바뀌기 전 모습
        $history = app(SalesOrderHistory::class);
        $before  = $order->exists ? $history->snapshot($order) : null;

        DB::transaction(function () use ($order, $data, $lines, $existing, $history, $before) {
            $order->fill([
                'order_date'     => $data['order_date'],
                'partner_idx'    => $data['partner_idx'],
                'order_name'     => $data['order_name'] ?? null,
                'customer_po_no' => $data['customer_po_no'] ?? null,
                'manager_name'   => $data['manager_name'] ?? null,
                'remark'         => $data['remark'] ?? null,
            ]);
            if (in_array($data['status'] ?? null, SalesOrder::EDITABLE_STATUSES, true)
                && in_array($order->status ?? 'CONFIRMED', SalesOrder::EDITABLE_STATUSES, true)) {
                $order->status = $data['status'];
            }
            if (!$order->exists) {
                $order->order_no = $this->nextOrderNo($data['order_date']);
            }
            $order->save();

            $total = 0;
            $keep  = [];
            foreach ($lines as $n => $row) {
                $line = !empty($row['sales_order_line_idx'])
                    ? $existing->get($row['sales_order_line_idx'])
                    : new SalesOrderLine(['sales_order_idx' => $order->sales_order_idx]);

                // decimal 캐스트에는 문자열로 넘긴다 ( float 은 brick/math 에서 경고 )
                $price  = (float) ($row['unit_price'] ?? 0);
                $amount = Money::mulRound($row['qty'], $row['unit_price'] ?? 0, 0);   // 십진수 계산 ( float 반올림 오차 — 12-30 )
                $line->fill([
                    'line_no'    => $n + 1,
                    'item_idx'   => $row['item_idx'],
                    'drawing_version_idx' => $this->drawingOf($line, $row),   // 도면 버전 ( 12-01 · 고른 버전 · 없으면 최신 )
                    'qty'        => (string) $row['qty'],
                    'unit_price' => (string) $price,
                    'amount'     => (string) $amount,
                    'due_date'   => $row['due_date'],
                    'remark'     => $row['remark'] ?? null,
                ])->save();

                // 수주 라우팅( ③ ) — 보낸 공정이 없으면 그대로( 없거나 품목을 바꿨으면 품목 라우팅 복사 )
                $routingLines = isset($row['routing_lines']) ? array_values($row['routing_lines']) : null;
                $this->routings->syncOrderLineRouting($line, $order->order_no, $routingLines);

                // 수주 자재 — 공정 다음 ( 투입 지점이 수주 공정 줄을 가리킨다 )
                //   보낸 자재 중 품목 BOM 에 없는 것은 품목 BOM 에도 등록 ( 없으면 BOM 생성 · 있으면 대체 자재 / 새 자재 줄 ) — 수주 쓰기 권한으로
                $materialLines = isset($row['material_lines']) ? array_values($row['material_lines']) : null;
                if ($materialLines !== null) {
                    $materialLines = $this->boms->absorbIntoItemBom($line, $order->order_no, $materialLines);
                }
                $this->boms->syncOrderLineBom($line, $order->order_no, $materialLines);

                $total += $amount;
                $keep[] = $line->sales_order_line_idx;
            }

            SalesOrderLine::where('sales_order_idx', $order->sales_order_idx)
                ->whereNotIn('sales_order_line_idx', $keep ?: [0])
                ->delete();

            $order->total_amount = (string) $total;
            $order->save();

            $history->record($order->sales_order_idx, $before ? 'UPDATE' : 'CREATE', $before, $history->snapshot($order));
        });

        if ($w = $this->gate()->afterSave(self::APPROVAL, $order, $sigBefore, '수주')) {
            $warnings[] = $w;
        }

        if ($isNew) {
            app(\MesCore\Support\BizNotifier::class)->salesOrderCreated($order);
        }

        return [$order->fresh(['partner', 'lines.item']), array_values(array_unique($warnings))];
    }

    /**
     * 수주 줄 하나의 공정 · 자재만 저장 ( 생산계획 화면의 [공정] · [자재] — 수주 줄의 것을 같이 고친다 · docs/생산계획-설계.md )
     *   규칙은 수주 저장과 같다 : 작업지시가 생긴 줄은 잠김 · 라우팅 검사 · 자재 검사 · 품목 BOM 에 없는 자재는 품목 BOM 에도 등록
     *   $routingLines / $materialLines : null = 그대로
     * @return string[] 경고
     */
    public function saveLineSetup(SalesOrderLine $line, ?array $routingLines, ?array $materialLines): array {
        $line->loadMissing('order', 'item');
        $errors   = [];
        $warnings = [];
        $label    = $line->item?->item_code ?? '#' . $line->line_no;

        if (!in_array($line->order?->status, SalesOrder::EDITABLE_STATUSES, true) || $line->line_status === 'CANCELED') {
            throw ValidationException::withMessages(['line' => ['완료 · 취소된 수주 품목은 공정 · 자재를 바꿀 수 없습니다.']]);
        }
        // 현물수정( 12-09 ) : 자재는 현물품 1:1 로 정해져 있어 고치지 않는다( RepairOrderService ) · 공정에 원자재출고를 넣지 않는다
        $repair = $line->order->isRepair();
        if ($repair) {
            if ($materialLines) {
                $errors['material_lines'] = ['현물수정의 자재는 현물품으로 정해져 있어 바꿀 수 없습니다. 다른 자재는 출고관리에서 「BOM 외 자재」로 출고하세요.'];
            }
            $errors += RepairOrderService::rmOutErrors(array_values($routingLines ?? []), 'routing_lines');
            $materialLines = null;
        }
        $locked = $line->directedQty() > 0;

        if ($routingLines !== null) {
            if ($locked) {
                $errors['routing_lines'] = ['작업지시가 생성된 품목의 공정은 바꿀 수 없습니다.'];
            } else {
                try {
                    $own = $this->routings->orderLineRouting($line->sales_order_line_idx);
                    foreach ($this->routings->assertLines(array_values($routingLines), $own, 'routing_lines', true) as $w) {
                        $warnings[] = "{$label} : {$w}";
                    }
                } catch (ValidationException $e) {
                    $errors += $e->errors();
                }
            }
        }
        if ($materialLines !== null) {
            if ($locked) {
                $errors['material_lines'] = ['작업지시가 생성된 품목의 자재는 바꿀 수 없습니다.'];
            } else {
                try {
                    $this->boms->assertLines((int) $line->item_idx, array_values($materialLines), 'material_lines');
                } catch (ValidationException $e) {
                    $errors += $e->errors();
                }
                $errors += $this->materialOnlyErrors(['item_idx' => $line->item_idx, 'material_lines' => $materialLines], $line, 'material_lines');
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($line, $routingLines, $materialLines, $repair) {
            $orderNo = $line->order->order_no;
            if ($routingLines !== null) {
                $this->routings->syncOrderLineRouting($line, $orderNo, array_values($routingLines));
            }
            if ($repair) {
                return;   // 자재는 빈 채로 둔다
            }
            $materials = $materialLines !== null ? $this->boms->absorbIntoItemBom($line, $orderNo, array_values($materialLines)) : null;
            $this->boms->syncOrderLineBom($line, $orderNo, $materials);
        });
        return array_values(array_unique($warnings));
    }

    /**
     * 수주 자재 · 대체 자재는 자재( MATERIAL )만 — 화면 고르기도 자재만
     *   이미 들어 있던 값( 지금 수주 자재 · 품목 BOM 에서 복사해 온 반제품 등 )은 그대로 허용
     */
    private function materialOnlyErrors(array $row, ?SalesOrderLine $old, string $prefix): array {
        $lines = array_values($row['material_lines']);
        $ids   = collect($lines)->pluck('child_item_idx')->merge(collect($lines)->flatMap(fn ($l) => array_column($l['substitutes'] ?? [], 'child_item_idx')))
            ->map(fn ($v) => (int) $v)->unique();
        $types = Item::whereIn('item_idx', $ids)->pluck('item_type', 'item_idx');
        $kept  = array_flip(array_merge(
            $old ? $this->boms->childIdsOf($this->boms->orderLineBom($old->sales_order_line_idx)) : [],
            $this->boms->childIdsOf($this->boms->activeItemBom((int) $row['item_idx']))
        ));
        $bad = fn ($id) => ($types[$id] ?? null) !== 'MATERIAL' && !isset($kept[(int) $id]);

        $errors = [];
        foreach ($lines as $j => $l) {
            if ($bad($l['child_item_idx'])) {
                $errors["{$prefix}.{$j}.child_item_idx"] = ['자재만 고를 수 있습니다.'];
            }
            foreach (array_values($l['substitutes'] ?? []) as $k => $s) {
                if ($bad($s['child_item_idx'])) {
                    $errors["{$prefix}.{$j}.substitutes.{$k}.child_item_idx"] = ['자재만 고를 수 있습니다.'];
                }
            }
        }
        return $errors;
    }

    // SO-YYMMDD-NNN ( 수주일 기준 날짜별 순번 ). 같은 날짜의 마지막 번호를 잠그고 +1
    public function nextOrderNo(string $orderDate): string {
        return \MesCore\Support\DocNumber::next(self::NO_PREFIX . date('ymd', strtotime($orderDate)) . '-', 'sales_order', 'order_no');
    }

    /**
     * @return string 'deleted' | 'canceled'
     */
    public function delete(SalesOrder $order): string {
        $history = app(SalesOrderHistory::class);
        $before  = $history->snapshot($order);
        $this->gate()->close(self::APPROVAL, $order);   // 결재 중이면 닫는다 ( 12-21 )
        // 알림 : 수주 취소 ( 삭제 · 취소 — 11-27 )
        $result = app(\MesCore\Support\BizNotifier::class)->orderCanceled($order, 'SO', fn () => $this->deleteOrCancel($order, 'sales_order'));   // Support/OrderHeaderActions
        // 변경 이력 ( 11-30 ) — 지우면 기록만 남는다
        $history->record($order->sales_order_idx, $result === 'deleted' ? 'DELETE' : 'CANCEL', $before, $result === 'deleted' ? null : $history->snapshot($order));
        return $result;
    }

    // 상태 바꾸기 ( 목록의 [마감] · [다시 열기] )
    public function changeStatus(SalesOrder $order, string $to): void {
        $history = app(SalesOrderHistory::class);
        $before  = $history->snapshot($order);
        if ($to === 'CLOSED') {
            $this->gate()->close(self::APPROVAL, $order);   // 결재 중이면 닫는다 ( 12-21 )
        }
        $this->changeHeaderStatus($order, $to);   // Support/OrderHeaderActions
        if ($to === 'CONFIRMED' && $this->gate()->reopenStatus(self::APPROVAL, $order) === 'DRAFT') {
            $order->forceFill(['status' => 'DRAFT'])->save();   // 결재를 쓰는데 승인받지 않은 건은 미확정으로 연다 ( 12-21 )
        }
        $history->record($order->sales_order_idx, 'STATUS', $before, $history->snapshot($order));   // 변경 이력 ( 11-30 )
    }

    // 날짜만 고치기 ( 완료 수주의 [수정] · 11-25 ) — 수주일 + 줄 납품일. 상태 · 수주번호는 그대로
    public function editDates(SalesOrder $order, array $input): array {
        $history = app(SalesOrderHistory::class);
        $before  = $history->snapshot($order);
        $result  = $this->editHeaderDates($order, $input, ['order' => '수주일', 'due' => '납품일', 'noun' => '수주']);   // Support/OrderHeaderActions
        $history->record($order->sales_order_idx, 'DATES', $before, $history->snapshot($order));   // 변경 이력 ( 11-30 )
        return $result;
    }

    /**
     * 수주 품목 도면 버전 ( 12-01 ) — 보낸 버전이 그 품목의 것이면 그대로 · 칸을 안 보냈으면 같은 품목일 때 지금 값 그대로
     *   그 밖( 비움 · 다른 품목 버전 · 품목을 바꿈 )은 그 품목의 최신 버전 ( 없으면 null )
     */
    private function drawingOf(SalesOrderLine $line, array $row): ?int {
        $itemIdx = (int) $row['item_idx'];
        if (array_key_exists('drawing_version_idx', $row)) {
            $want = $row['drawing_version_idx'] ? (int) $row['drawing_version_idx'] : null;
            if ($want && DB::table('drawing_version')->where('drawing_version_idx', $want)->where('item_idx', $itemIdx)->exists()) return $want;
        } elseif ($line->exists && (int) $line->item_idx === $itemIdx && $line->drawing_version_idx) {
            return (int) $line->drawing_version_idx;
        }
        $latest = DB::table('drawing_version')->where('item_idx', $itemIdx)->max('drawing_version_idx');
        return $latest ? (int) $latest : null;
    }
}
