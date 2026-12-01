<?php

namespace MesCore\Purchase\Services;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Auth\Models\User;
use MesCore\Config\Models\Item;
use MesCore\Purchase\Models\PurchaseRequest;
use MesCore\Purchase\Models\PurchaseRequestLine;

/**
 * 구매요청 ( 11-30 · 공구 관리 → 구매관리 「공구 요청」 탭 ) — 등록 · 취소 · 반려 · 완료 처리 · 상태 다시 계산 · 목록 행
 *   요청 1건 = 품목 여러 개 · 발주 품목과는 purchase_order_line_request 로 잇는다 ( 몫 수량 )
 *   상태 ( refresh ) — 반려 · 취소 · 완료 처리는 그대로 두고 나머지는 발주 · 입고로 다시 계산
 *     발주한 수량 = 연결된 발주 품목 중 취소가 아닌 것( 품목 · 발주 머리 )의 몫 합
 *     하나도 없음 → 요청 / 모자란 품목이 있음 → 일부 발주 / 다 발주 → 발주 완료 / 그 발주 품목이 모두 입고 완료 → 입고 완료
 *   취소 : 요청자( 또는 관리자 ) · 발주가 없을 때만 / 반려 : 구매 담당 · 발주가 없을 때만 / 완료 처리 : 일부 발주의 나머지를 닫음
 */
class PurchaseRequestService {
    use \MesCore\Support\FormatsQty;

    public const NO_PREFIX = 'PR-';
    private const EPS = 0.000001;

    /**
     * @param array{need_date:?string, reason:?string, lines: array<array{item_idx:int, qty:numeric, remark:?string}>} $d
     */
    public function create(array $d, string $type = 'TOOL'): PurchaseRequest {
        $items  = Item::whereIn('item_idx', array_column($d['lines'], 'item_idx'))->get()->keyBy('item_idx');
        $errors = [];
        $seen   = [];
        foreach (array_values($d['lines']) as $i => $l) {
            $it = $items->get($l['item_idx']);
            if (!$it || $it->is_use !== 'Y' || ($type === 'TOOL' && $it->item_type !== Item::TYPE_TOOL)) {
                $errors["lines.{$i}.item_idx"] = [$type === 'TOOL' ? '사용 중 공구를 고르세요.' : '사용 중 품목을 고르세요.'];
            } elseif (isset($seen[$it->item_idx])) {
                $errors["lines.{$i}.item_idx"] = ["같은 공구가 {$seen[$it->item_idx]}번째에 있습니다. 하나로 합치세요."];
            } else {
                $seen[$it->item_idx] = $i + 1;
            }
        }
        if ($errors) throw ValidationException::withMessages($errors);

        return DB::transaction(function () use ($d, $type) {
            $today = now()->toDateString();
            $req = PurchaseRequest::create([
                'request_no'          => \MesCore\Support\DocNumber::next(self::NO_PREFIX . now()->format('ymd') . '-', 'purchase_request', 'request_no'),
                'request_type'        => $type,
                'request_date'        => $today,
                'need_date'           => $d['need_date'] ?? null,
                'reason'              => $d['reason'] ?? null,
                'status'              => 'REQUESTED',
                'request_account_idx' => Auth::id() ?? 0,
            ]);
            foreach (array_values($d['lines']) as $n => $l) {
                PurchaseRequestLine::create([
                    'purchase_request_idx' => $req->purchase_request_idx, 'line_no' => $n + 1, 'item_idx' => $l['item_idx'],
                    'qty' => $this->str((float) $l['qty']), 'remark' => $l['remark'] ?? null,
                ]);
            }
            return $req;
        });
    }

    // 요청자 취소 — 발주가 하나도 없을 때만 ( 본인 · 관리자 )
    public function cancel(array $ids): array {
        return $this->handle($ids, function (PurchaseRequest $r) {
            if ($r->status !== 'REQUESTED') {
                throw ValidationException::withMessages(['status' => ["{$r->request_no} : " . PurchaseRequest::STATUSES[$r->status] . ' 상태는 취소할 수 없습니다. ( 발주 전 요청만 )']]);
            }
            $me = Auth::user();
            if ((int) $r->request_account_idx !== (int) Auth::id() && (int) ($me?->user_level ?? 99) > 1) {
                throw ValidationException::withMessages(['status' => ["{$r->request_no} : 요청한 사람만 취소할 수 있습니다."]]);
            }
            $r->fill(['status' => 'CANCELED', 'handled_account_idx' => Auth::id(), 'handled_at' => now()])->save();
        });
    }

