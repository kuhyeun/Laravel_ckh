<?php

namespace MesCore\Bi\Services;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * 경영분석 판매현황 ( 15001 ) · 구매현황 ( 15002 ) 집계 — 12-23
 *   판매 = 출하 완료( DONE ) 출하 줄 · 날짜 = 출하 시각 · 거래처 = 출하 고객사 · 금액 = 출하 수량 × 출하 단가( 없으면 수주 단가 )
 *   구매 = 입고 완료( DONE ) 구매 입고 줄 중 발주에 딸린 것 · 날짜 = 입고 시각 · 거래처 = 발주 구매처 · 금액 = 합격 수량 × 발주 단가
 *          발주 없이 받은 입고는 단가가 없어 빠진다
 *   건수 = 판매 출하 건 / 구매 입고 건 ( 문서 수 )
 *   지난 기간 = 바로 앞 같은 길이 ( 달 단위로 딱 맞으면 같은 달 수 · 아니면 같은 일 수 )
 */
class BiStatusService {

    public const DAY_LIMIT = 93;   // 일별로 볼 수 있는 가장 긴 기간 ( 넘으면 월별 )

    /** @param array{from:string,to:string,unit?:string,partner_idx?:int|null,keyword?:string|null,spec?:string|null,material?:string|null} $f */
    public function report(string $kind, array $f): array {
        $from = CarbonImmutable::parse($f['from'])->startOfDay();
        $to   = CarbonImmutable::parse($f['to'])->startOfDay();
        $unit = ($f['unit'] ?? 'MONTH') === 'DAY' && $from->diffInDays($to) < self::DAY_LIMIT ? 'DAY' : 'MONTH';
        [$pFrom, $pTo] = $this->previous($from, $to);

        $cur  = $this->base($kind, $f, $from, $to);
        $prev = $this->base($kind, $f, $pFrom, $pTo);

        return [
            'unit'    => $unit,
            'range'   => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'prev'    => ['from' => $pFrom->toDateString(), 'to' => $pTo->toDateString()],
            'summary' => $this->summary($cur),
            'prevSummary' => $this->summary($prev),
            'trend'   => $this->trend($cur, $from, $to, $unit),
            'partners' => $this->byPartner($cur),
            'items'   => $this->byItem($cur),
        ];
    }

    /** 바로 앞 같은 길이 */
    public function previous(CarbonImmutable $from, CarbonImmutable $to): array {
        if ($from->day === 1 && $to->isSameDay($to->endOfMonth())) {
            $months = ($to->year - $from->year) * 12 + $to->month - $from->month + 1;
            $pFrom  = $from->subMonthsNoOverflow($months);
            return [$pFrom, $from->subDay()];
        }
        $days = $from->diffInDays($to) + 1;
        return [$from->subDays($days), $from->subDay()];
    }

