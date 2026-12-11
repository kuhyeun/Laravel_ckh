<?php

namespace MesCore\Order\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Item;

/**
 * 현물품 ( 12-09 · 현물수정 재설계 1단계 )
 *   현물수정 = 불량이 아니라 만든 · 만들던 · 출하한 품목의 방식( 노선 )이 바뀌어 다시 만드는 것
 *   그 물건은 원래 품목( A )이 아니라 A 의 현물품( A-RP · 소분류 REPAIR )으로 입고해 따로 관리하고, 현물수정 작업지시의 자재로 써서 A 를 다시 생산한다
 *   현물품은 품목마다 하나 — 처음 현물 입고할 때 A 를 본떠 자동으로 만든다 ( 품번 · 품명 · 규격 · 단위 · 재질 같음 · 판매 안 함 · 라우팅 없음 )
 *   시스템 설정 「현물수정 사용」( feature.repair )이 켜져 있어야 한다
 */
class RepairItemService {

    public const SUFFIX = '-RP';

    public function __construct(private PolicyService $policy) {}

    public function enabled(): bool {
        return $this->policy->isEnabled('feature.repair');
    }

    public function assertEnabled(): void {
        if (!$this->enabled()) {
            throw ValidationException::withMessages(['feature' => ['현물수정을 쓰지 않는 설정입니다. ( 시스템 설정 > 현물수정 사용 )']]);
        }
    }

    // 이미 만든 현물품 ( 없으면 null )
    public function find(Item $base): ?Item {
        if ($base->item_kind === Item::KIND_REPAIR) {
            return $base;
        }
        return Item::where('base_item_idx', $base->item_idx)->where('item_kind', Item::KIND_REPAIR)->orderBy('item_idx')->first();
    }

    /**
     * 원래 품목별 현물품 재고 ( 12-09 · 3단계 — 현물수정 등록 화면 · 경고 ) — 모든 창고 · LOT 합
     * @return array<int, array{item_idx:int, item_code:string, qty:float}> 원래 품목 IDX → 현물품 ( 현물품이 없으면 빠진다 )
     */
    public function stockOf(array $baseItemIdxs): array {
        $baseItemIdxs = array_values(array_unique(array_filter(array_map('intval', $baseItemIdxs))));
        if (!$baseItemIdxs) return [];
        return DB::table('item as i')
            ->leftJoin('stock_balance as b', 'b.item_idx', '=', 'i.item_idx')
            ->whereIn('i.base_item_idx', $baseItemIdxs)->where('i.item_kind', Item::KIND_REPAIR)
            ->groupBy('i.base_item_idx', 'i.item_idx', 'i.item_code')->orderBy('i.item_idx')
            ->get(['i.base_item_idx', 'i.item_idx', 'i.item_code', DB::raw('COALESCE(SUM(b.qty), 0) as qty')])
            ->unique('base_item_idx')
            ->mapWithKeys(fn ($r) => [(int) $r->base_item_idx => ['item_idx' => (int) $r->item_idx, 'item_code' => $r->item_code, 'qty' => (float) $r->qty]])
            ->all();
    }

