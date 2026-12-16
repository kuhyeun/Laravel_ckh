<?php

namespace MesCore\Shipment\Services;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Warehouse;
use MesCore\Order\Models\SalesOrder;
use MesCore\Order\Models\SalesOrderLine;
use MesCore\Shipment\Models\Shipment;
use MesCore\Shipment\Models\ShipmentLine;
use MesCore\Shipment\Models\ShipmentPick;
use MesCore\Stock\Models\StockBalance;
use MesCore\Stock\Models\StockLedger;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\StockService;
use MesCore\Stock\Services\StockTxnDateService;
use MesCore\Support\DateEdit;

/**
 * 출하 ( SHP-02 ) — docs/screens/60-출하.md
 *
 *   단계   : 출하대기( WAIT ) → 결재( 설정 ) → 출하검사( 설정 · 품목별 ) → 출하처리( DONE · 원장 OUT_SHIPMENT )
 *            결재 = feature.approval 과 shipment.approval 이 둘 다 켜졌을 때만 ( 처리할 때의 설정으로 판단 )
 *            출하검사 = quality.shipping_inspection( 업체 기본 + 품목 ) 이 켜진 품목의 줄
 *   저장   : 대기 중에만. 줄 · 수량 · LOT 지정( 선점 ). 원장 없음. 고치면 승인 · 검사가 풀린다
 *   선점   : LOT 후보의 가용 = 잔고 − 다른 출하대기의 지정분 ( 처리 때 잔고를 다시 본다 )
 *   처리   : 지정 LOT 그대로 원장 OUT · 수주 줄 출하 + · 줄 출하 완료 · 수주 자동 완료
 *   취소   : 대기 = 상태만 / 완료 = 건 전체 역분개 · 수주 출하 − · 상태 되돌림
 */
