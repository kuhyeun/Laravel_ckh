<?php

namespace MesCore\Shipment\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Item;
use MesCore\Config\Models\Partner;
use MesCore\Config\Models\PartnerSite;
use MesCore\Shipment\Models\Invoice;
use MesCore\Shipment\Models\InvoiceLine;
use MesCore\Shipment\Models\Shipment;
use MesCore\Shipment\Models\ShipmentLine;
use MesCore\Support\Money;

/**
 * 거래명세서 ( 7003 ) — docs/screens/60-출하.md §9
 *
 *   11-30 : 명세서를 저장한다 ( invoice · invoice_line ) — 전에는 출하 완료 건을 그때그때 그렸다
 *     SHIPMENT : 출하 처리 때 자동( createFromShipment ) · 출하를 취소하면 CANCELED · [출하 기준으로 되돌리기]( resetFromShipment )
 *     MANUAL   : [+ 명세서 발행] — 수주 품목을 가져와도 수주 연결은 남기지 않는다( 품목만 ) · 삭제는 직접 발행만
 *     둘 다 고칠 수 있다( save ) · 만든 뒤에는 출하와 따로 ( 명세서를 고쳐도 출하 · 재고는 그대로 )
 *   한 장 = 공급받는자 보관용 + 공급자 보관용 ( 사용자 샘플 양식 · InvoicePreview )
 *   공급자 = 정책 company.* / 공급받는자 = 거래처( 상호 · 사업자번호 · 대표자 ) + 명세서에 저장한 주소 · 전화
 *   금액 : 줄마다 공급가액 · 세액을 계산해 더한다 ( 명세서의 과세 방식 vat · 정책 invoice.rounding )
 *     EXCLUDED 별도 : 공급가액 = 수량 × 단가 , 세액 = 공급가액 × 10%
 *     INCLUDED 포함 : 합계 = 수량 × 단가 , 공급가액 = 합계 ÷ 1.1 , 세액 = 합계 − 공급가액
 *     EXEMPT   면세 : 세액 0
 *   출하에서 만들 때 같은 품목 · 같은 단가의 줄은 한 줄로 ( 수량 합 · 비고 「 / 」 — 11-24 와 같은 규칙 )
 *   같은 고객사 합치기( merge ) — 인쇄 때만 · 거래일자가 다른 줄은 따로
 */
class InvoiceService {

    public const NO_PREFIX = 'IV';

    public function __construct(private PolicyService $policy) {}

    /** 거래처별 첫 사업장 — 여러 장을 한 번에 ( @return array<int, PartnerSite> ) */
    public function firstSites(array $partnerIdxs): array {
        return PartnerSite::whereIn('partner_idx', array_unique($partnerIdxs))->orderBy('sort_order')->orderBy('site_idx')->get()
            ->groupBy('partner_idx')->map(fn ($g) => $g->first())->all();
    }

    public function defaultVat(): string {
        return $this->policy->get('invoice.vat') ?: 'EXCLUDED';
    }

    // ---- 출하 → 명세서 ----