    // 반려 — 발주가 하나도 없을 때만
    public function reject(array $ids, string $reason): array {
        return $this->handle($ids, function (PurchaseRequest $r) use ($reason) {
            if ($r->status !== 'REQUESTED') {
                throw ValidationException::withMessages(['status' => ["{$r->request_no} : " . PurchaseRequest::STATUSES[$r->status] . ' 상태는 반려할 수 없습니다. ( 발주 전 요청만 )']]);
            }
            $r->fill(['status' => 'REJECTED', 'reject_reason' => $reason, 'handled_account_idx' => Auth::id(), 'handled_at' => now()])->save();
            app(\MesCore\Support\BizNotifier::class)->purchaseRequestRejected($r);   // 요청자에게 ( 커밋 뒤 )
        });
    }

    // 완료 처리 — 일부 발주의 나머지를 닫는다 ( 더 발주하지 않음 )
    public function close(array $ids): array {
        return $this->handle($ids, function (PurchaseRequest $r) {
            if ($r->status !== 'PARTIAL') {
                throw ValidationException::withMessages(['status' => ["{$r->request_no} : 일부 발주 상태만 완료 처리할 수 있습니다."]]);
            }
            $r->fill(['status' => 'CLOSED', 'handled_account_idx' => Auth::id(), 'handled_at' => now()])->save();
        });
    }

    private function handle(array $ids, callable $fn): array {
        return DB::transaction(function () use ($ids, $fn) {
            $rows = PurchaseRequest::whereIn('purchase_request_idx', $ids)->lockForUpdate()->get();
            if ($rows->isEmpty()) abort(404, '구매요청을 찾을 수 없습니다.');
            $rows->each($fn);
            return $rows->pluck('request_no')->all();
        });
    }

    // ---- 상태 다시 계산 ----

    /** 요청 품목별 발주한 수량 ( 취소된 발주 · 발주 품목 제외 ) */
    public function orderedByLine(array $lineIdxs, ?int $exceptOrderIdx = null): array {
        if (!$lineIdxs) return [];
        return DB::table('purchase_order_line_request as r')
            ->join('purchase_order_line as l', 'l.purchase_order_line_idx', '=', 'r.purchase_order_line_idx')
            ->join('purchase_order as o', 'o.purchase_order_idx', '=', 'l.purchase_order_idx')
            ->whereIn('r.purchase_request_line_idx', $lineIdxs)
            ->when($exceptOrderIdx, fn ($q) => $q->where('o.purchase_order_idx', '<>', $exceptOrderIdx))   // 고치는 발주 자신은 빼고 ( 남은 수량 검사 )
            ->where('l.line_status', '<>', 'CANCELED')->where('o.status', '<>', 'CANCELED')
            ->groupBy('r.purchase_request_line_idx')
            ->selectRaw('r.purchase_request_line_idx AS id, SUM(r.qty) AS q')
            ->pluck('q', 'id')->map(fn ($v) => (float) $v)->all();
    }

