<?php

namespace MesCore\Purchase\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\LotRule;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\Warehouse;
use MesCore\Purchase\Models\PurchaseOrder;
use MesCore\Purchase\Models\PurchaseOrderLine;
use MesCore\Label\Services\LabelService;
use MesCore\Quality\Models\Inspection;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockLedger;
use MesCore\Stock\Models\StockTxn;
use MesCore\Stock\Models\StockTxnLine;
use MesCore\Stock\Services\LotService;
use MesCore\Stock\Services\StockService;

/**
 * 구매 입고 ( PUR-03 ) — docs/screens/40-구매자재.md §10 · §11
 *
 *   등록 : 줄마다 LOT 발급 → 입고검사 정책( 품목 · 구매처 )으로 갈림
 *          검사 안 함 → 바로 입고완료( 원장 + ) / 검사함 → 검사대기( 재고 없음 )
 *   입고완료( confirm ) : 재고에 잡을 수량( 무검사 = 수량, 검사 = 합격 )만 원장 + · 발주 줄 입고 수량 +
 *   되돌리기( unconfirm ) : 역분개 · 발주 입고 수량 − . 그 LOT 이 이미 출고 · 이동됐으면 막음 ( §16-4 )
 *   수정은 없다 — 취소 후 다시 입고 ( 원장이 추가만이므로 )
 *   줄 취소 : 그 LOT 에 발행된 라벨도 폐기( 사유 '입고 취소' ) — 붙어 있는 라벨을 찍으면 폐기 알림
 *   다른 품목 입고 ( 12-02 · 잘못 들어온 자재 ) : 발주 줄( A )에 딸린 입고 줄의 품목이 B — 등록 때 A 10 을 A 8 + B 2 로 나눠 받는다
 *     B 는 B 품목 그대로( LOT · 검사 · 재고 ) · 발주 줄 받은 수량( received_qty )은 A 만 센다 ( A 재고 · 수주 자재 계산이 틀어지지 않게 )
 *     발주 줄 완료 = A 받음 + 불합격 + 다른 품목 합격 ≥ 발주 수량 · 남은 수량에서도 뺀다 — isOtherItem() · otherItemQty()
 */