    /** 출하로 만든 명세서 값 ( 저장 전 ) — 같은 품목 · 단가 줄은 한 줄로 */
    public function fromShipment(Shipment $s, ?array $sites = null): array {
        $s->loadMissing(['partner', 'lines.item', 'lines.salesOrderLine.order']);
        $site = $s->site_idx ? PartnerSite::find($s->site_idx)
            : ($sites !== null ? ($sites[$s->partner_idx] ?? null)
                : PartnerSite::where('partner_idx', $s->partner_idx)->orderBy('sort_order')->orderBy('site_idx')->first());

        $lines = $s->lines->values()->map(function (ShipmentLine $l) {
            $so = $l->salesOrderLine;
            return [
                'item_idx'   => (int) $l->item_idx,
                'sales_order_line_idx' => $l->sales_order_line_idx,   // 수주 금액관리 ( 11-30 )
                'item_code'  => $l->item?->item_code,
                'item_name'  => $l->item?->item_name ?? '',
                'item_spec'  => $l->item?->spec,
                'unit'       => $l->item?->spec_unit,
                'qty'        => (float) $l->qty,
                'unit_price' => (float) ($l->unit_price ?? 0),
                'remark'     => $so?->order ? ($so->order->customer_po_no ?: "{$so->order->order_no} #{$so->line_no}") : ($l->remark ?? ''),
            ];
        });
        // 같은 품목 · 같은 단가 → 한 줄 ( 수량 합 · 비고 「 / 」 · 순서 = 품번 → 처음 나온 순서 )
        $combined = $lines->map(fn ($l, $i) => $l + ['_i' => $i])
            ->groupBy(fn ($l) => $l['item_idx'] . '|' . number_format($l['unit_price'], 4, '.', ''))
            ->map(fn ($g) => array_merge($g->first(), [
                'qty'    => round((float) $g->sum('qty'), 6),
                // 합친 줄이 한 수주 줄에서만 왔으면 그 줄 ( 여럿이면 비움 — 수주 금액관리가 수량 비율로 나눈다 )
                'sales_order_line_idx' => ($so = $g->pluck('sales_order_line_idx')->unique()->values())->count() === 1 ? $so->first() : null,
                'remark' => $g->pluck('remark')->map(fn ($r) => trim((string) $r))->filter()->unique()->implode(' / '),
            ]))
            ->sort(fn ($a, $b) => [(string) $a['item_code'], $a['_i']] <=> [(string) $b['item_code'], $b['_i']])
            ->values()->map(function ($l) { unset($l['_i']); return $l; })->all();

        return [
            'partner_idx'      => (int) $s->partner_idx,
            'trade_date'       => ($s->shipped_at ?? $s->plan_date)?->toDateString() ?? now()->toDateString(),
            'vat'              => $this->defaultVat(),
            'receiver_address' => $s->ship_address ?: ($site?->address ?: $s->partner?->address),   // 출하 주소 → 출고지 → 거래처
            'receiver_tel'     => $site?->tel ?: $s->partner?->tel,
            'remark'           => $s->remark,
            'lines'            => $combined,
        ];
    }

    /** 출하 처리 때 ( 트랜잭션 안 ) — 이미 있으면 그대로 */
    public function createFromShipment(Shipment $s, ?array $sites = null): Invoice {
        $have = Invoice::where('shipment_idx', $s->shipment_idx)->first();
        if ($have) return $have;
        $v = $this->fromShipment($s, $sites);
        $inv = new Invoice(['source' => 'SHIPMENT', 'shipment_idx' => $s->shipment_idx, 'status' => 'ACTIVE']);
        return $this->store($inv, $v);
    }

    /** [출하 기준으로 되돌리기] — 고친 내용을 버리고 출하 내용으로 ( 번호 · 상태는 그대로 ) */
    public function resetFromShipment(Invoice $inv): Invoice {
        if ($inv->source !== 'SHIPMENT' || !$inv->shipment) {
            throw ValidationException::withMessages(['invoice' => ['출하에서 만든 명세서가 아닙니다.']]);
        }
        return DB::transaction(fn () => $this->store($inv, $this->fromShipment($inv->shipment)));
    }

    /** 출하 취소 ( 트랜잭션 안 ) → 그 명세서 취소 */
    public function cancelForShipment(int $shipmentIdx): void {
        Invoice::where('shipment_idx', $shipmentIdx)->where('status', 'ACTIVE')->get()->each(fn (Invoice $i) => $i->fill(['status' => 'CANCELED'])->save());
    }

    // ---- 직접 발행 · 수정 ----

