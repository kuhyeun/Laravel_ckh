<?php

namespace MesCore\Order\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\AttachmentService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Process;
use MesCore\Config\Services\BomService;
use MesCore\Config\Services\RoutingService;
use MesCore\Order\Models\RepairLink;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;

/**
 * 현물수정 수주 저장 · 삭제 ( 12-09 ) — 방식이 바뀌어 다시 만들 품목을 수주( order_type REPAIR )로 잡는다
 *   ( 재설계 3단계 · 12-09 : 원래 출하 줄에서 고르던 것을 품목 · 고객사 직접 입력으로 — 원래 수주 · 출하와 잇지 않는다 )
 *   고객사 : 사용 중 고객사 · 작업지시 · 출하가 생기면 못 바꿈
 *   줄    : 만들 품목 A ( 사용 중 제품 · 현물품 아님 ) · 도면은 그 품목 최신
 *   수량  : 현물 재고는 보지 않는다 ( 12-15 · 2차 — 수주를 먼저 등록하고 현물은 나중에 들어와 현물 입고 탭 [연결]로 붙는다 )
 *           연결된 현물 수량( repair_link ) 아래로 줄일 수 없다 · 연결이 있는 줄은 지울 수 없다 ( 먼저 연결 해제 )
 *   「현물수정 사용」( feature.repair ) 이 꺼져 있으면 저장을 막는다
 *   공정  : 품목 공정에서 원자재출고를 뺀 것이 처음 값 · 하나 이상
 *   자재  : 현물품( A-RP ) 1:1 한 줄 ( 4단계 · 12-09 ) — 작업지시가 수주 자재를 복사해 가고 자재출고에서 현물 LOT 를 출고한다
 *           LOT 추적 : 원래 LOT → 현물 LOT( 현물 입고 · parent ) → 이 지시에 투입 → 수정 LOT · 다른 자재는 출고관리 「BOM 외 자재」로
 *   재고  : 돌아온 물건 · 바꿀 제품은 현물 입고 탭에서 현물품으로 넣고 이 수주 줄에 연결한다 ( 수정 생산이 끝나면 A 새 LOT 로 들어온다 )
 *   삭제 : 연결된 현물이 있으면 막는다 · 마감 : 아직 생산에 출고되지 않은 연결이 있으면 막는다 ( 그 현물이 닫힌 수주에 묶인다 )
 */
class RepairOrderService {
    use \MesCore\Support\FormatsQty, \MesCore\Support\OrderHeaderActions;

    public const NO_PREFIX = 'RP-';

    private const EPS = 0.000001;

    public function __construct(private AttachmentService $attachments, private RoutingService $routings, private BomService $boms, private RepairItemService $repairItems) {}

    /** @return array{0: SalesOrder, 1: string[]} [ 저장된 수주, 경고 ] */
    public function save(array $data, ?SalesOrder $order): array {
        $this->repairItems->assertEnabled();
        $history  = app(SalesOrderHistory::class);
        $warnings = [];

        $order = DB::transaction(function () use ($data, $order, $history, &$warnings) {
            $rows = array_values($data['lines']);
            if ($order) {
                $order = SalesOrder::whereKey($order->sales_order_idx)->lockForUpdate()->firstOrFail();
            }
            $before   = $order ? $history->snapshot($order) : null;
            $existing = $order ? $order->lines()->with('item')->get()->keyBy('sales_order_line_idx') : collect();
            $order ??= new SalesOrder(['order_type' => SalesOrder::TYPE_REPAIR]);

            $items = Item::whereIn('item_idx', array_map('intval', array_column($rows, 'item_idx')) ?: [0])->get()->keyBy('item_idx');
            $this->assertHeader($data, $order, $existing);
            $this->assertLines($rows, $order, $existing, $items, $data['order_date'], $warnings);

            $order->fill([
                'order_date'   => $data['order_date'],
                'partner_idx'  => (int) $data['partner_idx'],
                'order_name'   => $data['order_name'] ?? null,
                'manager_name' => $data['manager_name'] ?? null,
                'remark'       => $data['remark'] ?? null,
            ]);
            if (!$order->exists) {
                $order->order_no = \MesCore\Support\DocNumber::next(self::NO_PREFIX . date('ymd', strtotime($data['order_date'])) . '-', 'sales_order', 'order_no');
            }
            $order->save();

            $total = 0;
            $keep  = [];
            foreach ($rows as $n => $row) {
                $line   = !empty($row['sales_order_line_idx']) ? $existing->get($row['sales_order_line_idx']) : null;
                $isNew  = !$line;
                $itemIdx = (int) $row['item_idx'];
                $price  = (float) ($row['unit_price'] ?? 0);
                $amount = round((float) $row['qty'] * $price, 0);
                $line ??= new SalesOrderLine([
                    'sales_order_idx'     => $order->sales_order_idx,
                    'item_idx'            => $itemIdx,
                    'drawing_version_idx' => DB::table('drawing_version')->where('item_idx', $itemIdx)->max('drawing_version_idx'),   // 최신 도면 ( 바뀐 방식 )
                ]);
                $line->fill([
                    'line_no'    => $n + 1,
                    'qty'        => (string) $row['qty'],
                    'unit_price' => (string) $price,
                    'amount'     => (string) $amount,
                    'due_date'   => $row['due_date'],
                    'remark'     => $row['remark'] ?? null,
                ])->save();

                // 공정은 보낸 것만 · 자재 = 현물품 1:1 ( 4단계 — 새 줄 · 작업지시 전인 옛 줄( 자재 없음 ) · 처음이면 현물품을 만든다 )
                if (isset($row['routing_lines'])) {
                    $this->routings->syncOrderLineRouting($line, $order->order_no, array_values($row['routing_lines']));
                }
                $repairIdx = $this->repairItems->itemFor($items->get($itemIdx) ?? $line->item)->item_idx;
                if ($isNew || ($line->directedQty() <= 0 && !$this->hasRepairBom($line, $repairIdx))) {
                    $this->boms->syncOrderLineBom($line, $order->order_no, [['child_item_idx' => $repairIdx, 'qty' => 1]]);
                }
                $total += $amount;
                $keep[] = $line->sales_order_line_idx;
            }
            SalesOrderLine::where('sales_order_idx', $order->sales_order_idx)->whereNotIn('sales_order_line_idx', $keep)->delete();

            $order->total_amount = (string) $total;
            $order->save();
            $history->record($order->sales_order_idx, $before ? 'UPDATE' : 'CREATE', $before, $history->snapshot($order));
            return $order;
        });

        return [$order->fresh(['partner', 'lines.item']), array_values(array_unique($warnings))];
    }