class ReceiptService {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )

    public const TXN_TYPE  = 'IN_PURCHASE';
    public const NO_PREFIX = 'RC';

    public function __construct(
        private StockService $stock,
        private LotService $lots,
        private PolicyService $policy,
        private LabelService $labels,
    ) {}

    // 입고검사를 하는가 ( NONE 안 함 · FULL 함 ) — 거래처에 값이 있으면 거래처 → 없으면 품목 → 없으면 시스템 설정( 입고검사 사용 = 검사함 ) · 11-13
    //   입고검사 사용이 꺼져 있으면 늘 안 한다
    public function inspectionMode(int $itemIdx, int $partnerIdx): string {
        if (!$this->policy->isEnabled('quality.incoming_use') || Item::whereKey($itemIdx)->value('item_type') === Item::TYPE_TOOL) {   // 공구는 검사 없음 ( 12-01 )
            return 'NONE';
        }
        return (string) ($this->policy->get('quality.incoming_inspection', ['item' => $itemIdx, 'partner' => $partnerIdx]) ?? 'NONE');
    }

    /**
     * @param array $data 검증된 요청 { partner_idx, occurred_at, lot_rule_idx?, with_partner?, remark?, lines[] }
     * @return array{0: StockTxn, 1: string[]}
     */
    public function create(array $data): array {
        $errors   = [];
        $warnings = [];

        $partner = Partner::find($data['partner_idx']);
        if (!$partner || $partner->is_supplier !== 'Y' || $partner->is_use !== 'Y') {
            $errors['partner_idx'] = ['구매처로 쓸 수 있는 사용 중 거래처가 아닙니다.'];
        }

        $occurredAt = Carbon::parse($data['occurred_at']);
        if ($w = $this->stock->checkBackdate($occurredAt)) {
            $warnings[] = $w;
        }

        $lines      = array_values($data['lines']);
        $items      = Item::whereIn('item_idx', array_column($lines, 'item_idx'))->get()->keyBy('item_idx');
        // 공구( 12-01 )는 LOT 을 매기지 않는다 — 공구만 받는 입고는 LOT 규칙 · 공급처 LOT 이 없어도 된다
        $allTool    = $items->isNotEmpty() && collect($lines)->every(fn ($r) => $items->get($r['item_idx'])?->item_type === Item::TYPE_TOOL);

        // LOT 규칙 ( INTERNAL 일 때만 ) · 거래처 넣기
        [$rule, $withPartner] = $allTool ? [null, false] : $this->resolveRule($data, $errors);
        $external = $this->lots->enabled() && $this->lots->materialSource() === 'EXTERNAL';

        $warehouses = Warehouse::whereIn('warehouse_idx', array_column($lines, 'warehouse_idx'))->get()->keyBy('warehouse_idx');
        $poLineIdxs = array_filter(array_column($lines, 'purchase_order_line_idx'));
        $poLines    = PurchaseOrderLine::with('order')->whereIn('purchase_order_line_idx', $poLineIdxs)->get()->keyBy('purchase_order_line_idx');
        $taken      = [];   // 같은 발주 줄을 이번 입고에서 여러 줄로 받을 때 남은 수량 계산용

        foreach ($lines as $i => $row) {
            $item = $items->get($row['item_idx']);
            if (!$item || $item->is_use !== 'Y') {
                $errors["lines.{$i}.item_idx"] = ['입고할 수 있는 품목이 아닙니다. ( 사용 중 품목 )'];
                continue;
            }
            $wh = $warehouses->get($row['warehouse_idx']);
            if (!$wh || $wh->is_use !== 'Y') {
                $errors["lines.{$i}.warehouse_idx"] = ['사용 중 창고를 고르세요.'];
            }
            if ($external && $item->item_type !== Item::TYPE_TOOL && blank($row['external_lot_no'] ?? null)) {
                $errors["lines.{$i}.external_lot_no"] = ['공급처 LOT 번호를 넣으세요. ( 공급처 LOT 을 그대로 쓰는 설정 )'];
            }

            $label = $item->item_code;
            if (!empty($row['purchase_order_line_idx'])) {
                $pol = $poLines->get($row['purchase_order_line_idx']);
                if (!$pol || !$pol->order) {
                    $errors["lines.{$i}.purchase_order_line_idx"] = ['발주 품목을 찾을 수 없습니다. 다시 불러오세요.'];
                    continue;
                }
                if ((int) $pol->order->partner_idx !== (int) $data['partner_idx']) {
                    $errors["lines.{$i}.purchase_order_line_idx"] = ['다른 구매처의 발주입니다.'];
                } elseif ($pol->order->status !== 'CONFIRMED') {
                    $errors["lines.{$i}.purchase_order_line_idx"] = ['확정 상태의 발주만 입고할 수 있습니다. ( ' . PurchaseOrder::STATUSES[$pol->order->status] . ' )'];
                } elseif ((int) $pol->item_idx !== (int) $row['item_idx'] && !$this->canReceiveAsOther($item)) {
                    // 다른 품목 입고 ( 12-02 ) — 수동 입고와 같은 품목만 ( 자재 · 구매품 제품 )
                    $errors["lines.{$i}.item_idx"] = ['다른 품목으로 받을 수 있는 품목이 아닙니다. ( 자재 · 구매품 제품 )'];
                } elseif ($pol->line_status === 'CANCELED') {
                    $errors["lines.{$i}.purchase_order_line_idx"] = ['취소된 발주 품목입니다.'];
                } else {
                    $idx    = $pol->purchase_order_line_idx;
                    $remain = $this->remainingQty($pol) - ($taken[$idx] ?? 0);
                    $taken[$idx] = ($taken[$idx] ?? 0) + (float) $row['qty'];
                    if ((float) $row['qty'] > $remain) {
                        $warnings[] = "{$label} : 발주 남은 수량( " . $this->num(max(0, $remain)) . ' )보다 많이 입고합니다.';   // 과입고 — 허용
                    }
                }
            } elseif ($item->item_type === 'PRODUCT' && $item->procure_type !== 'BUY') {
                // 수동 입고 : 자재 전부 + 구매품으로 지정한 제품 ( 11-13 · 품목관리의 조달 구분 )
                $errors["lines.{$i}.item_idx"] = ['구매품으로 지정되지 않은 제품은 수동 입고할 수 없습니다. ( 품목관리에서 조달 구분을 구매로 )'];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $txn = DB::transaction(function () use ($data, $partner, $occurredAt, $rule, $withPartner, $lines, $items) {
            $txn = StockTxn::create([
                'txn_no'      => $this->nextNo($occurredAt),
                'txn_type'    => self::TXN_TYPE,
                'occurred_at' => $occurredAt,
                'recorded_at' => now(),
                'partner_idx' => $partner->partner_idx,
                'status'      => 'WAIT',
                'remark'      => $data['remark'] ?? null,
            ]);

            foreach ($lines as $n => $row) {
                $item   = $items->get($row['item_idx']);
                $isTool = $item->item_type === Item::TYPE_TOOL;   // 공구 ( 11-30 ) : 수량으로만 — LOT 없음 · 수입검사 없음
                $lot  = $isTool ? null : $this->lots->issueMaterialLot($item, $rule, [
                    'partner_idx'     => $partner->partner_idx,
                    'partner_code'    => $partner->partner_code,
                    'with_partner'    => $withPartner,
                    'external_lot_no' => $row['external_lot_no'] ?? null,
                    'heat_no'         => $row['heat_no'] ?? null,
                    'spec_value'      => blank($row['spec_value'] ?? null) ? null : (string) $row['spec_value'],
                    'date'            => $occurredAt->toDateString(),
                ]);
                $mode = $isTool ? 'NONE' : $this->inspectionMode($item->item_idx, $partner->partner_idx);

                $line = StockTxnLine::create([
                    'stock_txn_idx'           => $txn->stock_txn_idx,
                    'line_no'                 => $n + 1,
                    'item_idx'                => $item->item_idx,
                    'lot_idx'                 => $lot?->lot_idx ?? 0,
                    'warehouse_idx'           => $row['warehouse_idx'],
                    'qty'                     => (string) $row['qty'],
                    'purchase_order_line_idx' => $row['purchase_order_line_idx'] ?? null,
                    'insp_mode'               => $mode,
                    'line_status'             => 'WAIT',
                    'remark'                  => $row['remark'] ?? null,
                ]);

                // 무검사 → 바로 입고완료
                if ($mode === 'NONE') {
                    $this->confirm($line, (string) $row['qty'], '0', $occurredAt);
                }
            }

            $txn->refreshStatus();
            return $txn;
        });

        app(\MesCore\Support\BizNotifier::class)->receiptCreated($txn);   // 알림 : 자재 입고 ( 11-27 )
        return [$txn->fresh(['lines']), array_values(array_unique($warnings))];
    }

    /**
     * 입고완료 — 재고에 잡을 수량( pass )만 원장 + · 발주 입고 수량 + ( 트랜잭션 안에서 )
     *   $at : 재고에 잡힌 시각 ( 무검사 = 입고 시각, 검사 = 검사 시각 )
     */
    public function confirm(StockTxnLine $line, string $pass, string $fail, Carbon $at): void {
        $txn = $line->txn;

        if ((float) $pass > 0) {
            $this->stock->post([
                'stock_txn_idx'      => $line->stock_txn_idx,
                'stock_txn_line_idx' => $line->stock_txn_line_idx,
                'item_idx'           => $line->item_idx,
                'lot_idx'            => $line->lot_idx,
                'warehouse_idx'      => $line->warehouse_idx,
                'txn_type'           => $txn->txn_type,
            ], $pass, $at);

            // 선입선출 기준 = 물건이 들어온 시각 ( 처음 재고에 잡힐 때 한 번 )
            if ($line->lot_idx) {
                Lot::whereKey($line->lot_idx)->whereNull('in_at')->update(['in_at' => $txn->occurred_at]);
            }
        }

        $line->fill([
            'line_status' => 'DONE',
            'pass_qty'    => $pass,
            'fail_qty'    => $fail,
            'done_at'     => $at,
        ])->save();

        $this->addReceived($line, $pass);
    }

    /**
     * 입고완료 되돌리기 — 역분개 · 발주 입고 수량 − ( 트랜잭션 안에서 )
     *   그 LOT 이 이미 출고 · 이동돼 현재고가 모자라면 막는다 ( §16-4 )
     */
    public function unconfirm(StockTxnLine $line): void {
        $pass = (float) $line->pass_qty;
        if ($pass > 0) {
            $have = $this->stock->balanceQty($line->item_idx, $line->lot_idx, $line->warehouse_idx);
            if ($have < $pass) {
                throw ValidationException::withMessages(['line' => [
                    "이 LOT 은 이미 출고 · 이동돼 되돌릴 수 없습니다. ( 입고 {$this->num($pass)} · 현재고 {$this->num($have)} )",
                ]]);
            }
            StockLedger::where('stock_txn_line_idx', $line->stock_txn_line_idx)
                ->whereNull('reverses_idx')->whereNull('reversed_by_idx')
                ->get()
                ->each(fn (StockLedger $l) => $this->stock->reverse($l, now()));
        }

        $this->addReceived($line, '-' . (string) $line->pass_qty, exceptLine: true);   // 이 줄의 불합격도 빠진다
    }

    // 줄 취소 — 검사대기는 그냥, 입고완료는 되돌린 뒤. LOT 은 남는다( 번호 재사용 없음 )
    //   그 LOT 의 라벨은 폐기 ( 검사대기 줄도 라벨을 뽑았을 수 있다 ) → 폐기한 라벨 장수
    public function cancelLine(StockTxnLine $line): int {
        // 줄을 잠근 뒤 다시 읽어 판단 ( 입고검사도 같은 줄을 잠근다 — 전에는 취소하는 순간 검사가 완료되면 낡은 '검사대기' 로 보고 덮어써
        //   원장 + · 발주 입고 수량은 남은 채 줄만 취소가 됐다 ) — 부르는 쪽이 트랜잭션을 연다 ( ReceiptController::cancel )
        $line = StockTxnLine::whereKey($line->stock_txn_line_idx)->lockForUpdate()->first();
        if (!$line || $line->line_status === 'CANCELED') {
            throw ValidationException::withMessages(['line' => ['이미 취소된 품목입니다.']]);
        }

        if ($line->line_status === 'DONE') {
            $this->unconfirm($line);
            $ids = Inspection::where('ref_type', 'stock_txn_line')->where('ref_idx', $line->stock_txn_line_idx)
                ->where('is_canceled', 'N')->pluck('inspection_idx');
            if ($ids->isNotEmpty()) {
                Inspection::whereIn('inspection_idx', $ids)->update(['is_canceled' => 'Y']);
                // 그 검사의 불량도 취소 표시 ( 검사취소와 같게 — 전에는 취소한 입고의 불량이 불량이력에 계속 잡혔다 )
                DB::table('defect')->whereIn('inspection_idx', $ids)->update(['is_canceled' => 'Y']);
            }
        }

        $line->fill(['line_status' => 'CANCELED'])->save();
        $line->txn->refreshStatus();

        return $line->lot_idx ? $this->labels->scrapLot($line->lot_idx, '입고 취소') : 0;
    }

    /**
     * 입고일시 수정 ( 11-25 · 날짜만 ) — 전표 일시 · 원장 · 줄 완료 시각( 무검사 ) + 이 입고가 만든 LOT 의 입고일( in_at )
     *   LOT in_at 은 confirm() 이 전표 일시로 한 번 넣는다 → 이 입고의 LOT( PURCHASE ) 중 옛 일시와 같은 것만 옮긴다
     *   검사 완료 시각( 원장 · done_at · 검사 기록 )은 그대로 — 그보다 늦출 수는 없다 ( StockTxnDateService )
     * @return array{0: StockTxn, 1: string[]}
     */
    public function editDate(int $txnIdx, Carbon $at): array {
        $lotsOf = fn (StockTxn $t) => DB::table('stock_txn_line as l')->join('lot', 'lot.lot_idx', '=', 'l.lot_idx')
            ->where('l.stock_txn_idx', $t->stock_txn_idx)->where('lot.source', 'PURCHASE')->pluck('l.lot_idx')->all();

        return DB::transaction(fn () => app(\MesCore\Stock\Services\StockTxnDateService::class)->move(
            $txnIdx, [self::TXN_TYPE], $at, 'occurred_at', $lotsOf,
            function (Carbon $old, Carbon $new, StockTxn $t) use ($lotsOf) {
                $ids = Lot::whereIn('lot_idx', $lotsOf($t) ?: [0])->where('in_at', $old->format('Y-m-d H:i:s'))->lockForUpdate()->pluck('lot_idx');
                if ($ids->isNotEmpty()) {
                    Lot::whereIn('lot_idx', $ids)->update(['in_at' => $new, 'update_account_idx' => \Illuminate\Support\Facades\Auth::id()]);
                }
                return ['lot_in_at' => $ids->count()];
            },
        ));
    }

    // 발주 줄의 남은 수량 = 발주 수량 − 입고된 수량 − 불합격( 다시 안 받음 · 11-11 ) − 다른 입고에서 검사대기 중인 수량
    //   $waiting : 미리 읽어 둔 검사대기 합 ( waitingByLine() — 여러 줄이면 한 번에 읽어 넘긴다 )
    //   다른 품목으로 받은 합격분도 뺀다 ( 12-02 — received_qty 는 발주 품목만 센다 )
    public function remainingQty(PurchaseOrderLine $pol, ?float $waiting = null): float {
        $waiting ??= $this->waitingByLine([$pol->purchase_order_line_idx])[$pol->purchase_order_line_idx] ?? 0.0;
        return (float) $pol->qty - (float) $pol->received_qty - $this->failedQty($pol->purchase_order_line_idx) - $this->otherItemQty($pol) - $waiting;
    }

    // 다른 품목 입고 줄인가 ( 12-02 ) — 발주 줄에 딸렸는데 품목이 다르다
    public function isOtherItem(StockTxnLine $line, ?PurchaseOrderLine $pol = null): bool {
        if (!$line->purchase_order_line_idx) return false;
        $pol ??= $line->purchaseOrderLine;
        return $pol && (int) $pol->item_idx !== (int) $line->item_idx;
    }

    // 발주 줄에 다른 품목으로 받은 합격 수량 ( 입고완료 줄 ) — 줄 완료 · 남은 수량 계산용
    public function otherItemQty(PurchaseOrderLine $pol, ?int $exceptLineIdx = null): float {
        return (float) StockTxnLine::where('purchase_order_line_idx', $pol->purchase_order_line_idx)->where('line_status', 'DONE')
            ->where('item_idx', '!=', $pol->item_idx)
            ->when($exceptLineIdx, fn ($q) => $q->where('stock_txn_line_idx', '!=', $exceptLineIdx))
            ->sum('pass_qty');
    }

    /** 발주 줄별 다른 품목 합격 수량 ( 여러 줄 한 번에 ) — @return array<int, float> */
    public function otherItemByLine(array $lineIdxs): array {
        if (!$lineIdxs) return [];
        return DB::table('stock_txn_line as sl')->join('purchase_order_line as pol', 'pol.purchase_order_line_idx', '=', 'sl.purchase_order_line_idx')
            ->whereIn('sl.purchase_order_line_idx', $lineIdxs)->where('sl.line_status', 'DONE')->whereColumn('sl.item_idx', '!=', 'pol.item_idx')
            ->groupBy('sl.purchase_order_line_idx')->selectRaw('sl.purchase_order_line_idx, SUM(sl.pass_qty) as n')->pluck('n', 'purchase_order_line_idx')
            ->map(fn ($n) => (float) $n)->all();
    }

    // 다른 품목으로 받을 수 있는가 = 수동 입고와 같은 기준 ( 자재 · 공구 전부 + 구매품으로 지정한 제품 )
    private function canReceiveAsOther(Item $item): bool {
        return $item->item_type !== 'PRODUCT' || $item->procure_type === 'BUY';
    }

    // 발주 줄의 수입검사 불합격 합 ( 검사완료된 입고 줄 — 취소 · 검사대기 제외 )
    public function failedQty(int $polIdx, ?int $exceptLineIdx = null): float {
        return (float) StockTxnLine::where('purchase_order_line_idx', $polIdx)->where('line_status', 'DONE')
            ->when($exceptLineIdx, fn ($q) => $q->where('stock_txn_line_idx', '!=', $exceptLineIdx))
            ->sum('fail_qty');
    }

    // 발주 줄 상태를 지금 기준으로 다시 판단 ( 한 번에 맞출 때 · 기준이 바뀐 뒤 )
    public function refreshPoLineStatus(int $polIdx): void {
        $pol = PurchaseOrderLine::whereKey($polIdx)->lockForUpdate()->first();
        if ($pol) {
            $this->refreshPoLine($pol);
        }
    }

    /** 발주 줄별 검사대기 입고 수량 합 — @return array<int, float> */
    public function waitingByLine(array $lineIdxs): array {
        if (!$lineIdxs) return [];
        return StockTxnLine::whereIn('purchase_order_line_idx', $lineIdxs)->where('line_status', 'WAIT')
            ->groupBy('purchase_order_line_idx')->selectRaw('purchase_order_line_idx, SUM(qty) as n')->pluck('n', 'purchase_order_line_idx')
            ->map(fn ($n) => (float) $n)->all();
    }

    // RC-YYMMDD-NNN ( 입고일 기준 날짜별 순번 )
    public function nextNo(Carbon $date): string {
        return $this->stock->nextTxnNo(self::NO_PREFIX, $date);
    }

    // ---- 내부 ----

    private function resolveRule(array $data, array &$errors): array {
        if (!$this->lots->enabled() || $this->lots->materialSource() === 'EXTERNAL') {
            return [null, false];
        }
        $rules = $this->lots->materialRules();
        $rule  = !empty($data['lot_rule_idx']) ? $rules->firstWhere('lot_rule_idx', (int) $data['lot_rule_idx']) : $rules->first();
        if (!$rule) {
            $errors['lot_rule_idx'] = [$rules->isEmpty()
                ? 'LOT규칙관리에서 자재 기준 LOT 규칙을 등록하세요.'
                : '사용 중인 자재 기준 LOT 규칙을 고르세요.'];
            return [null, false];
        }
        $mode = $this->lots->partnerMode($rule);
        return [$rule, $mode === 'ALWAYS' || ($mode === 'ASK' && !empty($data['with_partner']))];
    }

    // 발주 줄 입고 수량 ± ( 합격분 ) → 줄 완료 · 발주 머리 다시 판단
    //   $exceptLine : 그 입고 줄의 불합격은 세지 않는다 ( 되돌리는 중 — 아직 DONE 이지만 곧 WAIT · CANCELED )
    private function addReceived(StockTxnLine $line, string $delta, bool $exceptLine = false): void {
        if (!$line->purchase_order_line_idx) {
            return;
        }
        $pol = PurchaseOrderLine::whereKey($line->purchase_order_line_idx)->lockForUpdate()->first();
        if (!$pol) {
            return;
        }
        // 다른 품목 줄( 12-02 )은 받은 수량에 넣지 않는다 — 줄 완료 판단에서만 센다( refreshPoLine )
        if ((float) $delta != 0 && !$this->isOtherItem($line, $pol)) {
            $pol->received_qty = (string) ((float) $pol->received_qty + (float) $delta);
        }
        $this->refreshPoLine($pol, $exceptLine ? (int) $line->stock_txn_line_idx : null);

        // 구매요청 ( 11-30 · 공구 요청 ) : 발주 품목이 입고 완료되면 「입고 완료」 · 취소로 다시 남으면 「발주 완료」
        $reqs = app(PurchaseRequestService::class);
        $reqs->refresh($reqs->requestIdxsOfPoLines([$pol->purchase_order_line_idx]));
    }

    // 발주 줄 완료 = 받음( 합격 ) + 수입검사 불합격 ≥ 발주 수량 — 불합격분은 다시 받지 않는다( 끝난 발주 · 필요하면 새로 발주 — 11-11 사용자 결정 )
    //   received_qty 는 합격분 그대로 ( 재고 · 수주 자재 발주됨과 맞춘다 ) · 발주 머리 : 모든 줄 완료 → 완료 · 다시 남으면 확정
    private function refreshPoLine(PurchaseOrderLine $pol, ?int $exceptLineIdx = null): void {
        if ($pol->line_status !== 'CANCELED') {
            $done = (float) $pol->received_qty + $this->failedQty($pol->purchase_order_line_idx, $exceptLineIdx)
                + $this->otherItemQty($pol, $exceptLineIdx) >= (float) $pol->qty - 0.000001;   // 다른 품목 합격분도 ( 12-02 )
            $pol->line_status = $done ? 'DONE' : 'OPEN';
        }
        $pol->save();

        $order = PurchaseOrder::with('lines')->find($pol->purchase_order_idx);
        $open  = $order->lines->contains(fn ($l) => $l->line_status === 'OPEN');
        if (!$open && $order->status === 'CONFIRMED') {
            $order->status = 'CLOSED';   // 모든 줄 입고 완료 → 발주 완료
            $order->save();
        } elseif ($open && $order->status === 'CLOSED') {
            $order->status = 'CONFIRMED';   // 입고 취소로 다시 남은 수량이 생김
            $order->save();
        }
    }
}