    public function refresh(array $requestIdxs): void {
        $requestIdxs = array_values(array_unique(array_filter(array_map('intval', $requestIdxs))));
        if (!$requestIdxs) return;
        $reqs  = PurchaseRequest::with('lines')->whereIn('purchase_request_idx', $requestIdxs)->whereNotIn('status', PurchaseRequest::FIXED_STATUSES)->get();
        $lineIdxs = $reqs->flatMap(fn ($r) => $r->lines->pluck('purchase_request_line_idx'))->all();
        $ordered  = $this->orderedByLine($lineIdxs);
        // 연결된 ( 살아 있는 ) 발주 품목이 모두 입고 완료인가 — 요청별
        $open = DB::table('purchase_order_line_request as r')
            ->join('purchase_order_line as l', 'l.purchase_order_line_idx', '=', 'r.purchase_order_line_idx')
            ->join('purchase_order as o', 'o.purchase_order_idx', '=', 'l.purchase_order_idx')
            ->join('purchase_request_line as q', 'q.purchase_request_line_idx', '=', 'r.purchase_request_line_idx')
            ->whereIn('r.purchase_request_line_idx', $lineIdxs ?: [0])
            ->where('o.status', '<>', 'CANCELED')->where('l.line_status', 'OPEN')
            ->distinct()->pluck('q.purchase_request_idx')->flip();

        foreach ($reqs as $r) {
            $any = false; $all = true;
            foreach ($r->lines as $l) {
                $o = $ordered[$l->purchase_request_line_idx] ?? 0.0;
                if ($o > self::EPS) $any = true;
                if ($o < (float) $l->qty - self::EPS) $all = false;
            }
            $status = !$any ? 'REQUESTED' : (!$all ? 'PARTIAL' : ($open->has($r->purchase_request_idx) ? 'ORDERED' : 'RECEIVED'));
            if ($status !== $r->status) {
                $r->status = $status;
                $r->save();
            }
        }
    }

    /** 발주 품목들에 걸린 요청 IDX */
    public function requestIdxsOfPoLines(array $poLineIdxs): array {
        if (!$poLineIdxs) return [];
        return DB::table('purchase_order_line_request as r')
            ->join('purchase_request_line as q', 'q.purchase_request_line_idx', '=', 'r.purchase_request_line_idx')
            ->whereIn('r.purchase_order_line_idx', $poLineIdxs)->distinct()->pluck('q.purchase_request_idx')->all();
    }

    /** 발주( 머리 )들에 걸린 요청 IDX */
    public function requestIdxsOfOrders(array $orderIdxs): array {
        if (!$orderIdxs) return [];
        return $this->requestIdxsOfPoLines(DB::table('purchase_order_line')->whereIn('purchase_order_idx', $orderIdxs)->pluck('purchase_order_line_idx')->all());
    }

    // ---- 목록 · 발주 담기 ----

    /** 목록 쿼리 ( 머리 ) — 거르기는 부르는 쪽 */
    public function query(string $type = 'TOOL') {
        return PurchaseRequest::query()->where('request_type', $type)
            ->with(['lines.item:item_idx,item_code,item_name,spec,spec_unit,std_buy_price'])
            ->orderByDesc('request_date')->orderByDesc('request_no');
    }

    /** 한 페이지 행에 필요한 것 한꺼번에 ( 발주한 수량 · 발주번호 · 이름 ) */
    public function prepare($requests): array {
        $lineIdxs = collect($requests)->flatMap(fn ($r) => $r->lines->pluck('purchase_request_line_idx'))->all();
        $orders = DB::table('purchase_order_line_request as r')
            ->join('purchase_order_line as l', 'l.purchase_order_line_idx', '=', 'r.purchase_order_line_idx')
            ->join('purchase_order as o', 'o.purchase_order_idx', '=', 'l.purchase_order_idx')
            ->join('purchase_request_line as q', 'q.purchase_request_line_idx', '=', 'r.purchase_request_line_idx')
            ->whereIn('r.purchase_request_line_idx', $lineIdxs ?: [0])->where('o.status', '<>', 'CANCELED')
            ->select('q.purchase_request_idx', 'r.purchase_request_line_idx', 'o.purchase_order_idx', 'o.order_no', 'l.received_qty', 'l.qty as po_qty', 'r.qty')
            ->get();
        return [
            'ordered' => $this->orderedByLine($lineIdxs),
            // 입고 = 연결된 발주 품목의 입고 수량을 몫 비율로 ( 한 발주 품목 = 요청 하나가 보통 )
            'received' => $orders->groupBy('purchase_request_line_idx')->map(fn ($g) => $g->sum(fn ($x) => (float) $x->po_qty > 0 ? min((float) $x->qty, (float) $x->received_qty * (float) $x->qty / (float) $x->po_qty) : 0))->all(),
            'orders'  => $orders->groupBy('purchase_request_idx')->map(fn ($g) => $g->unique('purchase_order_idx')->map(fn ($x) => ['purchase_order_idx' => (int) $x->purchase_order_idx, 'order_no' => $x->order_no])->values()->all())->all(),
            'names'   => User::namesFor(collect($requests)->flatMap(fn ($r) => [$r->request_account_idx, $r->handled_account_idx])),
        ];
    }