    /**
     * @param array{partner_idx:int, trade_date:string, vat:string, receiver_address:?string, receiver_tel:?string, remark:?string,
     *              lines: array<int, array{item_idx:?int, item_name:?string, item_spec:?string, unit:?string, qty:numeric, unit_price:numeric, remark:?string}>} $v
     */
    public function save(array $v, ?Invoice $inv): Invoice {
        if (!Partner::whereKey($v['partner_idx'])->exists()) {
            throw ValidationException::withMessages(['partner_idx' => ['고객사를 고르세요.']]);
        }
        // 줄마다 품목을 꼭 고른다 ( 11-30 · 품목 없는 줄 X ) — 품번 · 품명 · 규격 · 단위는 그 품목 값을 저장
        $items = Item::whereIn('item_idx', collect($v['lines'])->pluck('item_idx')->filter()->all() ?: [0])->get()->keyBy('item_idx');
        // 수주 줄 연결 ( 11-30 ) — 같은 품목 · 같은 고객사의 수주 줄일 때만 ( 품목을 바꾸면 연결이 풀린다 )
        $soLines = \MesCore\Order\Models\SalesOrderLine::with('order:sales_order_idx,partner_idx')
            ->whereIn('sales_order_line_idx', collect($v['lines'])->pluck('sales_order_line_idx')->filter()->all() ?: [0])->get()->keyBy('sales_order_line_idx');
        $errors = [];
        $lines  = [];
        $seen   = [];   // 같은 품목은 한 줄만 ( 11-30 ) — 품목 IDX => 줄 번호
        // 출하에서 만든 명세서( 12-01 점검 ) : 출하에 같은 품목이 수주 줄 · 단가가 다른 줄로 둘 있을 수 있어
        //   같은 품목 + 같은 수주 줄 + 같은 단가일 때만 막는다 ( 그대로 저장이 막히던 것 ) · 손으로 만드는 명세서는 그대로 한 줄만
        $fromShipment = $inv && $inv->source !== 'MANUAL';
        foreach (array_values($v['lines']) as $i => $l) {
            $it = !empty($l['item_idx']) ? $items->get($l['item_idx']) : null;
            if (!$it || $it->item_type === Item::TYPE_TOOL) { $errors["lines.{$i}.item_idx"] = ['품목을 고르세요.']; continue; }   // 공구 X ( 11-30 )
            $key = $fromShipment ? $it->item_idx . '|' . ($l['sales_order_line_idx'] ?? '') . '|' . (float) ($l['unit_price'] ?? 0) : $it->item_idx;
            if (isset($seen[$key])) { $errors["lines.{$i}.item_idx"] = ["같은 품목이 {$seen[$key]}번째에 있습니다. 하나로 합치세요."]; continue; }
            $seen[$key] = $i + 1;
            $so = !empty($l['sales_order_line_idx']) ? $soLines->get($l['sales_order_line_idx']) : null;
            $lines[] = [
                'item_idx'   => $it->item_idx,
                'sales_order_line_idx' => $so && (int) $so->item_idx === (int) $it->item_idx && (int) $so->order?->partner_idx === (int) $v['partner_idx'] ? $so->sales_order_line_idx : null,
                'item_code'  => $it->item_code,
                'item_name'  => $it->item_name,
                'item_spec'  => $it->spec,
                'unit'       => $it->spec_unit,
                'qty'        => (float) $l['qty'],
                'unit_price' => (float) ($l['unit_price'] ?? 0),
                'remark'     => $l['remark'] ?? null,
            ];
        }
        if ($errors) throw ValidationException::withMessages($errors);
        if (!$lines) throw ValidationException::withMessages(['lines' => ['품목을 하나 이상 넣으세요.']]);

        $inv = $inv ?? new Invoice(['source' => 'MANUAL', 'status' => 'ACTIVE']);
        // 받는 쪽 주소 · 전화를 비우면 거래처 첫 출고지 → 거래처 값
        $partner = Partner::find($v['partner_idx']);
        $site    = $this->firstSites([(int) $v['partner_idx']])[(int) $v['partner_idx']] ?? null;
        $addr    = trim((string) ($v['receiver_address'] ?? '')) ?: ($site?->address ?: $partner?->address);
        $tel     = trim((string) ($v['receiver_tel'] ?? '')) ?: ($site?->tel ?: $partner?->tel);
        return DB::transaction(fn () => $this->store($inv, [
            'partner_idx' => (int) $v['partner_idx'], 'trade_date' => $v['trade_date'], 'vat' => $v['vat'],
            'receiver_address' => $addr, 'receiver_tel' => $tel, 'remark' => $v['remark'] ?? null,
            'lines' => $lines,
        ]));
    }

    public function delete(Invoice $inv): void {
        if ($inv->source !== 'MANUAL') {
            throw ValidationException::withMessages(['invoice' => ["{$inv->invoice_no} 는 출하에서 만든 명세서라 지울 수 없습니다. ( 출하를 취소하면 함께 취소됩니다 )"]]);
        }
        $inv->delete();   // 줄은 cascade
    }