class ShipmentService {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )

    public const TXN_TYPE  = 'OUT_SHIPMENT';
    public const NO_PREFIX = 'SH';

    private const EPS = 0.000001;

    // 단계 표시 ( 대기 중 세부 )
    public const STAGES = [
        'APPROVAL_NEED'    => '결재 요청 전',
        'APPROVAL_PENDING' => '결재 대기',
        'REJECTED'         => '반려',
        'INSPECT_WAIT'     => '검사 대기',
        'INSPECT_FAIL'     => '불합격',
        'READY'            => '출하 가능',
        'DONE'             => '출하 완료',
        'CANCELED'         => '취소',
    ];

    public function __construct(private StockService $stock, private PolicyService $policy) {}

    // ---- 판정 ----

    public function approvalRequired(): bool {
        return (bool) $this->policy->get('feature.approval') && (bool) $this->policy->get('shipment.approval');
    }

    // 바로 출하 ( 12-03 · shipment.direct ) — 결재를 쓰면 쓸 수 없다
    public function directAllowed(): bool {
        return (bool) $this->policy->get('shipment.direct') && !$this->approvalRequired();
    }

    public function inspectRequired(int $itemIdx): bool {
        return (bool) $this->policy->get('quality.shipping_inspection', ['item' => $itemIdx]);
    }

    // 지금 단계 — 대기 중이면 결재 → 검사 순서로 막힌 곳
    public function stage(Shipment $s): string {
        if ($s->status !== 'WAIT') {
            return $s->status;
        }
        if ($this->approvalRequired() && $s->approval_status !== 'APPROVED') {
            return match ($s->approval_status) { 'PENDING' => 'APPROVAL_PENDING', 'REJECTED' => 'REJECTED', default => 'APPROVAL_NEED' };
        }
        $s->loadMissing('lines');
        $need = $s->lines->filter(fn (ShipmentLine $l) => $this->inspectRequired((int) $l->item_idx));
        if ($need->contains(fn (ShipmentLine $l) => $l->inspect_status === 'FAIL')) {
            return 'INSPECT_FAIL';
        }
        if ($need->contains(fn (ShipmentLine $l) => $l->inspect_status !== 'PASS')) {
            return 'INSPECT_WAIT';
        }
        return 'READY';
    }

    // ---- LOT 후보 ( 선점 반영 ) ----

    /**
     * 품목의 출하 후보 — 잔고 > 0 · 사용 중 창고 · 입고된 LOT( 검사대기 · 불합격 제외 ) · 선입선출
     *   reserved = 다른 출하대기가 지정한 수량 / available = 잔고 − reserved ( 지금 출하는 빼고 계산 )
     *   own ( 12-15 ) = 그 수주 줄의 작업지시로 생산 입고된 LOT — 맨 위로 ( 수주 줄에서 담은 줄만 · 막지는 않는다 )
     *     예 : 원래 수주 SO 줄 = 원래 생산 LOT · 현물수정 수주 RP 줄 = 다시 만든 LOT 가 먼저 채워진다
     */
    public function candidates(int $itemIdx, ?int $exceptShipmentIdx = null, ?int $soLineIdx = null): Collection {
        $reserved = $this->reservedMap([$itemIdx], $exceptShipmentIdx);
        $own      = $soLineIdx ? array_flip($this->orderLotIdxs($soLineIdx)) : [];
        $rows     = DB::table('stock_balance as b')
            ->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')
            ->leftJoin('lot as l', 'l.lot_idx', '=', 'b.lot_idx')
            ->where('b.item_idx', $itemIdx)->where('b.qty', '>', 0)->where('w.is_use', 'Y')
            ->where(fn ($q) => $q->where('b.lot_idx', 0)->orWhereNotNull('l.in_at'))
            ->orderBy('l.in_at')->orderBy('l.lot_no')->orderBy('b.stock_balance_idx')
            ->get(['b.item_idx', 'b.lot_idx', 'b.warehouse_idx', 'b.qty', 'w.warehouse_name', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('l') . ' as lot_no'), 'l.in_at'])
            ->map(function ($r) use ($reserved, $own) {
                $res = $reserved["{$r->item_idx}:{$r->lot_idx}:{$r->warehouse_idx}"] ?? 0.0;
                return [
                    'key'            => "{$r->lot_idx}:{$r->warehouse_idx}",
                    'lot_idx'        => (int) $r->lot_idx,
                    'lot_no'         => $r->lot_no,
                    'warehouse_idx'  => (int) $r->warehouse_idx,
                    'warehouse_name' => $r->warehouse_name,
                    'in_at'          => $r->in_at ? substr($r->in_at, 0, 10) : null,
                    'qty'            => (float) $r->qty,
                    'reserved'       => $res,
                    'available'      => max(0, (float) $r->qty - $res),
                    'own'            => isset($own[(int) $r->lot_idx]) && (int) $r->lot_idx > 0,
                ];
            });
        // 이 수주 LOT 먼저 · 그 안은 선입선출 그대로 ( 정렬은 안정 )
        return $rows->sortBy(fn ($r) => $r['own'] ? 0 : 1)->values();
    }

    // 수주 줄의 작업지시로 생산 입고된 LOT ( 입고 IN_PRODUCTION 줄 · 취소 제외 )
    private function orderLotIdxs(int $soLineIdx): array {
        return DB::table('stock_txn_line as l')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->whereIn('l.work_order_idx', DB::table('work_order_source')->where('sales_order_line_idx', $soLineIdx)->select('work_order_idx'))
            ->where('t.txn_type', \MesCore\Production\Services\OpResultService::TXN_TYPE)->where('t.status', 'DONE')->where('l.line_status', '!=', 'CANCELED')
            ->where('l.lot_idx', '>', 0)->distinct()->pluck('l.lot_idx')->map(fn ($v) => (int) $v)->all();
    }

    // 다른 출하대기의 지정 수량 [ "item:lot:wh" => qty ]
    private function reservedMap(array $itemIdxs, ?int $exceptShipmentIdx): array {
        return DB::table('shipment_pick as p')
            ->join('shipment_line as sl', 'sl.shipment_line_idx', '=', 'p.shipment_line_idx')
            ->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->where('s.status', 'WAIT')->whereIn('p.item_idx', $itemIdxs)
            ->when($exceptShipmentIdx, fn ($q) => $q->where('s.shipment_idx', '!=', $exceptShipmentIdx))
            ->groupBy('p.item_idx', 'p.lot_idx', 'p.warehouse_idx')
            ->selectRaw('p.item_idx, p.lot_idx, p.warehouse_idx, SUM(p.qty) AS qty')->get()
            ->mapWithKeys(fn ($r) => ["{$r->item_idx}:{$r->lot_idx}:{$r->warehouse_idx}" => (float) $r->qty])->all();
    }

    // 수주 줄의 남은 출하 = 수량 − 출하 − 공정 중 현물 전환( 12-14 ) − 다른 출하대기의 그 줄 수량
    //   $waiting : 미리 읽어 둔 출하대기 합 ( waitingByLine() — 여러 줄이면 한 번에 읽어 넘긴다 )
    public function soRemaining(SalesOrderLine $line, ?int $exceptShipmentIdx = null, ?float $waiting = null): float {
        $waiting ??= $this->waitingByLine([$line->sales_order_line_idx], $exceptShipmentIdx)[$line->sales_order_line_idx] ?? 0.0;
        return (float) $line->qty - $line->closedQty() - $waiting;
    }

    /** 수주 줄별 출하대기( 아직 안 나간 출하 ) 수량 합 — @return array<int, float> */
    public function waitingByLine(array $lineIdxs, ?int $exceptShipmentIdx = null): array {
        if (!$lineIdxs) return [];
        return ShipmentLine::whereIn('sales_order_line_idx', $lineIdxs)
            ->whereHas('shipment', fn ($q) => $q->where('status', 'WAIT')->when($exceptShipmentIdx, fn ($w) => $w->where('shipment_idx', '!=', $exceptShipmentIdx)))
            ->groupBy('sales_order_line_idx')->selectRaw('sales_order_line_idx, SUM(qty) as n')->pluck('n', 'sales_order_line_idx')
            ->map(fn ($n) => (float) $n)->all();
    }

    // ---- 저장 ( 출하대기 ) ----

    /**
     * @param array{partner_idx:int, plan_date:string, remark:?string, lines: array<int, array{shipment_line_idx:?int, sales_order_line_idx:?int, item_idx:int, qty:string, unit_price:?string, remark:?string, picks: array<int, array{lot_idx:int, warehouse_idx:int, qty:string}>}>} $data
     * @return array{0: Shipment, 1: string[]}
     */
    public function save(array $data, ?Shipment $s): array {
        $warnings = [];
        $isNew    = $s === null;
        $saved = DB::transaction(function () use ($data, $s, &$warnings) {
            if ($s) {
                $s = Shipment::whereKey($s->shipment_idx)->lockForUpdate()->first();
                if ($s->status !== 'WAIT') {
                    throw ValidationException::withMessages(['status' => [Shipment::STATUSES[$s->status] . ' 건은 고칠 수 없습니다.']]);
                }
                if ($s->approval_status === 'PENDING') {
                    throw ValidationException::withMessages(['status' => ['결재 대기 중에는 고칠 수 없습니다. ( 반려되거나 승인된 뒤 )']]);
                }
                // 고객사를 바꾸면 다른 고객사의 수주 줄은 아래 줄 검사에서 걸러진다
            }
            $s = $s ?? new Shipment();
            $s->fill([
                'partner_idx' => $data['partner_idx'],
                'plan_date'   => $data['plan_date'],
                'remark'      => $data['remark'] ?? null,
                'manager_name'        => $data['manager_name'] ?? null,
                'site_idx'            => $data['site_idx'] ?? null,
                'ship_address'        => $data['ship_address'] ?? null,
            ]);
            if (!$s->exists) {
                $s->shipment_no = $this->nextNo(now());
            }
            // 고치면 승인을 다시 받는다
            if ($s->exists && $s->approval_status === 'APPROVED') {
                $s->approval_status = 'NONE';
                $warnings[] = '고쳤으므로 결재를 다시 받아야 합니다.';
            }
            $s->save();

            $existing = ShipmentLine::with('picks')->where('shipment_idx', $s->shipment_idx)->get()->keyBy('shipment_line_idx');
            $keep     = [];
            $errors   = [];
            $itemIdxs = collect($data['lines'])->pluck('item_idx')->unique()->values()->all();
            $reserved = $this->reservedMap($itemIdxs, $s->shipment_idx);
            $want     = [];   // 이 출하 안의 같은 LOT 합

            foreach (array_values($data['lines']) as $n => $l) {
                $line = !empty($l['shipment_line_idx']) ? $existing->get($l['shipment_line_idx']) : null;
                if (!empty($l['shipment_line_idx']) && !$line) {
                    $errors["lines.{$n}.item_idx"] = ['이 출하의 품목이 아닙니다. 새로고침하세요.'];
                    continue;
                }
                $item = Item::find($l['item_idx']);
                if (!$item) {
                    $errors["lines.{$n}.item_idx"] = ['품목을 찾을 수 없습니다.'];
                    continue;
                }
                $qty = (float) $l['qty'];

                // 수주 없이 더하는 줄 : 판매 여부가 켜진 품목만 ( 11-13 — 자재도 켜면 출하할 수 있다 · 이미 저장된 줄 · 수주 줄은 그대로 )
                if (!$line && empty($l['sales_order_line_idx']) && $item->is_sale !== 'Y') {
                    $errors["lines.{$n}.item_idx"] = ["{$item->item_code} 는 판매하지 않는 품목입니다. ( 품목관리의 판매 여부 )"];   // E_SHIP_ITEM_NOT_SALE
                    continue;
                }

                // 수주 줄 : 같은 고객사 · 확정 · 진행 줄 · 같은 품목
                $so = null;
                if (!empty($l['sales_order_line_idx'])) {
                    $so = SalesOrderLine::with('order')->find($l['sales_order_line_idx']);
                    if (!$so || !$so->order || (int) $so->order->partner_idx !== (int) $data['partner_idx']) {
                        $errors["lines.{$n}.item_idx"] = ['이 고객사의 수주 품목이 아닙니다.'];
                        continue;
                    }
                    if ($so->order->status !== 'CONFIRMED' || $so->line_status === 'CANCELED') {
                        $errors["lines.{$n}.item_idx"] = ["{$so->order->order_no} 는 확정 수주가 아니거나 취소된 품목입니다."];
                        continue;
                    }
                    if ((int) $so->item_idx !== (int) $item->item_idx) {
                        $errors["lines.{$n}.item_idx"] = ['수주 품목의 품목과 다릅니다.'];
                        continue;
                    }
                    $left = $this->soRemaining($so, $s->shipment_idx);
                    if ($qty > $left + self::EPS) {
                        $warnings[] = "{$so->order->order_no} #{$so->line_no} : 남은 수량( " . $this->num(max(0, $left)) . ' )보다 많이 출하합니다. ( 추가 납품 )';   // W_SHIP_OVER
                    }
                }

                // LOT 지정 : 합 = 출하 수량 · 각 LOT 가용 안
                $picks = array_values(array_filter($l['picks'] ?? [], fn ($p) => (float) $p['qty'] > 0));
                $sum   = array_sum(array_map(fn ($p) => (float) $p['qty'], $picks));
                if (abs($sum - $qty) > self::EPS) {
                    $errors["lines.{$n}.qty"] = ['LOT 지정 합( ' . $this->num($sum) . ' )이 출하 수량( ' . $this->num($qty) . ' )과 다릅니다.'];
                    continue;
                }
                foreach ($picks as $p) {
                    $k = "{$item->item_idx}:" . (int) $p['lot_idx'] . ':' . (int) $p['warehouse_idx'];
                    $want[$k] = ($want[$k] ?? 0) + (float) $p['qty'];
                    $bal  = $this->stock->balanceQty($item->item_idx, (int) $p['lot_idx'], (int) $p['warehouse_idx'], false);
                    $free = $bal - ($reserved[$k] ?? 0);
                    if ($want[$k] > $free + self::EPS) {
                        $errors["lines.{$n}.qty"] = ['지정한 LOT 의 가용( 잔고 ' . $this->num($bal) . ' − 다른 출하대기 ' . $this->num($reserved[$k] ?? 0) . ' )보다 많습니다.'];
                        continue 2;
                    }
                }

                // 줄 저장 — 수량 · LOT 가 바뀌면 검사를 다시
                $line = $line ?? new ShipmentLine(['shipment_idx' => $s->shipment_idx]);
                $changed = !$line->exists || abs((float) $line->qty - $qty) > self::EPS || (int) $line->item_idx !== (int) $item->item_idx
                    || $this->pickSig($line->exists ? $line->picks->map(fn ($x) => ['lot_idx' => $x->lot_idx, 'warehouse_idx' => $x->warehouse_idx, 'qty' => $x->qty])->all() : []) !== $this->pickSig($picks);
                $line->fill([
                    'line_no'              => $n + 1,
                    'sales_order_line_idx' => $so?->sales_order_line_idx,
                    'item_idx'             => $item->item_idx,
                    'qty'                  => $this->str($qty),
                    // 단가 : 화면에서 고친 값 → 수주 줄 → 품목 기준가 ( 거래명세서 금액 )
                    'unit_price'           => isset($l['unit_price']) && $l['unit_price'] !== '' ? $this->str((float) $l['unit_price']) : ($so?->unit_price ?? $item->std_sale_price),
                    'remark'               => $l['remark'] ?? null,
                ]);
                if ($changed) {
                    $line->fill(['inspect_status' => $this->inspectRequired($item->item_idx) ? 'WAIT' : 'NONE', 'inspected_by' => null, 'inspected_at' => null, 'inspect_remark' => null]);
                }
                $line->save();
                $keep[] = $line->shipment_line_idx;

                if ($changed) {
                    ShipmentPick::where('shipment_line_idx', $line->shipment_line_idx)->delete();
                    foreach ($picks as $p) {
                        ShipmentPick::create([
                            'shipment_line_idx' => $line->shipment_line_idx,
                            'item_idx'          => $item->item_idx,
                            'lot_idx'           => (int) $p['lot_idx'],
                            'warehouse_idx'     => (int) $p['warehouse_idx'],
                            'qty'               => $this->str((float) $p['qty']),
                        ]);
                    }
                }
            }

            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
            if (!$keep) {
                throw ValidationException::withMessages(['lines' => ['출하할 품목을 넣으세요.']]);
            }
            // 뺀 줄 ( 11-25 : 출하 줄 라벨을 없애 라벨 확인도 뺐다 )
            ShipmentLine::where('shipment_idx', $s->shipment_idx)->whereNotIn('shipment_line_idx', $keep)->get()->each->delete();
            return $s;
        });

        if ($isNew) {
            app(\MesCore\Support\BizNotifier::class)->shipmentCreated($saved->fresh());   // 알림 : 출하 등록( 출하대기 ) ( 11-27 )
        }
        return [$saved->fresh(), $warnings];
    }

    // ---- 결재 ( 간이 승인 — 전자결재 Phase 2 전까지 ) ----

    public function requestApproval(Shipment $s): void {
        $this->transition($s, function (Shipment $s) {
            if (!$this->approvalRequired()) {
                throw ValidationException::withMessages(['status' => ['출하 결재를 쓰지 않는 설정입니다.']]);
            }
            if (!in_array($s->approval_status, ['NONE', 'REJECTED'], true)) {
                throw ValidationException::withMessages(['status' => ['이미 결재 요청했거나 승인된 건입니다.']]);
            }
            $s->fill(['approval_status' => 'PENDING', 'approval_requested_by' => Auth::id(), 'approval_requested_at' => now(), 'approved_by' => null, 'approved_at' => null, 'reject_reason' => null]);
        });
        // 알림 : 승인할 수 있는 사람( 출하관리 삭제 권한 — 승인 · 반려 주소의 권한 )에게 ( 11-13 )
        $notes = app(\MesCore\Support\NotificationService::class);
        $notes->send('SHIP_APPROVAL_REQUEST', $notes->usersWithPage(self::PAGE, 'can_delete'), $this->noteMsg($s, '출하 결재 요청', "{$this->actorName()} 님이 결재를 요청했습니다."));
    }

    public function approve(Shipment $s): void {
        $this->transition($s, function (Shipment $s) {
            if ($s->approval_status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['결재 대기 중인 건이 아닙니다.']]);
            }
            $s->fill(['approval_status' => 'APPROVED', 'approved_by' => Auth::id(), 'approved_at' => now()]);
        });
        // 알림 : 요청한 사람에게
        app(\MesCore\Support\NotificationService::class)->send('SHIP_APPROVAL_APPROVED', [(int) $s->approval_requested_by], $this->noteMsg($s, '출하 결재 승인', "{$this->actorName()} 님이 승인했습니다."));
    }

    public function reject(Shipment $s, string $reason): void {
        $this->transition($s, function (Shipment $s) use ($reason) {
            if ($s->approval_status !== 'PENDING') {
                throw ValidationException::withMessages(['status' => ['결재 대기 중인 건이 아닙니다.']]);
            }
            $s->fill(['approval_status' => 'REJECTED', 'approved_by' => Auth::id(), 'approved_at' => now(), 'reject_reason' => $reason]);
        });
        app(\MesCore\Support\NotificationService::class)->send('SHIP_APPROVAL_REJECTED', [(int) $s->approval_requested_by], $this->noteMsg($s, '출하 결재 반려', "{$this->actorName()} 님이 반려했습니다. 사유 : {$reason}"));
    }

    // 알림 내용 ( 출하 결재 ) — 누르면 출하관리 · 검색어 = 출하번호
    private const PAGE = 'Shipment/ShipmentManage';
    private function noteMsg(Shipment $s, string $title, string $body): array {
        $partner = DB::table('partner')->where('partner_idx', $s->partner_idx)->value('partner_name');
        return [
            'title' => "{$title} · {$s->shipment_no}", 'body' => trim(($partner ? "{$partner} · " : '') . $body),
            'page' => self::PAGE, 'keyword' => $s->shipment_no, 'ref_type' => 'shipment', 'ref_idx' => (int) $s->shipment_idx,
        ];
    }
    private function actorName(): string {
        $u = Auth::user();
        return $u ? ($u->user_name ?: $u->user_id) : '';
    }

    private function transition(Shipment $s, callable $fn): void {
        DB::transaction(function () use ($s, $fn) {
            $s = Shipment::whereKey($s->shipment_idx)->lockForUpdate()->first();
            if ($s->status !== 'WAIT') {
                throw ValidationException::withMessages(['status' => ['출하대기 건이 아닙니다.']]);
            }
            $fn($s);
            $s->save();
        });
        $s->refresh();   // 넘겨받은 객체도 저장된 값으로 ( 뒤의 알림이 요청자 · 번호를 읽는다 )
    }

    // ---- 출하처리 ----

    /** @return string[] 경고 */
    public function process(Shipment $s, string $shippedAt): array {
        $at       = Carbon::parse($shippedAt);
        $warnings = array_filter([$this->stock->checkBackdate($at, 'shipped_at')]);

        DB::transaction(function () use ($s, $at) {
            $s = Shipment::with(['lines.picks.lot', 'lines.salesOrderLine.order'])->whereKey($s->shipment_idx)->lockForUpdate()->first();
            if ($s->status !== 'WAIT') {
                throw ValidationException::withMessages(['status' => [Shipment::STATUSES[$s->status] . ' 건은 출하처리할 수 없습니다.']]);
            }
            // 수주가 취소됐으면 막는다 ( 출하대기를 만든 뒤 수주 · 수주 줄이 취소될 수 있다 — 전에는 그대로 재고가 나가고 출하 수량이 늘었다 )
            $canceled = $s->lines->filter(fn ($l) => $l->salesOrderLine && ($l->salesOrderLine->line_status === 'CANCELED' || $l->salesOrderLine->order?->status === 'CANCELED'));
            if ($canceled->isNotEmpty()) {
                $nos = $canceled->map(fn ($l) => $l->salesOrderLine->order?->order_no)->filter()->unique()->implode(', ');
                throw ValidationException::withMessages(['status' => [
                    "취소된 수주( {$nos} )의 품목이 있어 출하처리할 수 없습니다. 수주를 다시 확인하거나, 이 출하대기를 취소하세요.",
                ]]);   // E_SHIP_SO_CANCELED
            }
            $stage = $this->stage($s);
            if ($stage !== 'READY') {
                throw ValidationException::withMessages(['status' => ['아직 출하할 수 없습니다. ( ' . self::STAGES[$stage] . ' )']]);   // E_SHIP_STAGE
            }

            $txn = StockTxn::create([
                'txn_no'      => $s->shipment_no,
                'txn_type'    => self::TXN_TYPE,
                'occurred_at' => $at,
                'recorded_at' => now(),
                'partner_idx' => $s->partner_idx,
                'status'      => 'DONE',
                'remark'      => "출하 {$s->shipment_no}",
            ]);

            $no = 0;
            foreach ($s->lines as $line) {
                foreach ($line->picks as $p) {
                    // 처리 때 잔고를 다시 본다 ( 그 사이 이동 · 조정 · 다른 출하 )
                    $bal = StockBalance::where(['item_idx' => $p->item_idx, 'lot_idx' => $p->lot_idx, 'warehouse_idx' => $p->warehouse_idx, 'location_idx' => 0])->lockForUpdate()->first();
                    if (!$bal || (float) $bal->qty + self::EPS < (float) $p->qty) {
                        $lot = $p->lot?->lot_no ? "{$p->lot->lot_no} " : '';
                        throw ValidationException::withMessages(['status' => ["{$lot}재고( " . $this->num((float) ($bal->qty ?? 0)) . ' )가 지정 수량( ' . $this->num((float) $p->qty) . ' )보다 적습니다. LOT 를 다시 지정하세요.']]);
                    }
                    $tl = StockTxnLine::create([
                        'stock_txn_idx'     => $txn->stock_txn_idx,
                        'line_no'           => ++$no,
                        'item_idx'          => $p->item_idx,
                        'lot_idx'           => $p->lot_idx,
                        'warehouse_idx'     => $p->warehouse_idx,
                        'qty'               => $this->str((float) $p->qty),
                        'shipment_line_idx' => $line->shipment_line_idx,
                        'line_status'       => 'DONE',
                        'pass_qty'          => $this->str((float) $p->qty),
                        'done_at'           => $at,
                    ]);
                    $this->stock->post([
                        'stock_txn_idx'      => $txn->stock_txn_idx,
                        'stock_txn_line_idx' => $tl->stock_txn_line_idx,
                        'item_idx'           => $p->item_idx,
                        'lot_idx'            => (int) $p->lot_idx,
                        'warehouse_idx'      => $p->warehouse_idx,
                        'txn_type'           => self::TXN_TYPE,
                    ], '-' . $this->str((float) $p->qty), $at);
                }
                if ($line->sales_order_line_idx) {
                    $this->bumpShipped($line->sales_order_line_idx, (float) $line->qty);
                }
            }

            $s->fill(['status' => 'DONE', 'shipped_at' => $at, 'shipped_by' => Auth::id()])->save();
            $this->refreshOrders($s);
            app(\MesCore\Shipment\Services\InvoiceService::class)->createFromShipment($s->fresh());   // 거래명세서 자동 ( 11-30 )
        });

        app(\MesCore\Support\BizNotifier::class)->shipmentDone($s->fresh());   // 알림 : 출하 처리 ( 11-27 )
        return array_values($warnings);
    }

    // ---- 날짜 수정 ( 11-25 · DateEdit ) ----

    /**
     * 출하 일시 · 출하 예정일만 고치기 ( 출하 완료 건의 [수정] ) — 수량 · LOT · 거래처 · 상태는 그대로
     *   출하 일시 : 출하처리한 건만. 이 출하의 출고 전표( OUT_SHIPMENT )의 일시 · 원장 · 줄 완료 시각도 함께 ( StockTxnDateService — 소급 · LOT 입고 시각 규칙 )
     *               거래명세서는 shipped_at 을 읽으니 따라온다
     *   취소된 건은 막는다
     * @return string[] 경고
     */
    public function editDates(Shipment $s, array $input): array {
        return DB::transaction(function () use ($s, $input) {
            $s = Shipment::with('lines')->whereKey($s->shipment_idx)->lockForUpdate()->first();
            if ($s->status === 'CANCELED') {
                throw ValidationException::withMessages(['status' => ['취소된 출하는 고칠 수 없습니다.']]);
            }
            $before   = ['shipped_at' => $s->shipped_at?->format('Y-m-d H:i'), 'plan_date' => $s->plan_date?->toDateString()];
            $warnings = [];

            if (array_key_exists('plan_date', $input)) {
                $s->plan_date = DateEdit::date($input['plan_date'], 'plan_date', '출하 예정일')->toDateString();
            }

            if (array_key_exists('shipped_at', $input)) {
                if ($s->status !== 'DONE') {
                    throw ValidationException::withMessages(['shipped_at' => ['출하처리한 건만 출하 일시를 고칠 수 있습니다.']]);
                }
                $at = DateEdit::dateTime($input['shipped_at'], 'shipped_at', '출하 일시');
                if (!$s->shipped_at || !$s->shipped_at->equalTo($at)) {
                    // 출고 전표 : 출하처리가 만든 것 ( 줄 = 출하 줄 · 완료 )
                    $txnIdxs = StockTxnLine::whereIn('shipment_line_idx', $s->lines->pluck('shipment_line_idx')->all() ?: [0])
                        ->where('line_status', 'DONE')->whereHas('txn', fn ($q) => $q->where('txn_type', self::TXN_TYPE))->distinct()->pluck('stock_txn_idx');   // 불량 폐기 전표는 빼고 ( 12-09 )
                    foreach ($txnIdxs as $txnIdx) {
                        [, $w] = app(StockTxnDateService::class)->move((int) $txnIdx, [self::TXN_TYPE], $at, 'shipped_at');
                        $warnings = array_merge($warnings, $w);
                        $before['stock_txn'][] = request()->attributes->get(DateEdit::BEFORE);   // move() 가 남긴 전표 · 원장 전 값
                    }
                    if ($txnIdxs->isEmpty()) {
                        $warnings = array_merge($warnings, array_filter([$this->stock->checkBackdate($at, 'shipped_at')]));
                    }
                    $s->shipped_at = $at;
                }
            }

            DateEdit::remember($before);
            if ($s->isDirty()) {
                $s->save();
            }
            return array_values(array_unique($warnings));
        });
    }

    // ---- 취소 ----

    // 취소 → 그 출하 줄의 라벨도 폐기( 사유 '출하 취소' ) · 폐기한 라벨 장수
    public function cancel(Shipment $s): int {
        return DB::transaction(function () use ($s) {
            $s = Shipment::with('lines')->whereKey($s->shipment_idx)->lockForUpdate()->first();
            if ($s->status === 'CANCELED') {
                throw ValidationException::withMessages(['status' => ["{$s->shipment_no} 는 이미 취소되었습니다."]]);
            }
            // 클레임이 걸린 출하는 취소 막음 ( 12-01 점검 — 취소된 출하를 가리키는 클레임이 남았다 ) · 클레임을 먼저 지운다
            $claims = \Illuminate\Support\Facades\DB::table('claim')->where('shipment_idx', $s->shipment_idx)->pluck('claim_no');
            if ($claims->isNotEmpty()) {
                throw ValidationException::withMessages(['status' => ["{$s->shipment_no} 에 클레임( {$claims->implode(', ')} )이 있어 취소할 수 없습니다. 클레임관리에서 먼저 지우세요."]]);
            }
            $wasDone = $s->status === 'DONE';   // 알림 ( 11-27 )
            if ($s->status === 'DONE') {
                // 건 전체 역분개 — 원장 · 수주 출하 수량 ( 출고 전표만 — 12-09 전에는 출하검사 불량 폐기 SCRAP_INSP 까지 되돌려 폐기한 불량이 재고로 살아났다 )
                $txnLines = StockTxnLine::whereIn('shipment_line_idx', $s->lines->pluck('shipment_line_idx'))->where('line_status', 'DONE')
                    ->whereHas('txn', fn ($q) => $q->where('txn_type', self::TXN_TYPE))->lockForUpdate()->get();
                foreach ($txnLines as $tl) {
                    StockLedger::where('stock_txn_line_idx', $tl->stock_txn_line_idx)->whereNull('reverses_idx')->whereNull('reversed_by_idx')->get()
                        ->each(fn (StockLedger $l) => $this->stock->reverse($l, now()));
                    $tl->fill(['line_status' => 'CANCELED'])->save();
                }
                $txnLines->pluck('stock_txn_idx')->unique()->each(fn ($i) => StockTxn::whereKey($i)->first()?->fill(['status' => 'CANCELED'])->save());
                foreach ($s->lines as $line) {
                    if ($line->sales_order_line_idx) {
                        $this->bumpShipped($line->sales_order_line_idx, -(float) $line->qty);
                    }
                }
            }
            $s->fill(['status' => 'CANCELED', 'canceled_by' => Auth::id(), 'canceled_at' => now()])->save();
            $this->refreshOrders($s);
            app(\MesCore\Shipment\Services\InvoiceService::class)->cancelForShipment((int) $s->shipment_idx);   // 그 거래명세서도 취소 ( 11-30 )
            app(\MesCore\Support\BizNotifier::class)->shipmentCanceled($s, $wasDone);   // 알림 : 출하 취소 ( 트랜잭션 뒤 · 11-27 )

            return 0;   // 폐기한 라벨 장수 — 출하 줄 라벨을 없애 늘 0 ( 11-25 · 현품표는 LOT 라벨이라 출하 취소와 상관없다 )
        });
    }

    // ---- 내부 ----

    // 수주 줄 출하 수량 ± · 줄 상태( 출하 + 현물 전환 ≥ 수량 → 완료 / 아니면 진행 · 12-14 )
    private function bumpShipped(int $soLineIdx, float $delta): void {
        $so = SalesOrderLine::whereKey($soLineIdx)->lockForUpdate()->first();
        if (!$so) {
            return;
        }
        $so->shipped_qty = $this->str(max(0, (float) $so->shipped_qty + $delta));
        $so->refreshShipStatus();
        $so->save();
    }

    // 수주 자동 완료 : 취소 안 된 줄이 모두 출하 완료면 CLOSED, 아니게 되면 다시 CONFIRMED
    private function refreshOrders(Shipment $s): void {
        $orderIdxs = SalesOrderLine::whereIn('sales_order_line_idx', $s->lines->pluck('sales_order_line_idx')->filter())->pluck('sales_order_idx')->unique();
        foreach ($orderIdxs as $oi) {
            $this->refreshOrderStatus((int) $oi);
        }
    }

    // 수주 하나의 완료 / 확정 — 공정 중 현물 전환( RepairStockService · 12-14 )도 부른다
    public function refreshOrderStatus(int $orderIdx): void {
        $o = SalesOrder::with('lines')->whereKey($orderIdx)->lockForUpdate()->first();
        if (!$o || !in_array($o->status, ['CONFIRMED', 'CLOSED'], true)) {
            return;
        }
        $live = $o->lines->where('line_status', '!=', 'CANCELED');
        $done = $live->count() > 0 && $live->every(fn ($l) => $l->line_status === 'DONE');
        $next = $done ? 'CLOSED' : 'CONFIRMED';
        if ($o->status !== $next) {
            $o->status = $next;
            $o->save();
        }
    }

    private function pickSig(array $picks): string {
        return collect($picks)->map(fn ($p) => (int) $p['lot_idx'] . ':' . (int) $p['warehouse_idx'] . ':' . $this->str((float) $p['qty']))->sort()->implode('|');
    }

    // 출하번호 SH-YYMMDD-NNN ( 등록일 기준 )
    private function nextNo(Carbon $date): string {
        return \MesCore\Support\DocNumber::next(self::NO_PREFIX . '-' . $date->format('ymd') . '-', 'shipment', 'shipment_no');
    }
}