    public function toRow(PurchaseRequest $r, array $ctx): array {
        $lines  = $r->lines;
        $first  = $lines->first();
        $head = [
            'purchase_request_idx' => $r->purchase_request_idx,
            'request_no'    => $r->request_no,
            'request_date'  => $r->request_date?->toDateString(),
            'need_date'     => $r->need_date?->toDateString(),
            'reason'        => $r->reason,
            'status'        => $r->status,
            'status_label'  => PurchaseRequest::STATUSES[$r->status] ?? $r->status,
            'requester_idx' => (int) $r->request_account_idx,
            'requester'     => $ctx['names'][$r->request_account_idx] ?? null,
            'reject_reason' => $r->reject_reason,
            'handled_by'    => $ctx['names'][$r->handled_account_idx] ?? null,
            'handled_at'    => $r->handled_at?->format('Y-m-d H:i'),
            'orders'        => $ctx['orders'][$r->purchase_request_idx] ?? [],
            'line_count'    => $lines->count(),
            'item_summary'  => $first ? Item::labelOf($first->item) . ($lines->count() > 1 ? ' 외 ' . ($lines->count() - 1) . '건' : '') : '',
            'orderable'     => in_array($r->status, PurchaseRequest::OPEN_STATUSES, true),
        ];
        return $head + [
            '_children' => $lines->map(function (PurchaseRequestLine $l) use ($r, $ctx, $head) {
                $ordered = $ctx['ordered'][$l->purchase_request_line_idx] ?? 0.0;
                return [
                    'is_line' => true,
                    'purchase_request_line_idx' => $l->purchase_request_line_idx,
                    'item_idx'      => (int) $l->item_idx,
                    'item_code'     => $l->item?->item_code,
                    'item_name'     => $l->item?->item_name,
                    'item_spec'     => $l->item?->spec,
                    'spec_unit'     => $l->item?->spec_unit,
                    'std_buy_price' => (float) ($l->item?->std_buy_price ?? 0),
                    'qty'           => (float) $l->qty,
                    'ordered_qty'   => $ordered,
                    'received_qty'  => round((float) ($ctx['received'][$l->purchase_request_line_idx] ?? 0), 6),
                    'remain_qty'    => max(0, round((float) $l->qty - $ordered, 6)),
                    'remark'        => $l->remark,
                ] + array_intersect_key($head, array_flip(['purchase_request_idx', 'request_no', 'request_date', 'need_date', 'reason', 'status', 'status_label', 'requester', 'orderable']));
            })->values()->all(),
        ];
    }

    /** 발주 창에 담을 요청 품목 ( 남은 수량 > 0 · 발주할 수 있는 요청만 ) */
    public function linesForOrder(array $requestIdxs): array {
        $reqs = PurchaseRequest::with('lines.item')->whereIn('purchase_request_idx', $requestIdxs)->whereIn('status', PurchaseRequest::OPEN_STATUSES)
            ->orderBy('request_no')->get();
        $ordered = $this->orderedByLine($reqs->flatMap(fn ($r) => $r->lines->pluck('purchase_request_line_idx'))->all());
        $out = [];
        foreach ($reqs as $r) {
            foreach ($r->lines as $l) {
                $remain = round((float) $l->qty - ($ordered[$l->purchase_request_line_idx] ?? 0), 6);
                if ($remain <= self::EPS) continue;
                $out[] = [
                    'purchase_request_line_idx' => $l->purchase_request_line_idx, 'purchase_request_idx' => $r->purchase_request_idx, 'request_no' => $r->request_no,
                    'need_date' => $r->need_date?->toDateString(), 'item_idx' => (int) $l->item_idx, 'item_code' => $l->item?->item_code, 'item_name' => $l->item?->item_name,
                    'item_spec' => $l->item?->spec, 'spec_unit' => $l->item?->spec_unit, 'std_buy_price' => (float) ($l->item?->std_buy_price ?? 0), 'remain_qty' => $remain,
                ];
            }
        }
        return $out;
    }
}