    // 현물 재고 표 ( 12-11 · 현물수정 등록 창 위 · 큰 창 ) — 재고가 있는 현물품 한 줄씩 · 원래 품목( 수정해서 나갈 품목 )과 나란히
    //   최근 입고 순 · offset / limit 씩 ( 더 불러오기 ) · keyword = 띄어 쓴 말이 모두 ( 현물품 · 품번 · 품명 · 규격 · 들어온 고객사 ) · partnerIdx = 그 고객사에서 들어온 현물만
    //   qty      = 현물품 재고 ( 모든 창고 · stockOf 와 같은 기준 )
    //   reserved = 다른 열린 현물수정( 확정 · 줄 OPEN · $orderIdx 제외 )에 잡힌 수량 — 줄마다 max( 0, 줄 수량 − 그 줄 작업지시가 이미 출고한 현물( 출고 − 반납 ) )
    //   self_issued = 이 현물수정( $orderIdx )이 이미 출고한 현물 — 화면이 「이번 건」 수량에서 뺀다 ( 출고분은 재고에서 이미 빠졌다 )
    //   partners = 이 현물이 들어온 고객사 ( 현물 입고 「출하품」만 고객사가 있다 ) · last_in_at = 마지막 현물 입고일
    //   돌려주는 값 = [ rows, total ]
    public function stockBoard(?int $orderIdx = null, ?string $keyword = null, ?int $partnerIdx = null, int $offset = 0, int $limit = 10): array {
        // 취소 안 된 현물 입고 줄 ( $b 가 있으면 그 쿼리에 — whereExists 안 )
        $ins = fn ($b = null) => ($b ? $b->from('stock_txn as t') : DB::table('stock_txn as t'))->join('stock_txn_line as tl', 'tl.stock_txn_idx', '=', 't.stock_txn_idx')
            ->where('t.txn_type', 'IN_REPAIR')->where('t.status', '!=', 'CANCELED');
        $lastIn = $ins()->groupBy('tl.item_idx')->select('tl.item_idx', DB::raw('MAX(t.occurred_at) as last_at'));

        $q = DB::table('item as r')
            ->join('item as b', 'b.item_idx', '=', 'r.base_item_idx')
            ->join('stock_balance as s', 's.item_idx', '=', 'r.item_idx')
            ->leftJoinSub($lastIn, 'li', 'li.item_idx', '=', 'r.item_idx')
            ->where('r.item_kind', Item::KIND_REPAIR)
            ->when($partnerIdx, fn ($q, $p) => $q->whereExists(fn ($e) => $ins($e)->select(DB::raw(1))->where('t.partner_idx', $p)->whereColumn('tl.item_idx', 'r.item_idx')))
            ->groupBy('r.item_idx', 'r.item_code', 'r.base_item_idx', 'b.item_code', 'b.item_name', 'b.spec', 'b.spec_unit', 'b.is_use', 'li.last_at')
            ->havingRaw('SUM(s.qty) > 0');
        foreach (preg_split('/\s+/', trim((string) $keyword), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $kw = '%' . addcslashes($w, '%_\\') . '%';
            $q->where(fn ($x) => $x->where('r.item_code', 'like', $kw)->orWhere('b.item_code', 'like', $kw)->orWhere('b.item_name', 'like', $kw)->orWhere('b.spec', 'like', $kw)
                ->orWhereExists(fn ($e) => $ins($e)->select(DB::raw(1))->join('partner as p', 'p.partner_idx', '=', 't.partner_idx')
                    ->whereColumn('tl.item_idx', 'r.item_idx')->where('p.partner_name', 'like', $kw)));
        }
        $total = DB::query()->fromSub((clone $q)->select('r.item_idx'), 'c')->count();
        $rows = $q->orderByDesc('li.last_at')->orderByDesc('r.item_idx')->offset(max(0, $offset))->limit(max(1, min(100, $limit)))
            ->get(['r.item_idx as repair_item_idx', 'r.item_code as repair_code', 'r.base_item_idx as item_idx', 'b.item_code', 'b.item_name', 'b.spec as item_spec', 'b.spec_unit', 'b.is_use',
                   'li.last_at', DB::raw('SUM(s.qty) as qty')]);
        if ($rows->isEmpty()) return [[], $total];

        $repairIdxs = $rows->pluck('repair_item_idx')->all();
        $baseIdxs   = $rows->pluck('item_idx')->all();

        // 열린 현물수정 줄 · 그 줄 작업지시가 출고한 현물
        $lines = DB::table('sales_order_line as l')->join('sales_order as o', 'o.sales_order_idx', '=', 'l.sales_order_idx')
            ->where('o.order_type', 'REPAIR')->where('o.status', 'CONFIRMED')->where('l.line_status', 'OPEN')
            ->whereIn('l.item_idx', $baseIdxs)
            ->get(['l.sales_order_line_idx', 'l.sales_order_idx', 'l.item_idx', 'l.qty']);
        $issued = $lines->isEmpty() ? collect() : DB::table('work_order_source as ws')
            ->join('work_order as w', 'w.work_order_idx', '=', 'ws.work_order_idx')
            ->join('work_order_material as m', 'm.work_order_idx', '=', 'w.work_order_idx')
            ->where('w.status', '!=', 'CANCELED')->whereIn('m.child_item_idx', $repairIdxs)
            ->whereIn('ws.sales_order_line_idx', $lines->pluck('sales_order_line_idx')->all())
            ->groupBy('ws.sales_order_line_idx')
            ->pluck(DB::raw('SUM(m.issued_qty - m.returned_qty)'), 'ws.sales_order_line_idx');
        $reserved = [];
        $selfIssued = [];
        foreach ($lines as $l) {
            $out = (float) ($issued[$l->sales_order_line_idx] ?? 0);
            if ($orderIdx && (int) $l->sales_order_idx === $orderIdx) {
                $selfIssued[$l->item_idx] = ($selfIssued[$l->item_idx] ?? 0) + max(0, $out);
            } else {
                $reserved[$l->item_idx] = ($reserved[$l->item_idx] ?? 0) + max(0, (float) $l->qty - $out);
            }
        }

        // 들어온 고객사 ( 취소 안 된 현물 입고 )
        $partners = $ins()->join('partner as p', 'p.partner_idx', '=', 't.partner_idx')->whereIn('tl.item_idx', $repairIdxs)
            ->distinct()->get(['tl.item_idx', 't.partner_idx', 'p.partner_name'])->groupBy('item_idx');

        return [$rows->map(fn ($r) => [
            'repair_item_idx' => (int) $r->repair_item_idx,
            'repair_code'     => $r->repair_code,
            'item_idx'        => (int) $r->item_idx,
            'item_code'       => $r->item_code,
            'item_name'       => $r->item_name,
            'item_spec'       => $r->item_spec,
            'spec_unit'       => $r->spec_unit,
            'item_in_use'     => $r->is_use === 'Y',
            'qty'             => round((float) $r->qty, 6),
            'reserved'        => round($reserved[$r->item_idx] ?? 0, 6),
            'self_issued'     => round($selfIssued[$r->item_idx] ?? 0, 6),
            'partners'        => ($partners[$r->repair_item_idx] ?? collect())->map(fn ($x) => ['partner_idx' => (int) $x->partner_idx, 'partner_name' => $x->partner_name])->values()->all(),
            'last_in_at'      => $r->last_at ? substr((string) $r->last_at, 0, 10) : null,
        ])->values()->all(), $total];
    }

    // 현물품 — 없으면 만든다 ( 호출하는 쪽의 트랜잭션 안에서 · 원래 품목 행을 잠가 둘이 동시에 만들지 않게 )
    public function itemFor(Item $base): Item {
        $this->assertEnabled();
        if ($base->item_kind === Item::KIND_REPAIR) {
            return $base;
        }
        if ($base->item_type !== 'PRODUCT') {
            throw ValidationException::withMessages(['item_idx' => ["{$base->item_code} 은 제품이 아니라 현물로 입고할 수 없습니다."]]);
        }

        return DB::transaction(function () use ($base) {
            Item::whereKey($base->item_idx)->lockForUpdate()->first();
            if ($found = $this->find($base)) {
                return $found;
            }
            $item = $base->replicate(['cycle_time_sec']);
            $item->fill([
                'item_code'        => $this->nextCode($base->item_code),
                'item_kind'        => Item::KIND_REPAIR,
                'base_item_idx'    => $base->item_idx,
                'procure_type'     => 'NONE',
                'is_sale'          => 'N',
                'routing_idx'      => null,
                'safety_stock'     => 0,
                'moq'              => 0,
                'order_cycle_days' => 0,
                'std_sale_price'   => 0,
                'std_buy_price'    => 0,
                'std_subcon_price' => 0,
                'is_use'           => 'Y',
                'remark'           => "현물품 ( {$base->item_code} · 자동 생성 )",
            ]);
            $item->save();
            return $item;
        });
    }

    // 품번-RP ( 겹치면 -RP2 · -RP3 … — 제품 품번은 품번만으로 유일 )
    private function nextCode(string $code): string {
        $base = mb_substr($code, 0, 40 - mb_strlen(self::SUFFIX) - 2);
        for ($n = 1; ; $n++) {
            $try = $base . self::SUFFIX . ($n > 1 ? $n : '');
            if (!Item::where('item_code', $try)->exists()) {
                return $try;
            }
        }
    }
}