    // 고객사 — 사용 중 고객사 · 작업지시 · 출하가 생긴 뒤에는 바꿀 수 없다
    private function assertHeader(array $data, SalesOrder $order, Collection $existing): void {
        if ($order->exists && $order->status !== 'CONFIRMED') {
            throw ValidationException::withMessages(['status' => [SalesOrder::STATUSES[$order->status] . ' 상태의 현물수정은 고칠 수 없습니다.']]);
        }
        $partner = (int) $data['partner_idx'];
        if ($order->exists && (int) $order->partner_idx === $partner) {
            return;
        }
        if (!DB::table('partner')->where('partner_idx', $partner)->where('is_customer', 'Y')->where('is_use', 'Y')->exists()) {
            throw ValidationException::withMessages(['partner_idx' => ['고객사를 고르세요. ( 사용 중 고객사 )']]);
        }
        if ($order->exists && $existing->contains(fn (SalesOrderLine $l) => $l->hasDownstream())) {
            throw ValidationException::withMessages(['partner_idx' => ['작업지시 · 출하가 있어 고객사를 바꿀 수 없습니다.']]);
        }
    }

    private function assertLines(array $rows, SalesOrder $order, Collection $existing, Collection $items, string $orderDate, array &$warnings): void {
        $errors = [];
        $keep   = [];
        $links  = RepairLink::sumsByOrderLine($existing->keys()->all());   // 줄별 연결된 현물 ( 12-15 )

        foreach ($rows as $i => $row) {
            $itemIdx = (int) $row['item_idx'];
            $item    = $items->get($itemIdx);
            $old     = null;
            if (!empty($row['sales_order_line_idx'])) {
                $old = $existing->get($row['sales_order_line_idx']);
                if (!$old || (int) $old->item_idx !== $itemIdx) {
                    $errors["lines.{$i}.qty"] = ['이 현물수정의 품목이 아닙니다. 다시 열어 주세요.'];
                    continue;
                }
                $keep[] = $old->sales_order_line_idx;
            } elseif (!$item || $item->is_use !== 'Y' || $item->item_type !== 'PRODUCT' || $item->item_kind === Item::KIND_REPAIR) {
                $errors["lines.{$i}.item_idx"] = ['사용 중인 제품만 넣을 수 있습니다. ( 현물품 · 자재 · 세트는 안 됨 )'];
                continue;
            }

            $min = $old ? max($old->minQty(), $old->directedQty()) : 0;
            if ($old && (float) $row['qty'] < min($min, (float) $old->qty) - self::EPS) {
                $errors["lines.{$i}.qty"] = ['작업지시 · 생산 · 출하된 수량( ' . $this->num($min) . ' )보다 줄일 수 없습니다.'];
            }
            $linked = $old ? ($links[$old->sales_order_line_idx]['qty'] ?? 0) : 0;
            if ($linked > 0 && (float) $row['qty'] < $linked - self::EPS) {
                $errors["lines.{$i}.qty"] = ['연결된 현물( ' . $this->num($linked) . ' )보다 줄일 수 없습니다. 현물 입고 탭에서 연결을 먼저 해제하세요.'];
            }

            if (isset($row['routing_lines'])) {
                if ($old && $old->directedQty() > 0) {
                    $errors["lines.{$i}.routing_lines"] = ['작업지시가 생성된 품목의 공정은 바꿀 수 없습니다.'];
                } else {
                    $prefix = "lines.{$i}.routing_lines";
                    try {
                        $own = $old ? $this->routings->orderLineRouting($old->sales_order_line_idx) : null;
                        foreach ($this->routings->assertLines(array_values($row['routing_lines']), $own, $prefix) as $w) {
                            $warnings[] = "{$item?->item_code} : {$w}";
                        }
                        $errors += self::rmOutErrors(array_values($row['routing_lines']), $prefix);
                    } catch (ValidationException $e) {
                        $errors += $e->errors();
                    }
                }
            } elseif (!$old) {
                $errors["lines.{$i}.routing_lines"] = ['공정을 1개 이상 등록하세요.'];
            }

            if ($row['due_date'] < $orderDate) {
                $warnings[] = "{$item?->item_code} : 납품일이 접수일보다 앞입니다.";
            }
        }

        foreach ($existing as $idx => $old) {
            if (in_array($idx, $keep, true)) {
                continue;
            }
            if ($old->hasDownstream() || $old->hasReference()) {
                $errors['lines'] = ["생산계획 · 작업지시 · 출하 기록( 취소 포함 )이 있는 품목( {$old->item?->item_code} )은 지울 수 없습니다."];
            } elseif (isset($links[$idx])) {
                $errors['lines'] = ["현물이 연결된 품목( {$old->item?->item_code} )은 지울 수 없습니다. 현물 입고 탭에서 연결을 먼저 해제하세요."];
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    // 수주 자재가 그 현물품 한 줄인지
    private function hasRepairBom(SalesOrderLine $line, int $repairIdx): bool {
        $bom = $this->boms->orderLineBom($line->sales_order_line_idx);
        return $bom && $bom->lines()->where('child_item_idx', $repairIdx)->exists();
    }

    // 원자재출고 공정은 넣지 않는다 ( 생산계획의 [공정] 저장도 같이 쓴다 )
    public static function rmOutErrors(array $lines, string $prefix): array {
        $rm = Process::where('is_system', 'Y')->where('system_key', Process::SYS_RM_OUT)->pluck('process_idx')->flip();
        $errors = [];
        foreach ($lines as $j => $l) {
            if ($rm->has((int) $l['process_idx'])) {
                $errors["{$prefix}.{$j}.process_idx"] = ['현물수정에는 원자재출고 공정을 넣지 않습니다.'];
            }
        }
        return $errors;
    }

    /**
     * 삭제 — 작업지시 · 생산 · 출하가 있으면 막고 · 취소된 기록만 있으면 취소 · 없으면 지운다
     * @return string 'deleted' | 'canceled'
     */
    public function delete(SalesOrder $order): string {
        $order->load('lines');
        if (RepairLink::whereIn('sales_order_line_idx', $order->lines->pluck('sales_order_line_idx'))->exists()) {
            throw ValidationException::withMessages(['status' => ["{$order->order_no} 에 연결된 현물이 있어 삭제할 수 없습니다. 현물 입고 탭에서 연결을 먼저 해제하세요."]]);
        }
        if ($order->hasDownstream()) {
            throw ValidationException::withMessages(['status' => ["{$order->order_no} 는 작업지시 · 출하가 있어 삭제할 수 없습니다. 작업지시 · 출하를 먼저 취소하세요."]]);
        }
        $plans = DB::table('production_plan_source as s')->join('production_plan as p', 'p.production_plan_idx', '=', 's.production_plan_idx')
            ->whereIn('s.sales_order_line_idx', $order->lines->pluck('sales_order_line_idx'))->where('p.status', '!=', 'CANCELED')->pluck('p.plan_no');
        if ($plans->isNotEmpty()) {
            throw ValidationException::withMessages(['status' => ["{$order->order_no} 는 생산계획( {$plans->implode(', ')} )이 있어 삭제할 수 없습니다. 생산계획을 먼저 지우세요."]]);
        }
        $history = app(SalesOrderHistory::class);
        $before  = $history->snapshot($order);
        $result  = $this->deleteOrCancel($order, 'sales_order');
        $history->record($order->sales_order_idx, $result === 'deleted' ? 'DELETE' : 'CANCEL', $before, $result === 'deleted' ? null : $history->snapshot($order));
        return $result;
    }

    // 마감( CLOSED ) · 다시 열기( CONFIRMED · 완료에서만 )
    public function changeStatus(SalesOrder $order, string $to): void {
        if ($order->status === 'CANCELED') {
            throw ValidationException::withMessages(['status' => ["{$order->order_no} 는 취소되었습니다."]]);
        }
        if ($to === 'CLOSED') {
            $open = collect(RepairLink::sumsByOrderLine($order->lines()->pluck('sales_order_line_idx')->all()))->sum(fn ($s) => max(0, $s['qty'] - $s['issued']));
            if ($open > self::EPS) {
                throw ValidationException::withMessages(['status' => ["{$order->order_no} 에 아직 생산에 쓰지 않은 연결 현물( {$this->num($open)} )이 있어 마감할 수 없습니다. 연결을 먼저 해제하세요."]]);
            }
        }
        $history = app(SalesOrderHistory::class);
        $before  = $history->snapshot($order);
        $this->changeHeaderStatus($order, $to);
        $history->record($order->sales_order_idx, 'STATUS', $before, $history->snapshot($order));
    }
}