    // 머리 + 줄 저장 · 금액 다시 계산 ( 번호는 처음만 )
    private function store(Invoice $inv, array $v): Invoice {
        $sum = ['supply' => 0.0, 'tax' => 0.0];
        $rows = [];
        foreach (array_values($v['lines']) as $i => $l) {
            [$supply, $tax] = $this->amounts((float) $l['qty'], (float) $l['unit_price'], $v['vat']);
            $sum['supply'] += $supply; $sum['tax'] += $tax;
            $rows[] = [
                'line_no' => $i + 1, 'item_idx' => $l['item_idx'] ?: null, 'sales_order_line_idx' => $l['sales_order_line_idx'] ?? null, 'item_code' => $l['item_code'] ? mb_substr($l['item_code'], 0, 50) : null,
                'item_name' => mb_substr($l['item_name'], 0, 200), 'item_spec' => $l['item_spec'] ? mb_substr($l['item_spec'], 0, 100) : null,
                'unit' => $l['unit'] ? mb_substr($l['unit'], 0, 20) : null, 'qty' => $l['qty'], 'unit_price' => $l['unit_price'],
                'supply' => $supply, 'tax' => $tax, 'remark' => isset($l['remark']) && $l['remark'] !== '' ? mb_substr($l['remark'], 0, 200) : null,
            ];
        }
        if (!$inv->exists) {
            $inv->invoice_no = \MesCore\Support\DocNumber::next(self::NO_PREFIX . '-' . date('ymd', strtotime($v['trade_date'])) . '-', 'invoice', 'invoice_no');
        }
        $inv->fill([
            'partner_idx' => $v['partner_idx'], 'trade_date' => $v['trade_date'], 'vat' => $v['vat'],
            'receiver_address' => $v['receiver_address'] ? mb_substr($v['receiver_address'], 0, 200) : null,
            'receiver_tel' => $v['receiver_tel'] ? mb_substr($v['receiver_tel'], 0, 50) : null,
            'remark' => $v['remark'] ?? null,
            'supply' => $sum['supply'], 'tax' => $sum['tax'], 'total' => $sum['supply'] + $sum['tax'],
        ])->save();
        InvoiceLine::where('invoice_idx', $inv->invoice_idx)->delete();
        foreach ($rows as $r) InvoiceLine::create($r + ['invoice_idx' => $inv->invoice_idx]);
        return $inv->fresh(['lines', 'partner']);
    }

    // ---- 인쇄 ----

    /** 명세서 한 장의 인쇄 데이터 ( InvoicePreview · InvoiceSheet 가 쓰는 모양 ) */
    public function doc(Invoice $inv): array {
        $inv->loadMissing(['partner', 'lines']);
        $lines = $inv->lines->values()->map(fn (InvoiceLine $l, $i) => [
            'no'         => $i + 1,
            'item_name'  => trim($l->item_name . ($l->item_spec ? " ( {$l->item_spec} )" : '')),
            'item_code'  => $l->item_code,
            'qty'        => (float) $l->qty,
            'unit'       => $l->unit,
            'unit_price' => (float) $l->unit_price,
            'supply'     => (float) $l->supply,
            'tax'        => (float) $l->tax,
            'remark'     => $l->remark ?? '',
            '_date'      => $inv->trade_date?->toDateString(),
        ])->all();
        return [
            'invoice_idx' => $inv->invoice_idx,
            'partner_idx' => $inv->partner_idx,
            'doc_no'      => $inv->invoice_no,
            'doc_nos'     => [$inv->invoice_no],
            'date'        => $inv->trade_date?->toDateString(),
            'remark'      => $inv->remark,
            'vat'         => $inv->vat,
            'supplier'    => [
                'name'     => $this->policy->get('company.name'),
                'biz_no'   => $this->policy->get('company.biz_no'),
                'ceo_name' => $this->policy->get('company.ceo_name'),
                'address'  => $this->policy->get('company.address'),
                'tel'      => $this->policy->get('company.tel'),
                'fax'      => $this->policy->get('company.fax'),
            ],
            'receiver'    => [
                'name'     => $inv->partner?->partner_name,
                'biz_no'   => $inv->partner?->biz_no,
                'ceo_name' => $inv->partner?->ceo_name,
                'address'  => $inv->receiver_address,
                'tel'      => $inv->receiver_tel,
            ],
            'lines'       => array_map(function ($l) { unset($l['_date']); return $l; }, $lines),
            '_lines'      => $lines,   // 합치기용 ( 거래일자 포함 )
            'supply'      => (float) $inv->supply,
            'tax'         => (float) $inv->tax,
            'total'       => (float) $inv->total,
        ];
    }

