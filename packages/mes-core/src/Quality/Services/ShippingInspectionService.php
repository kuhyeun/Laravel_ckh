<?php

namespace MesCore\Quality\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Quality\Models\Inspection;
use MesCore\Shipment\Models\ShipmentLine;
use MesCore\Shipment\Services\ShipmentService;

/**
 * 출하검사 ( 6003 · QUA-03 ) — docs/screens/70-품질.md §2 · 60-출하.md §0-1
 *
 *   대상 = 출하대기 줄 중 검사 정책( quality.shipping_inspection — 품목 범위 )이 켜진 줄. 결재를 쓰면 승인된 출하만
 *   판정은 줄 단위 [합격] / [불합격]. 불합격이면 불량 수량( ≤ 출하 수량 ) · 유형 · 상세 → 불량 기록
 *   부분 합격 · 불량 폐기 ( 12-03 ) : 불량 수량은 그 자리에서 재고에서 뺀다( 전표 SCRAP_INSP · 번호 DS… · 검사 IDX 연결 ) — LOT 지정의 아래( 나중 ) 줄부터
 *     출하 줄 수량 · LOT 지정은 합격분으로 줄고, 합격분이 있으면 줄은 PASS( 검사 기록 result = PARTIAL ) → 다시 검사하지 않고 바로 출하처리
 *     전부 불량이면 줄 수량 0 · FAIL — 출하 창에서 그 품목을 지우거나 고친다 ( 전에는 일부 불량이어도 줄 전체가 FAIL · 재고는 그대로였다 )
 *   검사 취소 : 출하 전만 — 검사 기록 · 불량은 취소 표시, 폐기 전표는 되돌리고 줄 수량 · LOT 지정을 되살린 뒤 다시 검사대기
 *   ( 검사 뒤 출하 창에서 줄을 고쳐 저장하면 다시 검사대기 — 그때 폐기는 그대로 남는다 · ShipmentService::save )
 */