    /**
     * 한 줄 = 출하 줄 / 입고 줄 — 공통 칸 : at · doc_idx · partner_idx · item_idx · qty · amount
     */
    private function base(string $kind, array $f, CarbonImmutable $from, CarbonImmutable $to): Builder {
        $start = $from->toDateTimeString();
        $end   = $to->addDay()->toDateTimeString();

        if ($kind === 'sales') {
            $q = DB::table('shipment_line as x')
                ->join('shipment as s', 's.shipment_idx', '=', 'x.shipment_idx')
                ->leftJoin('sales_order_line as sol', 'sol.sales_order_line_idx', '=', 'x.sales_order_line_idx')
                ->where('s.status', 'DONE')
                ->where('s.shipped_at', '>=', $start)->where('s.shipped_at', '<', $end)
                ->selectRaw('s.shipped_at as at, s.shipment_idx as doc_idx, s.partner_idx, x.item_idx, x.qty as qty,
                    x.qty * COALESCE(x.unit_price, sol.unit_price, 0) as amount');
        } else {
            $q = DB::table('stock_txn_line as x')
                ->join('stock_txn as t', 't.stock_txn_idx', '=', 'x.stock_txn_idx')
                ->join('purchase_order_line as pol', 'pol.purchase_order_line_idx', '=', 'x.purchase_order_line_idx')
                ->join('purchase_order as po', 'po.purchase_order_idx', '=', 'pol.purchase_order_idx')
                ->where('t.txn_type', 'IN_PURCHASE')->where('t.status', 'DONE')->where('x.line_status', 'DONE')
                ->where('t.occurred_at', '>=', $start)->where('t.occurred_at', '<', $end)
                ->selectRaw('t.occurred_at as at, t.stock_txn_idx as doc_idx, po.partner_idx, x.item_idx, COALESCE(x.pass_qty, 0) as qty,
                    COALESCE(x.pass_qty, 0) * COALESCE(pol.unit_price, 0) as amount');
        }

        if (!empty($f['partner_idx'])) {
            $q->where($kind === 'sales' ? 's.partner_idx' : 'po.partner_idx', (int) $f['partner_idx']);
        }
        // 품목 조건 ( 12-23 ) — 품번 · 품명 / 규격 / 재질 은 따로 ( 다 넣으면 모두 맞는 것만 )
        $like = fn ($v) => '%' . addcslashes(trim($v), '%_\\') . '%';
        $kw = filled($f['keyword'] ?? null) ? $like($f['keyword']) : null;
        $sp = filled($f['spec'] ?? null) ? $like($f['spec']) : null;
        $mt = filled($f['material'] ?? null) ? $like($f['material']) : null;
        if ($kw || $sp || $mt) {
            $q->whereExists(fn ($e) => $e->from('item as ki')->whereColumn('ki.item_idx', 'x.item_idx')
                ->when($kw, fn ($w) => $w->where(fn ($o) => $o->where('ki.item_code', 'like', $kw)->orWhere('ki.item_name', 'like', $kw)))
                ->when($sp, fn ($w) => $w->where('ki.spec', 'like', $sp))
                ->when($mt, fn ($w) => $w->where('ki.material', 'like', $mt)));
        }
        return $q;
    }

    private function wrap(Builder $base): Builder {
        return DB::query()->fromSub($base, 'b');
    }

    private function summary(Builder $base): array {
        $r = $this->wrap($base)->selectRaw('COALESCE(SUM(amount), 0) as amount, COUNT(DISTINCT doc_idx) as docs, COUNT(DISTINCT partner_idx) as partners, COUNT(DISTINCT item_idx) as items')->first();
        return ['amount' => round((float) $r->amount, 2), 'docs' => (int) $r->docs, 'partners' => (int) $r->partners, 'items' => (int) $r->items];
    }

    /** 기간 칸마다 금액 · 건수 ( 빈 칸도 0 으로 ) */
    private function trend(Builder $base, CarbonImmutable $from, CarbonImmutable $to, string $unit): array {
        $fmt = $unit === 'DAY' ? '%Y-%m-%d' : '%Y-%m';
        $got = $this->wrap($base)->selectRaw("DATE_FORMAT(at, '{$fmt}') as k, SUM(amount) as amount, COUNT(DISTINCT doc_idx) as docs")
            ->groupBy('k')->get()->keyBy('k');

        $out = [];
        $cur = $unit === 'DAY' ? $from : $from->startOfMonth();
        while ($cur <= $to) {
            $k = $unit === 'DAY' ? $cur->format('Y-m-d') : $cur->format('Y-m');
            $out[] = ['key' => $k, 'amount' => round((float) ($got[$k]->amount ?? 0), 2), 'docs' => (int) ($got[$k]->docs ?? 0)];
            $cur = $unit === 'DAY' ? $cur->addDay() : $cur->addMonthNoOverflow();
        }
        return $out;
    }

    private function byPartner(Builder $base): array {
        return $this->wrap($base)
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'b.partner_idx')
            ->groupBy('b.partner_idx', 'p.partner_name')
            ->selectRaw('b.partner_idx, p.partner_name, SUM(b.amount) as amount, COUNT(DISTINCT b.doc_idx) as docs, COUNT(DISTINCT b.item_idx) as items')
            ->orderByDesc('amount')->get()
            ->map(fn ($r) => ['partner_idx' => $r->partner_idx, 'name' => $r->partner_name ?? '( 거래처 없음 )', 'amount' => round((float) $r->amount, 2), 'docs' => (int) $r->docs, 'items' => (int) $r->items])
            ->all();
    }

    private function byItem(Builder $base): array {
        return $this->wrap($base)
            ->join('item as i', 'i.item_idx', '=', 'b.item_idx')
            ->groupBy('b.item_idx', 'i.item_code', 'i.item_name', 'i.spec', 'i.material', 'i.spec_unit')
            ->selectRaw('b.item_idx, i.item_code, i.item_name, i.spec, i.material, i.spec_unit, SUM(b.qty) as qty, SUM(b.amount) as amount, COUNT(DISTINCT b.doc_idx) as docs, COUNT(DISTINCT b.partner_idx) as partners')
            ->orderByDesc('amount')->get()
            ->map(fn ($r) => ['item_idx' => $r->item_idx, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'spec' => $r->spec, 'material' => $r->material, 'spec_unit' => $r->spec_unit,
                'qty' => round((float) $r->qty, 6), 'amount' => round((float) $r->amount, 2), 'docs' => (int) $r->docs, 'partners' => (int) $r->partners])
            ->all();
    }
}