    /**
     * 같은 고객사 합치기 — 인쇄 때만 · 저장하지 않는다
     *   고객사마다 한 문서 : 같은 품목 · 단가 · 거래일자 줄은 한 줄로 · 거래일자 = 가장 늦은 날 · 비고 = 「 / 」 · 금액 = 줄마다 계산한 것의 합
     * @param array[] $docs doc() 결과
     */
    public function merge(array $docs): array {
        return collect($docs)->groupBy('partner_idx')->map(function ($group) {
            $first = $group->first();
            $lines = $this->combineLines($group->flatMap(fn ($d) => $d['_lines'])->values()->all());
            return array_merge($first, [
                'invoice_idx' => null,
                'doc_no'      => $group->count() > 1 ? "{$first['doc_no']} 외 " . ($group->count() - 1) . '건' : $first['doc_no'],
                'doc_nos'     => $group->pluck('doc_no')->all(),
                'date'        => $group->pluck('date')->filter()->max(),
                'remark'      => $group->pluck('remark')->filter()->unique()->implode(' / '),
                'lines'       => $lines,
                'supply'      => $group->sum('supply'),
                'tax'         => $group->sum('tax'),
                'total'       => $group->sum('total'),
            ]);
        })->values()->all();
    }

    // 같은 품목 · 같은 단가 · 같은 거래일자의 줄을 한 줄로 — 수량 · 공급가액 · 세액 합 · 비고 「 / 」 · 순서 = 품번 → 거래일자 → 처음 나온 순서
    private function combineLines(array $lines): array {
        $rows = collect($lines)->values()->map(fn ($l, $i) => $l + ['_i' => $i]);
        return $rows->groupBy(fn ($l) => $l['item_code'] . '|' . $l['item_name'] . '|' . number_format((float) $l['unit_price'], 6, '.', '') . '|' . ($l['_date'] ?? ''))
            ->map(fn ($g) => array_merge($g->first(), [
                'qty'    => round((float) $g->sum('qty'), 6),
                'supply' => $g->sum('supply'),
                'tax'    => $g->sum('tax'),
                'remark' => $g->pluck('remark')->map(fn ($r) => trim((string) $r))->filter()->unique()->implode(' / '),
            ]))
            ->sort(fn ($a, $b) => [(string) $a['item_code'], (string) $a['_date'], $a['_i']] <=> [(string) $b['item_code'], (string) $b['_date'], $b['_i']])
            ->values()
            ->map(function ($l, $i) {
                unset($l['_date'], $l['_i']);
                return ['no' => $i + 1] + $l;
            })->all();
    }

    // ---- 금액 ----

    /** @return array{0: float, 1: float} 공급가액 · 세액 ( 원 단위 ) — $vat 없으면 정책 */
    public function amounts(float $qty, float $price, ?string $vat = null): array {
        $amount = $qty * $price;
        switch ($vat ?? $this->defaultVat()) {
            case 'INCLUDED':
                $total  = $this->won($amount);
                $supply = $this->won($total / 1.1);
                return [$supply, $total - $supply];
            case 'EXEMPT':
                return [$this->won($amount), 0.0];
            default:
                $supply = $this->won($amount);
                return [$supply, $this->won($supply * 0.1)];
        }
    }

    public function rounding(): string {
        return $this->policy->get('invoice.rounding') ?: 'FLOOR';
    }

    private function won(float $v): float {
        return $this->rounding() === 'ROUND' ? (float) Money::round($v, 0) : floor($v + 1e-9);   // 반올림은 십진수로 ( 28.4999… → 29 · 12-30 )
    }
}