class ShippingInspectionService {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )

    public const REF_TYPE   = 'shipment_line';
    public const SCRAP_TYPE = 'SCRAP_INSP';   // 검사 불량 폐기 전표 ( 12-03 )
    public const SCRAP_NO   = 'DS';
    private const EPS       = 0.000001;

    public function __construct(private ShipmentService $shipments, private DefectService $defects, private \MesCore\Stock\Services\StockService $stock) {}

    // 지금 검사할 수 있는 줄인가 ( 출하대기 · 결재 통과 · 검사 대상 )
    public function inspectable(ShipmentLine $line): ?string {
        $s = $line->shipment;
        if ($s->status !== 'WAIT') return '출하대기 상태가 아닙니다.';
        if ($this->shipments->approvalRequired() && $s->approval_status !== 'APPROVED') return '결재 승인 뒤에 검사합니다.';
        if (!$this->shipments->inspectRequired((int) $line->item_idx)) return '출하검사 대상 품목이 아닙니다.';
        return null;
    }

    /**
     * @param array{result:string, fail_qty:?string, defect_type_code:?string, reason:?string, inspector_idx:int, inspected_at:string, remark:?string} $data
     */
    public function complete(ShipmentLine $line, array $data): Inspection {
        $at = Carbon::parse($data['inspected_at']);
        $qty  = (float) $line->qty;
        $fail = $data['result'] === 'FAIL' ? (float) ($data['fail_qty'] ?? $qty) : 0.0;
        if ($data['result'] === 'FAIL' && ($fail <= 0 || $fail > $qty + 0.000001)) {
            throw ValidationException::withMessages(['fail_qty' => ['불량 수량은 0보다 크고 출하 수량( ' . $this->num($qty) . ' ) 이하여야 합니다.']]);
        }
        $this->defects->validateRows($fail, $data);   // 불량 여러 줄 ( 11-12 )

        return DB::transaction(function () use ($line, $data, $fail, $qty, $at) {
            $line = ShipmentLine::with(['shipment', 'picks'])->whereKey($line->shipment_line_idx)->lockForUpdate()->first();
            if ($why = $this->inspectable($line)) {
                throw ValidationException::withMessages(['line' => [$why]]);
            }
            if (in_array($line->inspect_status, ['PASS', 'FAIL'], true)) {
                throw ValidationException::withMessages(['line' => ['이미 검사한 품목입니다. 목록을 새로고침하세요.']]);
            }

            $inspection = Inspection::create([
                'insp_type'     => 'SHIPPING',
                'ref_type'      => self::REF_TYPE,
                'ref_idx'       => $line->shipment_line_idx,
                'mode'          => 'SIMPLE',
                'result'        => $fail <= self::EPS ? 'PASS' : ($fail >= $qty - self::EPS ? 'FAIL' : 'PARTIAL'),   // 일부 불량 = 부분 합격 ( 12-03 )
                'pass_qty'      => (string) ($qty - $fail),
                'fail_qty'      => (string) $fail,
                'inspected_at'  => $at,
                ...InspectionTime::values($data),   // 검사 시작 · 종료 ( 12-17 )
                'inspector_idx' => $data['inspector_idx'],
                'remark'        => $data['remark'] ?? null,
            ]);
            app(InspectionReportService::class)->record($inspection, $data['measure'] ?? null);   // 성적서 ( 11-23 — 설정이 켜졌을 때만 · 측정값 필수 )
            $lots = $line->picks->pluck('lot_idx')->unique();
            $this->defects->recordRows($inspection, [
                'item_idx'          => $line->item_idx,
                'lot_idx'           => $lots->count() === 1 ? (int) $lots->first() : 0,   // LOT 가 여럿이면 줄 단위로만
                'partner_idx'       => $line->shipment->partner_idx,
                'shipment_line_idx' => $line->shipment_line_idx,
                'occurred_at'       => $at,
            ], $fail, $data);
            $sum = $this->defects->summary(\MesCore\Quality\Models\Defect::where('inspection_idx', $inspection->inspection_idx)->get());

            // 불량 폐기 · 합격분으로 줄이기 ( 12-03 )
            $pass = $qty - $fail;
            if ($fail > self::EPS) {
                $this->scrap($line, $fail, $inspection, $at);
                $line->qty = $this->str(max(0, $pass));
            }
            $why = $fail > self::EPS ? (string) ($sum['reason'] ?: $sum['defect_type']) : '';
            $line->fill([
                'inspect_status' => $pass > self::EPS ? 'PASS' : 'FAIL',
                'inspected_by'   => $data['inspector_idx'],
                'inspected_at'   => $at,
                'inspect_remark' => $fail > self::EPS
                    ? mb_substr(($pass > self::EPS ? '부분 합격 · ' : '') . '불량 ' . $this->num($fail) . ' 폐기' . ($why !== '' ? " ( {$why} )" : ''), 0, 200)
                    : ($data['remark'] ?? null),
            ])->save();

            return $inspection;
        });
    }

    public function cancel(ShipmentLine $line): void {
        DB::transaction(function () use ($line) {
            $line = ShipmentLine::with('shipment')->whereKey($line->shipment_line_idx)->lockForUpdate()->first();
            if ($line->shipment->status !== 'WAIT' || !in_array($line->inspect_status, ['PASS', 'FAIL'], true)) {
                throw ValidationException::withMessages(['line' => ['출하 전 검사완료 품목만 취소할 수 있습니다.']]);
            }
            if ($inspection = $this->activeInspection($line)) {
                $this->defects->cancel($inspection);
                $this->unscrap($line, $inspection);   // 폐기 되돌리기 · 줄 수량 · LOT 지정 되살리기 ( 12-03 )
                $inspection->fill(['is_canceled' => 'Y'])->save();
            }
            $line->fill(['inspect_status' => 'WAIT', 'inspected_by' => null, 'inspected_at' => null, 'inspect_remark' => null])->save();
        });
    }

    // 불량 폐기 ( 12-03 ) — LOT 지정의 나중 줄부터 불량 수량만큼 재고에서 빼고 지정을 줄인다 · 전표 하나( SCRAP_INSP )
    private function scrap(ShipmentLine $line, float $fail, Inspection $inspection, Carbon $at): void {
        $left = $fail;
        $txn  = null;
        $no   = 0;
        foreach ($line->picks->sortByDesc('shipment_pick_idx') as $p) {
            if ($left <= self::EPS) break;
            $take = min((float) $p->qty, $left);
            if ($take <= self::EPS) continue;
            $book = $this->stock->balanceQty((int) $p->item_idx, (int) $p->lot_idx, (int) $p->warehouse_idx);
            if ($book + self::EPS < $take) {
                $lot = $p->lot?->lot_no ? "{$p->lot->lot_no} " : '';
                throw ValidationException::withMessages(['fail_qty' => ["{$lot}재고( {$this->num($book)} )가 폐기할 불량 수량( {$this->num($take)} )보다 적습니다. 출하 창에서 LOT 를 다시 지정하세요."]]);
            }
            $txn ??= \MesCore\Stock\Models\StockTxn::create([
                'txn_no'         => $this->stock->nextTxnNo(self::SCRAP_NO, $at),
                'txn_type'       => self::SCRAP_TYPE,
                'occurred_at'    => $at,
                'recorded_at'    => now(),
                'partner_idx'    => $line->shipment->partner_idx,
                'status'         => 'DONE',
                'remark'         => "출하검사 불량 폐기 {$line->shipment->shipment_no}",
                'inspection_idx' => $inspection->inspection_idx,
            ]);
            $tl = \MesCore\Stock\Models\StockTxnLine::create([
                'stock_txn_idx'     => $txn->stock_txn_idx,
                'line_no'           => ++$no,
                'item_idx'          => $p->item_idx,
                'lot_idx'           => $p->lot_idx,
                'warehouse_idx'     => $p->warehouse_idx,
                'qty'               => $this->str($take),
                'book_qty'          => $this->str($book),
                'shipment_line_idx' => $line->shipment_line_idx,
                'line_status'       => 'DONE',
                'pass_qty'          => $this->str(-$take),
                'done_at'           => $at,
                'remark'            => "출하검사 불량 폐기 {$line->shipment->shipment_no}",
            ]);
            $this->stock->post([
                'stock_txn_idx' => $txn->stock_txn_idx, 'stock_txn_line_idx' => $tl->stock_txn_line_idx,
                'item_idx' => $p->item_idx, 'lot_idx' => $p->lot_idx, 'warehouse_idx' => $p->warehouse_idx, 'txn_type' => self::SCRAP_TYPE,
            ], $this->str(-$take), $at);
            $rest = (float) $p->qty - $take;
            $rest > self::EPS ? $p->update(['qty' => $this->str($rest)]) : $p->delete();
            $left -= $take;
        }
    }

    // 폐기 되돌리기 ( 검사 취소 · 12-03 ) — 전표를 역분개 · 취소 표시 · LOT 지정 되살리기 · 줄 수량 = 검사 전 수량
    private function unscrap(ShipmentLine $line, Inspection $inspection): void {
        if ((float) $inspection->fail_qty <= self::EPS) return;
        $txn = \MesCore\Stock\Models\StockTxn::with('lines')->where('txn_type', self::SCRAP_TYPE)
            ->where('inspection_idx', $inspection->inspection_idx)->where('status', 'DONE')->lockForUpdate()->first();
        if ($txn) {
            \MesCore\Stock\Models\StockLedger::where('stock_txn_idx', $txn->stock_txn_idx)->whereNull('reverses_idx')->whereNull('reversed_by_idx')
                ->get()->each(fn ($l) => $this->stock->reverse($l, now()));
            foreach ($txn->lines as $tl) {
                $pick = \MesCore\Shipment\Models\ShipmentPick::where(['shipment_line_idx' => $line->shipment_line_idx, 'lot_idx' => $tl->lot_idx, 'warehouse_idx' => $tl->warehouse_idx])->first();
                $pick ? $pick->update(['qty' => $this->str((float) $pick->qty + (float) $tl->qty)])
                      : \MesCore\Shipment\Models\ShipmentPick::create(['shipment_line_idx' => $line->shipment_line_idx, 'item_idx' => $tl->item_idx, 'lot_idx' => $tl->lot_idx, 'warehouse_idx' => $tl->warehouse_idx, 'qty' => $this->str((float) $tl->qty)]);
                $tl->update(['line_status' => 'CANCELED']);
            }
            $txn->update(['status' => 'CANCELED']);
        }
        $line->qty = $this->str((float) $line->qty + (float) $inspection->fail_qty);
    }

    // 검사일시 수정 ( 11-25 ) — 판정 · 수량은 그대로 · 출하한 뒤에도 ( 기록 일시라 재고와 무관 ) · 줄의 검사일시 · 불량 발생일시를 같이
    public function editDate(ShipmentLine $line, mixed $value, InspectionDateService $dates): void {
        $at = $dates->read($value);
        DB::transaction(function () use ($line, $at, $dates) {
            $line = ShipmentLine::whereKey($line->shipment_line_idx)->lockForUpdate()->first();
            $inspection = $dates->lock($this->activeInspection($line)?->inspection_idx, ['SHIPPING']);
            $dates->move($inspection, $at, ['shipment_line.inspected_at' => $line->inspected_at?->format('Y-m-d H:i:s')]);
            $line->fill(['inspected_at' => $at])->save();
        });
    }

    // 지금 판정의 근거 기록 ( 줄이 PASS / FAIL 일 때만 — 고쳐서 다시 대기가 되면 지난 기록은 보지 않는다 )
    public function activeInspection(ShipmentLine $line): ?Inspection {
        if (!in_array($line->inspect_status, ['PASS', 'FAIL'], true)) return null;
        return Inspection::with(['defects', 'inspector:account_idx,user_id,user_name'])
            ->where('ref_type', self::REF_TYPE)->where('ref_idx', $line->shipment_line_idx)
            ->where('is_canceled', 'N')->latest('inspection_idx')->first();
    }
}
