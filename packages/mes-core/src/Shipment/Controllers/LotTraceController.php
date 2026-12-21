<?php

namespace MesCore\Shipment\Controllers;

use MesCore\Http\Controller;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Basic\Services\PolicyService;
use MesCore\Stock\Models\Lot;
use MesCore\Stock\Models\StockTxn;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * LOT 관리 ( 7006 ) — LOT 추적 · 조회 전용 · docs/LOT추적-설계.md §7 ( 2차 화면 )
 *   목록   : materials ( 정추적 — 자재 LOT ) · products ( 역추적 — 생산 LOT + 출하 LOT · 구분 kind · 11-12 ) — 서버 페이징
 *   흐름도 : graph( dir, lot_idx ) — 전체 그래프 { rootId, nodes, edges } 한 번에 · 단계 상한 10 · 노드 상한 300 ( 넘치면 "외 N건" 노드 ) · 이미 그린 노드는 선만 잇고 다시 펼치지 않는다
 *     정추적 ( forward )  : 자재 LOT → 제품 LOT → ( 반제품이면 다음 제품 LOT … ) → 출하 · 재고 · 잔재 LOT ( 11-20 : 작업지시 카드 없이 LOT → LOT )
 *     역추적 ( backward ) : ( 출하 → ) 제품 LOT → 투입 자재 · 반제품 LOT → … → 입고( 공급처 ) · 잔재의 원 LOT
 *     부적합품 재작업 ( 12-21 ) : 불량 LOT → 재작업 지시가 만든 제품 LOT ( 불량품은 재고에 없어 투입 연결이 없다 — nonconform_action REWORK 로 잇는다 · 선 글자 「재작업」 )
 *       공정 중간에서 난 불량( 실적마다 LOT 의 공정 LOT )은 정추적 요약 보기에 그 LOT 가 안 나오므로 공정 LOT 보기 · 역추적에서 보인다
 *     현물수정 ( 12-09 ) : 원래 LOT → 현물 LOT( parent_lot_idx · 현물 입고 ) → 현물수정 지시에 자재로 투입 → 수정 LOT — 따로 잇지 않고 잔재 · 자재 투입 연결 그대로
 *     process = 공정 LOT 보기 : 자재 LOT → 공정 LOT → 제품 LOT ( 실적마다 LOT 인 지시 )
 *     선의 source 가 위 ( 화면이 dagre TB 로 위에서 아래 배치 )
 *   아래 패널 : history( LOT 원장 ) · ops( 작업지시 공정 ) — 노드를 누를 때 부른다
 *   연결 : work_order_run_input( 실적 × 투입 LOT ) · wo_stock( 지시 × 자재 LOT — 지시마다 LOT · 실적 연결이 없을 때 ) · work_order.lot_idx( 지시 = 제품 LOT ) · shipment_pick( 출하 LOT ) · stock_txn_line( 입고 ) · lot.parent_lot_idx( 잔재 )
 *   배지 : 공정 불량( defect PROCESS · SUBCON — 지시 공정 ) · 입고 불량( defect INCOMING — 자재 LOT · 입고 줄 · 11-10 )
 *     입고 불량은 재고에 안 잡혀 원장에 없다 → 목록 '입고 불량' 열 · 노드 배지 · [이력]에 '수입검사 불합격' 줄( 잔량 계산에는 안 넣음 )
 */
class LotTraceController extends Controller {
    use \MesCore\Support\FormatsQty;   // str() · num() ( 코드 검사 C-1 )
    use RespondsWithList, SearchesKeyword;

    const MAX_DEPTH = 10;
    const MAX_NODES = 300;

    const MATERIAL_SORTABLE = ['lot_no', 'item_code', 'partner_name', 'in_date', 'in_qty', 'stock_qty', 'wo_count', 'defect_qty', 'item_name' => 'i.item_name', 'item_spec' => 'i.spec'];
    const PRODUCT_SORTABLE  = ['lot_no', 'item_code', 'wo_no', 'made_date', 'made_qty', 'stock_qty', 'shipped_qty', 'defect_qty', 'kind', 'shipment_no', 'customer_name', 'product_lot_no', 'item_name', 'item_spec'];

    public function __construct(private PolicyService $policy) {}

    protected function listTieBreaker(): ?string {
        return 't.lot_idx';
    }

    public function formData() {
        return response()->json(['lot_enabled' => (bool) $this->policy->get('feature.lot')]);
    }

    // ---- 목록 ----

    // 정추적 목록 — 자재 LOT ( 구매 입고 · 잔재 ) · 기간 = 입고일 ( 검사대기면 등록일 )
    public function materials(Request $request) {
        $v = $this->validateList($request);
        $inDate = 'DATE(COALESCE(t.in_at, t.create_datetime))';
        $query = Lot::query()->from('lot as t')
            ->join('item as i', 'i.item_idx', '=', 't.item_idx')
            ->leftJoin('partner as pt', 'pt.partner_idx', '=', 't.partner_idx')
            ->whereIn('t.source', ['PURCHASE', 'LEFTOVER'])
            ->select(['t.lot_idx', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('t') . ' as lot_no'), 't.external_lot_no', 't.heat_no', 't.source', 'i.item_code', 'i.item_name', 'i.spec as item_spec', 'i.spec_unit', 'pt.partner_name'])
            ->selectRaw("{$inDate} as in_date")
            ->selectRaw("(SELECT COALESCE(SUM(g.qty_delta), 0) FROM stock_ledger g WHERE g.lot_idx = t.lot_idx AND g.txn_type = 'IN_PURCHASE') as in_qty")
            ->selectRaw('(SELECT COALESCE(SUM(b.qty), 0) FROM stock_balance b WHERE b.lot_idx = t.lot_idx) as stock_qty')
            ->selectRaw('(SELECT COUNT(DISTINCT ws.work_order_idx) FROM wo_stock ws WHERE ws.lot_idx = t.lot_idx) as wo_count')
            // 입고 불량 = 수입검사 불합격 ( defect INCOMING — 그 LOT · 취소 제외 ) — 재고에 안 잡혀 원장에는 없다
            ->selectRaw("(SELECT COALESCE(SUM(d.qty), 0) FROM defect d WHERE d.lot_idx = t.lot_idx AND d.insp_type = 'INCOMING' AND d.is_canceled = 'N') as defect_qty")
            ->orderByDesc('t.lot_idx');
        $this->applyPeriod($query, $inDate, $v);
        $this->applyKeyword($query, $v['keyword'] ?? null, [
            'lot_no'    => fn ($q, $kw) => $q->where(fn ($w) => \MesCore\Stock\Models\Lot::whereNoLike($w, $kw, 't')->orWhere('t.external_lot_no', 'like', $kw)->orWhere('t.heat_no', 'like', $kw)),
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'partner'   => fn ($q, $kw) => $q->where('pt.partner_name', 'like', $kw),
        ]);
        return $this->listResponse($request, $query, self::MATERIAL_SORTABLE, 'rows', fn ($r) => [
            'lot_idx'         => (int) $r->lot_idx,
            'lot_no'          => $r->lot_no,
            'external_lot_no' => $r->external_lot_no,
            'heat_no'         => $r->heat_no,
            'is_leftover'     => $r->source === 'LEFTOVER',
            'item_code'       => $r->item_code,
            'item_name'       => $r->item_name,
            'item_spec'       => $r->item_spec,
            'spec_unit'       => $r->spec_unit,
            'partner_name'    => $r->partner_name,
            'in_date'         => $r->in_date,
            'in_qty'          => (float) $r->in_qty,
            'stock_qty'       => (float) $r->stock_qty,
            'wo_count'        => (int) $r->wo_count,
            'defect_qty'      => (float) $r->defect_qty,
        ]);
    }

    // 역추적 목록 — 생산 LOT( 진행 · 완료 지시의 제품 LOT ) + 출하 LOT( 완료 출하에 나간 LOT — 출하 줄마다 · 11-12 )
    //   kind : PROD 생산 · SHIP 출하 — 같은 LOT 가 생산 줄 하나 + 나간 출하 줄마다 한 줄씩 나온다
    //   출하 줄의 LOT( lot_no ) = 출하 LOT 번호( 출하번호-줄 · 예 SH-261111-001-1 ) · 그 제품 LOT 는 product_lot_no · 추적은 그 제품 LOT( lot_idx )부터
    //   기간 = 생산일( 생산 입고 전이면 지시 등록일 ) / 출하일 · 일자 · 수량 열은 줄에 따라 생산 · 출하
    public function products(Request $request) {
        $v = $this->validateList($request);
        $kw = $v['keyword'] ?? null;

        // 생산 LOT
        $madeDate = 'DATE(COALESCE(t.in_at, t.create_datetime))';
        $prod = DB::table('lot as t')
            ->join('item as i', 'i.item_idx', '=', 't.item_idx')
            ->joinSub($this->lotWoQuery(), 'lw', 'lw.lot_idx', '=', 't.lot_idx')
            ->join('work_order as wo', 'wo.work_order_idx', '=', 'lw.work_order_idx')
            ->where('t.source', 'PRODUCTION')->whereIn('wo.status', ['RUN', 'DONE'])
            ->select(['t.lot_idx', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('t') . ' as lot_no'), 'i.item_code', 'i.item_name', 'i.item_kind', 'i.spec as item_spec', 'i.spec_unit', 'wo.work_order_idx', 'wo.wo_no', 'wo.status as wo_status'])
            ->selectRaw("'PROD' as kind, NULL as shipment_line_idx, NULL as shipment_no, NULL as customer_name, NULL as product_lot_no")
            ->selectRaw("{$madeDate} as made_date")
            ->selectRaw('COALESCE(t.in_at, t.create_datetime) as sort_at')   // 기본 정렬용 일시 ( 생산 )
            ->selectRaw("(SELECT COALESCE(SUM(g.qty_delta), 0) FROM stock_ledger g WHERE g.lot_idx = t.lot_idx AND g.txn_type = 'IN_PRODUCTION') as made_qty")
            ->selectRaw('(SELECT COALESCE(SUM(b.qty), 0) FROM stock_balance b WHERE b.lot_idx = t.lot_idx) as stock_qty')
            ->selectRaw("(SELECT COALESCE(SUM(pk.qty), 0) FROM shipment_pick pk JOIN shipment_line sl ON sl.shipment_line_idx = pk.shipment_line_idx JOIN shipment s ON s.shipment_idx = sl.shipment_idx WHERE pk.lot_idx = t.lot_idx AND s.status = 'DONE') as shipped_qty")
            ->selectRaw("(SELECT COALESCE(SUM(d.qty), 0) FROM defect d JOIN work_order_op op ON op.work_order_op_idx = d.work_order_op_idx WHERE op.work_order_idx = wo.work_order_idx AND d.is_canceled = 'N' AND d.insp_type IN ('PROCESS', 'SUBCON')) as defect_qty");
        $this->applyPeriod($prod, $madeDate, $v);
        $this->applyKeyword($prod, $kw, [
            'lot_no'    => fn ($q, $kw) => \MesCore\Stock\Models\Lot::whereNoLike($q, $kw, 't'),
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'wo_no'     => fn ($q, $kw) => $q->where('wo.wo_no', 'like', $kw),
            // 출하번호 ( 완료 출하에 이 LOT 가 나간 것 — 흐름도 맨 위 출하와 같은 기준 · 11-12 )
            'shipment_no' => fn ($q, $kw) => $q->whereExists(fn ($e) => $e->from('shipment_pick as pk')
                ->join('shipment_line as sl', 'sl.shipment_line_idx', '=', 'pk.shipment_line_idx')->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
                ->whereColumn('pk.lot_idx', 't.lot_idx')->where('s.status', 'DONE')->where('s.shipment_no', 'like', $kw)),
            'partner'   => fn ($q, $kw) => $q->whereRaw('1 = 0'),   // 고객사는 출하 줄만
        ]);

        // 출하 LOT ( 완료 출하 · 출하 줄마다 한 줄 — 11-20 : 전에는 출하 줄 × 제품 LOT 라 LOT 2개를 엮어 내보내면 2줄이었다 )
        //   제품 LOT · 작업지시는 겹침 없이 쉼표로 · lot_idx = 첫 제품 LOT ( 행 키 · 흐름도는 출하 줄로 연다 ) — 열 순서는 생산 LOT 와 같게 ( UNION )
        $shipDate = 'DATE(s.shipped_at)';
        $ship = DB::table('shipment_pick as pk')
            ->join('shipment_line as sl', 'sl.shipment_line_idx', '=', 'pk.shipment_line_idx')
            ->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->join('lot as t', 't.lot_idx', '=', 'pk.lot_idx')
            ->join('item as i', 'i.item_idx', '=', 't.item_idx')
            ->leftJoin('partner as c', 'c.partner_idx', '=', 's.partner_idx')
            ->leftJoinSub($this->lotWoQuery(), 'lw', 'lw.lot_idx', '=', 't.lot_idx')
            ->leftJoin('work_order as wo', 'wo.work_order_idx', '=', 'lw.work_order_idx')
            ->where('s.status', 'DONE')
            ->groupBy('i.item_code', 'i.item_name', 'i.item_kind', 'i.spec', 'i.spec_unit',
                'sl.shipment_line_idx', 's.shipment_no', 'sl.line_no', 'c.partner_name', 's.shipped_at')
            ->selectRaw('MIN(t.lot_idx) as lot_idx')
            ->selectRaw("CONCAT(s.shipment_no, '-', sl.line_no) as lot_no")   // 출하 LOT 번호
            ->addSelect(['i.item_code', 'i.item_name', 'i.item_kind', 'i.spec as item_spec', 'i.spec_unit'])
            ->selectRaw('MIN(wo.work_order_idx) as work_order_idx')
            ->selectRaw("GROUP_CONCAT(DISTINCT wo.wo_no ORDER BY wo.wo_no SEPARATOR ', ') as wo_no")
            ->selectRaw('MIN(wo.status) as wo_status')
            ->selectRaw("'SHIP' as kind, sl.shipment_line_idx, CONCAT(s.shipment_no, '-', sl.line_no) as shipment_no, c.partner_name as customer_name")
            ->selectRaw("GROUP_CONCAT(DISTINCT " . \MesCore\Stock\Models\Lot::showSql('t') . " ORDER BY t.lot_no SEPARATOR ', ') as product_lot_no")
            ->selectRaw("{$shipDate} as made_date")
            ->selectRaw('s.shipped_at as sort_at')   // 기본 정렬용 일시 ( 출하 )
            ->selectRaw('SUM(pk.qty) as made_qty')
            // 현재고 = 그 줄로 나간 제품 LOT 들의 지금 재고 합
            ->selectRaw('(SELECT COALESCE(SUM(b.qty), 0) FROM stock_balance b WHERE b.lot_idx IN (SELECT pk2.lot_idx FROM shipment_pick pk2 WHERE pk2.shipment_line_idx = sl.shipment_line_idx)) as stock_qty')
            ->selectRaw('SUM(pk.qty) as shipped_qty')
            ->selectRaw('0 as defect_qty');
        $this->applyPeriod($ship, $shipDate, $v);
        $this->applyKeyword($ship, $kw, [
            // 제품 LOT · 지시번호는 「그 출하 줄에 있는지」로 거른다 ( 묶기 전에 거르면 줄의 다른 LOT 가 빠진다 · 11-20 )
            'lot_no'      => fn ($q, $kw) => $q->where(fn ($w) => $w->orWhereRaw("CONCAT(s.shipment_no, '-', sl.line_no) like ?", [$kw])
                ->orWhereIn('sl.shipment_line_idx', fn ($e) => $e->from('shipment_pick as p3')->join('lot as l3', 'l3.lot_idx', '=', 'p3.lot_idx')
                    ->where(fn ($w3) => $w3->where('l3.lot_no', 'like', $kw)->orWhere('l3.lot_title', 'like', $kw))->select('p3.shipment_line_idx'))),   // 출하 LOT 번호 · 제품 LOT
            'item_code'   => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name'   => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'wo_no'       => fn ($q, $kw) => $q->whereIn('sl.shipment_line_idx', fn ($e) => $e->from('shipment_pick as p3')
                ->joinSub($this->lotWoQuery(), 'lw3', 'lw3.lot_idx', '=', 'p3.lot_idx')->join('work_order as w3', 'w3.work_order_idx', '=', 'lw3.work_order_idx')
                ->where('w3.wo_no', 'like', $kw)->select('p3.shipment_line_idx')),
            'shipment_no' => fn ($q, $kw) => $q->where('s.shipment_no', 'like', $kw),
            'partner'     => fn ($q, $kw) => $q->where('c.partner_name', 'like', $kw),
        ]);

        // 합쳐서 ( 바깥 별칭 t — 정렬 · 페이징은 여기서 ) · 기본 = 최근에 일어난 것부터 ( 생산 일시 · 출하 일시 )
        //   11-12 : 전에는 일자만 보고 같은 날이면 생산 줄을 위에 뒀다 — 출하가 생산보다 나중이므로 출하 줄이 위여야 한다
        //   일시가 같으면 출하 → 생산 · 그다음 나중에 만든 LOT
        $query = DB::query()->fromSub($prod->unionAll($ship), 't')
            ->orderByDesc('t.sort_at')->orderByDesc('t.kind')->orderByDesc('t.lot_idx')->orderByDesc('t.shipment_line_idx');

        return $this->listResponse($request, $query, self::PRODUCT_SORTABLE, 'rows', fn ($r) => [
            'row_key'        => $r->kind === 'SHIP' ? "S{$r->shipment_line_idx}" : "P{$r->lot_idx}",
            'kind'           => $r->kind,   // PROD 생산 · SHIP 출하
            'lot_idx'        => (int) $r->lot_idx,
            'lot_no'         => $r->lot_no,
            'item_code'      => $r->item_code,
            'item_name'      => $r->item_name,
            'is_semi'        => $r->item_kind === 'SEMI',
            'item_spec'      => $r->item_spec,
            'spec_unit'      => $r->spec_unit,
            'work_order_idx' => $r->work_order_idx !== null ? (int) $r->work_order_idx : null,
            'wo_no'          => $r->wo_no,
            'wo_status'      => $r->wo_status,
            'shipment_no'    => $r->shipment_no,
            'shipment_line_idx' => $r->shipment_line_idx !== null ? (int) $r->shipment_line_idx : null,
            'product_lot_no' => $r->product_lot_no,   // 출하 줄 : 나간 제품 LOT ( 여럿이면 쉼표 )
            'customer_name'  => $r->customer_name,
            'made_date'      => $r->made_date,      // 생산일 / 출하일
            'made_qty'       => (float) $r->made_qty,   // 생산량 / 출하량
            'stock_qty'      => (float) $r->stock_qty,
            'shipped_qty'    => (float) $r->shipped_qty,
            'defect_qty'     => (float) $r->defect_qty,
        ]);
    }

    private function validateList(Request $request): array {
        return $request->validate([
            'from'         => 'nullable|date_format:Y-m-d',
            'to'           => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'      => 'nullable|string|max:100',
            'search_field' => 'nullable|string|max:30',
        ], [], ['from' => '시작일', 'to' => '종료일']);
    }

    private function applyPeriod($query, string $dateExpr, array $v): void {
        if (!empty($v['from'])) $query->whereRaw("{$dateExpr} >= ?", [$v['from']]);
        if (!empty($v['to']))   $query->whereRaw("{$dateExpr} <= ?", [$v['to']]);
    }

    // ---- 흐름도 ----

    // LOT → LOT 직접 연결 ( 11-20 ) — 작업지시 카드를 거치지 않는다 ( 같은 지시의 LOT 가 한 카드로 합쳐져 어느 자재가 어느 LOT 로 갔는지 섞였다 )
    //   짝 : 실적 투입 연결( work_order_run_input ) — 실적마다 LOT( RUN 방식 ) / 지시 출고( wo_stock ) — 지시마다 LOT( WO 방식 · 그 지시 LOT 하나뿐이라 같은 뜻 )
    //   실적에 투입 연결이 없으면 그 지시에 출고된 자재를 그 지시의 제품 LOT 에 잇고 선에 '연결 없음'
    //   process = 공정 LOT 보기 : 끄면 자재 LOT → 제품 LOT / 켜면 자재 LOT → 공정 LOT → 제품 LOT
    private bool  $showProcess = false;
    private array $runMeta = [];   // lot_idx → 실적 정보( 실적 LOT 면 ) / null

    // 노드 키 : L{lot} · W{지시}( 출고만 되고 아직 만든 LOT 가 없는 지시 — 정추적 끝 ) · S{출하 줄} · R{입고 줄} · K{lot}( 재고 ) · X{부모 키}( 외 N건 )
    public function graph(Request $request) {
        $v = $request->validate([
            'dir' => 'required|in:forward,backward', 'lot_idx' => 'required_without:shipment_line_idx|nullable|integer',
            'shipment_line_idx' => 'nullable|integer',   // 출하 LOT ( 11-20 ) — 그 출하 줄로 나간 제품 LOT 전부에서 시작 ( 역추적만 )
            'process' => 'nullable|boolean',
        ]);
        $forward  = $v['dir'] === 'forward';
        $shipLine = !$forward && !empty($v['shipment_line_idx']) ? (int) $v['shipment_line_idx'] : null;
        if ($shipLine) {
            // 출하 줄 하나에 제품 LOT 여럿 ( 나눠 생산한 것을 한 번에 출하 ) — 모두 시작점
            $roots = DB::table('shipment_pick')->where('shipment_line_idx', $shipLine)->distinct()->orderBy('lot_idx')->pluck('lot_idx')->map(fn ($x) => (int) $x)->all();
            abort_unless($roots, 404, '출하 LOT 를 찾을 수 없습니다.');
        } else {
            $roots = [(int) $v['lot_idx']];
            abort_unless(DB::table('lot')->where('lot_idx', $roots[0])->exists(), 404, 'LOT 를 찾을 수 없습니다.');
        }
        $this->showProcess = $request->boolean('process');

        $rootKey  = $shipLine ? "S{$shipLine}" : "L{$roots[0]}";
        $depth    = array_fill_keys(array_map(fn ($x) => "L{$x}", $roots), 0);   // 키 → 단계 ( 그린 노드 · 그린 순서 )
        $edges    = [];
        $drawn    = [];                // "부모>자식" → true ( 같은 선 두 번 금지 )
        $more     = [];                // 부모 키 → 접은 수
        $stockOf  = [];                // 재고 노드 lot → [ 창고, 수량 ] …
        $frontier = array_keys($depth);
        $addEdge  = function (string $s, string $t, string $label, bool $dashed = false) use (&$edges, &$drawn) {
            if ($s === $t || isset($drawn["{$s}>{$t}"])) return;
            $drawn["{$s}>{$t}"] = true;
            $edges[] = ['source' => $s, 'target' => $t, 'label' => $label, 'dashed' => $dashed];
        };

        while ($frontier) {
            $children = $forward ? $this->forwardChildren($frontier, $stockOf) : $this->backwardChildren($frontier);
            $next = [];
            foreach ($frontier as $parent) {
                foreach ($children[$parent] ?? [] as $c) {
                    [$child, $label] = $c;
                    $dashed = !empty($c[2]);                // 실적 연결 없이 지시 출고로 이은 선
                    if (isset($depth[$child])) {           // 이미 그린 노드 — 선만 ( 합류 · 순환 )
                        $addEdge($parent, $child, $label, $dashed);
                        continue;
                    }
                    if ($depth[$parent] + 1 > self::MAX_DEPTH || count($depth) >= self::MAX_NODES) {
                        $more[$parent] = ($more[$parent] ?? 0) + 1;
                        continue;
                    }
                    $depth[$child] = $depth[$parent] + 1;
                    $addEdge($parent, $child, $label, $dashed);
                    if ($child[0] === 'L') $next[] = $child;   // 펼칠 수 있는 것만 ( LOT )
                }
            }
            $frontier = $next;
        }

        // 역추적 : 고른 LOT 가 직접 나간 출하( 완료 )를 맨 위에 — 출하 → 제품 LOT → 자재 ( 11-12 · 펼치지 않는다 )
        //   출하 LOT 로 열었으면 그 출하 줄만 ( 그 줄 → 제품 LOT 마다 선 · 11-20 )
        if (!$forward) {
            $ships = [];
            foreach ($this->shipmentsOf($roots) as $r) {
                if ($shipLine && (int) $r->shipment_line_idx !== $shipLine) continue;
                $ships["S{$r->shipment_line_idx}"] = 0;
                $addEdge("S{$r->shipment_line_idx}", "L{$r->lot_idx}", '');
            }
            $depth = $ships + $depth;
        }

        $nodes = $this->hydrate(array_keys($depth), $stockOf);
        foreach ($more as $parent => $n) {
            $key = "X{$parent}";
            $nodes[] = ['id' => $key, 'kind' => 'MORE', 'title' => "외 {$n}건", 'item' => '',
                'sub' => $depth[$parent] + 1 > self::MAX_DEPTH ? '단계 상한 ' . self::MAX_DEPTH . ' 을 넘음' : '노드 상한 ' . self::MAX_NODES . ' 을 넘음', 'qty' => ''];
            $edges[] = ['source' => $parent, 'target' => $key, 'label' => ''];
        }
        // 공정 LOT 보기 토글을 낼지 — 그린 제품 LOT 중 중간 공정 LOT 를 거친 것이 있으면 ( 없으면 눌러도 달라지는 것이 없다 )
        $hasProcess = $this->showProcess || $this->hasProcessLots(array_column(array_filter($nodes, fn ($n) => ($n['kind'] ?? '') === 'PRODUCT'), 'lot_idx'));
        return response()->json(['rootId' => $rootKey, 'nodes' => $nodes, 'edges' => $edges, 'truncated' => (bool) $more, 'has_process' => $hasProcess]);
    }

    /** 정추적 한 단계 — @return array<string, list<array{0:string,1:string}>> 부모 키 → [ 자식 키, 선 글자 ] … */
    private function forwardChildren(array $keys, array &$stockOf): array {
        [$lots] = $this->splitKeys($keys);
        $out = [];
        if (!$lots) return $out;

        // 실적 투입 연결 : 이 LOT 를 투입받은 실적 LOT ( 지시별 )
        $linked = [];   // lot → [ 지시 → true ]
        $links  = $this->inputsFrom($lots);
        foreach ($links as $r) $linked[(int) $r->from_lot][(int) $r->work_order_idx] = true;
        if ($this->showProcess) {
            foreach ($links as $r) $out["L{$r->from_lot}"][] = ["L{$r->to_lot}", $this->linkLabel($r)];
        } else {
            // 요약 : 연결을 따라 그 지시 안에서 닿는 제품 LOT ( 중간 공정 LOT 는 건너뛴다 )
            foreach ($linked as $from => $wos) {
                foreach (array_keys($wos) as $wo) {
                    $reach = array_keys($this->reachForward($wo, [$from]));
                    $prod  = array_keys(array_filter($this->runMetaOf($reach), fn ($m) => $m && $m->source === 'PRODUCTION'));
                    $label = $this->qtyLabel($this->usedIn($wo, $from), count($prod));
                    foreach ($prod as $lot) $out["L{$from}"][] = ["L{$lot}", $label];
                }
            }
        }

        // 지시 출고 : 지시마다 LOT( WO 방식 ) → 그 지시 LOT · 실적마다 LOT 인데 이 LOT 연결이 없으면 → 그 지시 제품 LOT 전부( 연결 없음 )
        //   만든 LOT 가 아직 없으면 지시 노드에서 끝
        $issued = DB::table('wo_stock as ws')->join('work_order as wo', 'wo.work_order_idx', '=', 'ws.work_order_idx')
            ->whereIn('ws.lot_idx', $lots)->where('wo.status', '!=', 'CANCELED')
            ->groupBy('ws.lot_idx', 'ws.work_order_idx', 'wo.lot_mode', 'wo.lot_idx')->orderBy('ws.work_order_idx')
            ->selectRaw('ws.lot_idx, ws.work_order_idx, wo.lot_mode, wo.lot_idx as wo_lot, SUM(ws.issued_qty) as issued, SUM(ws.consumed_qty) as consumed')->get();
        $runWos = $issued->filter(fn ($r) => $r->lot_mode === 'RUN' && !isset($linked[(int) $r->lot_idx][(int) $r->work_order_idx]))->pluck('work_order_idx')->unique()->all();
        $madeBy = $runWos ? DB::query()->fromSub($this->lotWoQuery(), 'lw')->whereIn('work_order_idx', $runWos)->orderBy('lot_idx')->get()->groupBy('work_order_idx') : collect();
        foreach ($issued as $r) {
            $q = (float) $r->consumed > 0 ? (float) $r->consumed : (float) $r->issued;
            if ($r->lot_mode !== 'RUN') {
                $label = $this->qtyLabel($q, 1);
                $out["L{$r->lot_idx}"][] = $r->wo_lot ? ["L{$r->wo_lot}", $label] : ["W{$r->work_order_idx}", $label];
                continue;
            }
            if (isset($linked[(int) $r->lot_idx][(int) $r->work_order_idx])) continue;   // 실적 연결로 이미 이었다
            // 그 지시 제품 LOT 중 투입 연결이 없는 것만 ( 연결이 있는 LOT 는 짝이 따로 있다 )
            $made = ($madeBy[$r->work_order_idx] ?? collect())->pluck('lot_idx')->filter(fn ($lot) => !$this->reachBackward([(int) $lot]));
            if ($made->isEmpty()) {
                $out["L{$r->lot_idx}"][] = ["W{$r->work_order_idx}", $this->qtyLabel($q, 1)];
                continue;
            }
            foreach ($made as $lot) $out["L{$r->lot_idx}"][] = ["L{$lot}", $this->qtyLabel($q, $made->count()), true];
        }

        // 출하 ( 완료 )
        foreach ($this->shipmentsOf($lots) as $r) {
            $out["L{$r->lot_idx}"][] = ["S{$r->shipment_line_idx}", ''];
        }
        // 잔재 LOT · LOT 전환으로 생긴 LOT ( 11-25 )
        foreach (DB::table('lot')->whereIn('parent_lot_idx', $lots)->orderBy('lot_idx')->get(['lot_idx', 'parent_lot_idx']) as $r) {
            $out["L{$r->parent_lot_idx}"][] = ["L{$r->lot_idx}", ''];
        }
        // 부적합품 재작업 ( 12-21 ) — 불량 LOT → 재작업 지시의 제품 LOT ( 아직 없으면 지시 노드 )
        $rw = $this->reworkLinks('defect', $lots);
        $rwMade = $rw->isNotEmpty() ? DB::query()->fromSub($this->lotWoQuery(), 'lw')->whereIn('work_order_idx', $rw->pluck('work_order_idx')->unique())->get()->groupBy('work_order_idx') : collect();
        foreach ($rw as $r) {
            $made = $rwMade[$r->work_order_idx] ?? collect();
            if ($made->isEmpty()) { $out["L{$r->defect_lot}"][] = ["W{$r->work_order_idx}", '재작업']; continue; }
            foreach ($made as $m) $out["L{$r->defect_lot}"][] = ["L{$m->lot_idx}", '재작업'];
        }
        // LOT 합치기 ( 11-25 · 재고조정 ) — 원 LOT → 합친 LOT
        foreach ($this->mergeLinks($lots, 'from') as $r) {
            $out["L{$r->from_lot}"][] = ["L{$r->to_lot}", $this->qtyLabel((float) $r->qty, 1)];
        }
        // 남은 재고
        foreach (DB::table('stock_balance as b')->join('warehouse as w', 'w.warehouse_idx', '=', 'b.warehouse_idx')->whereIn('b.lot_idx', $lots)
            ->where('b.qty', '!=', 0)->orderBy('w.warehouse_name')->get(['b.lot_idx', 'w.warehouse_name', 'b.qty']) as $r) {
            $stockOf[$r->lot_idx][] = [$r->warehouse_name, (float) $r->qty];
        }
        foreach ($lots as $lot) {
            if (!empty($stockOf[$lot])) {
                $out["L{$lot}"][] = ["K{$lot}", ''];
            }
        }
        return $out;
    }

    /** LOT 가 나간 출하 줄 ( 완료 출하만 ) — lot_idx · shipment_line_idx · qty */
    private function shipmentsOf(array $lots): Collection {
        return DB::table('shipment_pick as pk')->join('shipment_line as l', 'l.shipment_line_idx', '=', 'pk.shipment_line_idx')
            ->join('shipment as s', 's.shipment_idx', '=', 'l.shipment_idx')->where('s.status', 'DONE')->whereIn('pk.lot_idx', $lots)
            ->groupBy('pk.lot_idx', 'pk.shipment_line_idx')->selectRaw('pk.lot_idx, pk.shipment_line_idx, SUM(pk.qty) as qty')->orderBy('pk.shipment_line_idx')->get();
    }

    /** 역추적 한 단계 */
    private function backwardChildren(array $keys): array {
        [$lots] = $this->splitKeys($keys);
        $out = [];
        if (!$lots) return $out;

        // 지시마다 LOT( WO 방식 ) : 그 지시 LOT ← 지시에 출고된 LOT 전부
        $woLot = DB::table('work_order')->whereIn('lot_idx', $lots)->where('status', '!=', 'CANCELED')->pluck('work_order_idx', 'lot_idx');
        $runs  = array_filter($this->runMetaOf($lots));   // 실적 LOT ( 제품 · 공정 )
        $wos   = array_values(array_unique(array_merge($woLot->values()->map(fn ($x) => (int) $x)->all(), array_map(fn ($m) => (int) $m->work_order_idx, $runs))));
        $stock = $wos ? DB::table('wo_stock')->whereIn('work_order_idx', $wos)->where('lot_idx', '>', 0)->groupBy('work_order_idx', 'lot_idx')
            ->selectRaw('work_order_idx, lot_idx, SUM(issued_qty) as issued, SUM(consumed_qty) as consumed')->orderBy('lot_idx')->get()->groupBy('work_order_idx') : collect();
        // 지시 출고 전부 → 이 LOT ( dashed = 실적 연결이 없어 지시 출고로 이음 · shared = 그 출고를 나눠 가진 제품 LOT 수 )
        $issuedTo = function (int $lot, int $wo, bool $dashed = false, int $shared = 1) use (&$out, $stock) {
            foreach ($stock[$wo] ?? [] as $r) {
                $q = (float) $r->consumed > 0 ? (float) $r->consumed : (float) $r->issued;
                $out["L{$lot}"][] = ["L{$r->lot_idx}", $this->qtyLabel($q, $shared), $dashed];
            }
        };
        foreach ($woLot as $lot => $wo) {
            if (!isset($runs[$lot])) $issuedTo((int) $lot, (int) $wo);
        }

        // 실적마다 LOT( RUN 방식 ) : 실적 투입 연결 — 공정 LOT 보기면 한 단계씩 · 아니면 공정 LOT 를 건너 자재 LOT 까지
        //   연결이 하나도 없으면 그 지시 출고 전부( 연결 없음 )
        if ($this->showProcess) {
            $inputs = $this->inputsOf(array_keys($runs))->groupBy('to_lot');
            foreach ($runs as $lot => $m) {
                $in = $inputs[$lot] ?? collect();
                if ($in->isEmpty()) { $issuedTo($lot, (int) $m->work_order_idx, true, $this->unlinkedCount((int) $m->work_order_idx)); continue; }
                foreach ($in as $r) {
                    $r->work_order_idx = $m->work_order_idx;
                    $out["L{$lot}"][] = ["L{$r->from_lot}", $this->linkLabel($r)];
                }
            }
        } else {
            foreach ($runs as $lot => $m) {
                $reach = $this->reachBackward([$lot]);
                $wo    = (int) $m->work_order_idx;
                if (!$reach) { $issuedTo($lot, $wo, true, $this->unlinkedCount($wo)); continue; }
                foreach (array_keys($reach) as $from) $out["L{$lot}"][] = ["L{$from}", $this->qtyLabel($this->usedIn($wo, $from), $this->sharedCount($wo, $from))];
            }
        }

        // 구매 LOT → 입고 줄
        foreach (DB::table('stock_txn_line as l')->join('stock_txn as x', 'x.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->where('x.txn_type', 'IN_PURCHASE')->where('x.status', '!=', 'CANCELED')->whereIn('l.lot_idx', $lots)->orderBy('l.stock_txn_line_idx')
            ->get(['l.lot_idx', 'l.stock_txn_line_idx', 'l.qty']) as $r) {
            $out["L{$r->lot_idx}"][] = ["R{$r->stock_txn_line_idx}", ''];
        }
        // 잔재 · LOT 전환 → 원 LOT
        foreach (DB::table('lot')->whereIn('lot_idx', $lots)->where('parent_lot_idx', '>', 0)->get(['lot_idx', 'parent_lot_idx']) as $r) {
            $out["L{$r->lot_idx}"][] = ["L{$r->parent_lot_idx}", ''];
        }
        // LOT 합치기 → 원 LOT ( 11-25 )
        foreach ($this->mergeLinks($lots, 'to') as $r) {
            $out["L{$r->to_lot}"][] = ["L{$r->from_lot}", $this->qtyLabel((float) $r->qty, 1)];
        }
        // 부적합품 재작업 → 불량 LOT ( 12-21 )
        $made = DB::query()->fromSub($this->lotWoQuery(), 'lw')->whereIn('lot_idx', $lots)->get();
        if ($made->isNotEmpty()) {
            $byWo = $this->reworkLinks('wo', $made->pluck('work_order_idx')->unique()->all())->groupBy('work_order_idx');
            foreach ($made as $m) {
                foreach ($byWo[$m->work_order_idx] ?? [] as $r) $out["L{$m->lot_idx}"][] = ["L{$r->defect_lot}", '재작업'];
            }
        }
        return $out;
    }

    // 부적합품 재작업 연결 ( 살아 있는 처리 · 불량 LOT 가 있는 것 ) — $by : defect = 불량 LOT 들 / wo = 재작업 지시들 → defect_lot · work_order_idx
    private function reworkLinks(string $by, array $ids): Collection {
        if (!$ids) return collect();
        return \MesCore\Quality\Services\NonconformService::live()->join('defect as d', 'd.defect_idx', '=', 'a.defect_idx')
            ->where('a.action', 'REWORK')->where('d.lot_idx', '>', 0)->whereNotNull('a.work_order_idx')
            ->whereIn($by === 'defect' ? 'd.lot_idx' : 'a.work_order_idx', $ids)
            ->distinct()->orderBy('a.work_order_idx')->get(['d.lot_idx as defect_lot', 'a.work_order_idx']);
    }

    // LOT 합치기 ( 재고조정 LOT 전환 중 기존 LOT 로 옮긴 것 · 취소 제외 ) — from_lot → to_lot · 옮긴 수량 합
    //   $side : from = 이 LOT 들에서 나간 것 / to = 이 LOT 들로 들어온 것
    private function mergeLinks(array $lots, string $side): Collection {
        if (!$lots) return collect();
        return DB::table('stock_txn_line as a')
            ->join('stock_txn as t', 't.stock_txn_idx', '=', 'a.stock_txn_idx')
            ->join('stock_txn_line as b', fn ($j) => $j->on('b.stock_txn_idx', '=', 'a.stock_txn_idx')->where('b.pass_qty', '>', 0))
            ->join('lot as tl', 'tl.lot_idx', '=', 'b.lot_idx')
            ->where('t.txn_type', 'LOT_CHANGE')->where('t.status', '!=', 'CANCELED')->where('a.pass_qty', '<', 0)
            ->where(fn ($w) => $w->whereNull('tl.parent_lot_idx')->orWhereColumn('tl.parent_lot_idx', '!=', 'a.lot_idx'))   // 새 LOT 는 위( parent ) 에서
            ->whereIn($side === 'from' ? 'a.lot_idx' : 'b.lot_idx', $lots)
            ->groupBy('a.lot_idx', 'b.lot_idx')
            ->selectRaw('a.lot_idx as from_lot, b.lot_idx as to_lot, SUM(b.pass_qty) as qty')->get();
    }

    // ---- 공정 LOT 연결 ( work_order_run_input · 해제 · 취소 실적 제외 ) ----


    // 이 LOT 들을 투입받은 실적 LOT — from_lot → to_lot · 그 지시 ( $wo 를 주면 그 지시 안만 )
    private function inputsFrom(array $lots, ?int $wo = null): Collection {
        if (!$lots) return collect();
        return DB::table('work_order_run_input as x')->join('work_order_op_run as r', 'r.run_idx', '=', 'x.run_idx')
            ->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r.work_order_op_idx')
            ->where('x.is_canceled', 'N')->where('r.is_canceled', 'N')->whereNotNull('r.lot_idx')->whereIn('x.lot_idx', $lots)
            ->when($wo, fn ($q) => $q->where('op.work_order_idx', $wo))
            ->groupBy('x.lot_idx', 'r.lot_idx', 'op.work_order_idx', 'x.input_type')->orderBy('r.lot_idx')
            ->selectRaw('x.lot_idx as from_lot, r.lot_idx as to_lot, op.work_order_idx, x.input_type, SUM(x.qty) as qty')->get();
    }

    // 이 실적 LOT 들에 투입된 LOT — to_lot ← from_lot
    private function inputsOf(array $lots): Collection {
        if (!$lots) return collect();
        return DB::table('work_order_run_input as x')->join('work_order_op_run as r', 'r.run_idx', '=', 'x.run_idx')
            ->where('x.is_canceled', 'N')->where('r.is_canceled', 'N')->whereIn('r.lot_idx', $lots)
            ->groupBy('r.lot_idx', 'x.lot_idx', 'x.input_type')->orderBy('x.lot_idx')
            ->selectRaw('r.lot_idx as to_lot, x.lot_idx as from_lot, x.input_type, SUM(x.qty) as qty')->get();
    }

    // 들어온 LOT 에서 연결을 따라 닿는 그 지시의 실적 LOT 전부 → [ lot → true ]
    private function reachForward(int $wo, array $start): array {
        $seen = [];
        $front = $start;
        for ($i = 0; $front && $i < 50; $i++) {
            $next = [];
            foreach ($this->inputsFrom($front, $wo) as $r) {
                if (!isset($seen[$r->to_lot])) { $seen[$r->to_lot] = true; $next[] = (int) $r->to_lot; }
            }
            $front = $next;
        }
        return $seen;
    }

    // 실적 LOT 에서 연결을 거슬러 닿는 투입 LOT 전부( 앞 공정 LOT 는 계속 거슬러 · 자재 LOT 는 멈춤 ) → [ 자재 lot → true ]
    private function reachBackward(array $start): array {
        $materials = [];
        $seen  = array_fill_keys($start, true);
        $front = $start;
        for ($i = 0; $front && $i < 50; $i++) {
            $next = [];
            foreach ($this->inputsOf($front) as $r) {
                if ($r->input_type === 'RUN') {
                    if (!isset($seen[$r->from_lot])) { $seen[$r->from_lot] = true; $next[] = (int) $r->from_lot; }
                } else {
                    $materials[(int) $r->from_lot] = true;
                }
            }
            $front = $next;
        }
        return $materials;
    }

    // 이 제품 LOT 들 중 중간 공정 LOT( 앞 공정 실적 )를 거쳐 만든 것이 있나
    private function hasProcessLots(array $lots): bool {
        return $lots && DB::table('work_order_run_input as x')->join('work_order_op_run as r', 'r.run_idx', '=', 'x.run_idx')
            ->where('x.is_canceled', 'N')->where('r.is_canceled', 'N')->where('x.input_type', 'RUN')->whereIn('r.lot_idx', $lots)->exists();
    }

    // 실적 LOT 정보 ( 공정 · 실적 · 작업자 · 지시 ) — 실적 LOT 가 아니면 없음
    private function runMetaOf(array $lots): array {
        $need = array_values(array_filter($lots, fn ($l) => !array_key_exists($l, $this->runMeta)));
        if ($need) {
            foreach ($need as $l) $this->runMeta[$l] = null;
            foreach (DB::table('work_order_op_run as r')->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r.work_order_op_idx')
                ->join('process as p', 'p.process_idx', '=', 'op.process_idx')->join('lot as l', 'l.lot_idx', '=', 'r.lot_idx')
                ->leftJoin('account_member as u', 'u.account_idx', '=', 'r.operator_idx')
                ->whereIn('r.lot_idx', $need)->where('r.is_canceled', 'N')
                ->get(['r.lot_idx', 'r.run_idx', 'r.qty', 'r.worked_at', 'op.work_order_idx', 'op.seq', 'p.process_name', 'p.system_key', 'l.source', 'u.user_name', 'u.user_id']) as $r) {
                $this->runMeta[(int) $r->lot_idx] = $r;
            }
        }
        return array_intersect_key($this->runMeta, array_flip($lots));
    }

    // ---- 투입 수량 ( 선 글자 · 11-20 ) ----
    //   자재 LOT 의 출고는 지시 단위( wo_stock )라 실적마다 몇 개인지는 없다 → 그 지시에서 그 LOT 를 쓴 수량
    //   한 지시 안에서 그 자재 LOT 를 제품 LOT 여럿이 나눠 썼으면 「( n LOT 합 )」 — 나눈 수량은 모른다

    private array $woUse   = [];   // 지시 → [ lot → 사용( 없으면 출고 ) ]
    private array $woShare = [];   // 지시 → [ 자재 lot → 그 LOT 를 쓴 제품 LOT 수 ]

    private function qtyLabel(float $qty, int $shared = 1): string {
        if ($qty <= 0.000001) return '';
        return '투입 ' . $this->num($qty) . ($shared > 1 ? " ( {$shared} LOT 합 )" : '');
    }

    // 실적 투입 연결 한 줄 — 앞 공정 LOT 는 연결 수량 · 자재 LOT 는 지시 사용 수량
    private function linkLabel(object $r): string {
        if ($r->input_type === 'RUN') return $this->qtyLabel((float) $r->qty);
        $wo = (int) $r->work_order_idx;
        return $this->qtyLabel($this->usedIn($wo, (int) $r->from_lot), $this->directCount($wo, (int) $r->from_lot));
    }

    private function usedIn(int $wo, int $lot): float {
        if (!isset($this->woUse[$wo])) {
            $this->woUse[$wo] = DB::table('wo_stock')->where('work_order_idx', $wo)->groupBy('lot_idx')
                ->selectRaw('lot_idx, SUM(issued_qty) as issued, SUM(consumed_qty) as consumed')->get()
                ->mapWithKeys(fn ($r) => [(int) $r->lot_idx => (float) $r->consumed > 0 ? (float) $r->consumed : (float) $r->issued])->all();
        }
        return $this->woUse[$wo][$lot] ?? 0.0;
    }

    // 그 지시 제품 LOT 중 이 자재 LOT 까지 거슬러 닿는 것의 수 ( 요약 보기 )
    private function sharedCount(int $wo, int $lot): int {
        if (!isset($this->woShare[$wo])) {
            $map = [];
            foreach (DB::query()->fromSub($this->lotWoQuery(), 'lw')->where('work_order_idx', $wo)->pluck('lot_idx') as $p) {
                foreach (array_keys($this->reachBackward([(int) $p])) as $m) $map[$m] = ($map[$m] ?? 0) + 1;
            }
            $this->woShare[$wo] = $map;
        }
        return max(1, $this->woShare[$wo][$lot] ?? 1);
    }

    // 그 지시 실적 LOT 중 이 LOT 를 바로 투입받은 것의 수 ( 공정 LOT 보기 )
    private function directCount(int $wo, int $lot): int {
        return max(1, DB::table('work_order_run_input as x')->join('work_order_op_run as r', 'r.run_idx', '=', 'x.run_idx')
            ->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r.work_order_op_idx')
            ->where('op.work_order_idx', $wo)->where('x.lot_idx', $lot)->where('x.is_canceled', 'N')->where('r.is_canceled', 'N')
            ->distinct()->count('r.lot_idx'));
    }

    // 그 지시 제품 LOT 중 투입 연결이 없는 것의 수 ( 지시 출고를 나눠 가진 LOT )
    private function unlinkedCount(int $wo): int {
        return max(1, DB::query()->fromSub($this->lotWoQuery(), 'lw')->where('work_order_idx', $wo)->pluck('lot_idx')
            ->filter(fn ($p) => !$this->reachBackward([(int) $p]))->count());
    }

    private function splitKeys(array $keys): array {
        $lots = $wos = [];
        foreach ($keys as $k) {
            if ($k[0] === 'L') $lots[] = (int) substr($k, 1);
            if ($k[0] === 'W') $wos[]  = (int) substr($k, 1);
        }
        return [$lots, $wos];
    }

    // 제품 LOT ↔ 만든 지시 ( lot_idx · work_order_idx ) — 지시 LOT( WO 방식 ) + 마지막 수량 공정 실적의 제품 LOT( RUN 방식 · lot.source PRODUCTION )
    //   중간 공정 LOT( PROCESS )는 넣지 않는다 — 요약 보기 ( 공정 펼치기는 실적LOT-설계 §10 )
    private function lotWoQuery() {
        return DB::table('work_order')->where('lot_idx', '>', 0)->select('lot_idx', 'work_order_idx')
            ->union(DB::table('work_order_op_run as r')->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r.work_order_op_idx')
                ->join('lot as rl', 'rl.lot_idx', '=', 'r.lot_idx')->where('rl.source', 'PRODUCTION')->where('r.is_canceled', 'N')
                ->select('r.lot_idx', 'op.work_order_idx'));
    }

    /** @return array<int,float> lot → 생산 입고 합 */
    private function producedBy(array $lots): array {
        if (!$lots) return [];
        return DB::table('stock_ledger')->whereIn('lot_idx', $lots)->where('txn_type', 'IN_PRODUCTION')->groupBy('lot_idx')
            ->selectRaw('lot_idx, SUM(qty_delta) as n')->pluck('n', 'lot_idx')->map(fn ($n) => (float) $n)->all();
    }

    // 키 목록 → 화면 노드 ( 화면 노드 모양 : id · kind · title · item · sub · qty · defect + 아래 패널용 lot_idx / work_order_idx )
    private function hydrate(array $keys, array $stockOf): array {
        $ids = ['L' => [], 'W' => [], 'S' => [], 'R' => [], 'K' => []];
        foreach ($keys as $k) $ids[$k[0]][] = (int) substr($k, 1);
        $nodes = [];

        if ($ids['L']) {
            $lots     = $ids['L'];
            $stock    = DB::table('stock_balance')->whereIn('lot_idx', $lots)->groupBy('lot_idx')->selectRaw('lot_idx, SUM(qty) as n')->pluck('n', 'lot_idx');
            $inQty    = DB::table('stock_ledger')->whereIn('lot_idx', $lots)->where('txn_type', 'IN_PURCHASE')->groupBy('lot_idx')->selectRaw('lot_idx, SUM(qty_delta) as n')->pluck('n', 'lot_idx');
            // LOT 기준 나간 수량 ( LOT 를 만든 입고 — 구매 · 생산 · 잔재 — 말고 원장 합 · 반납 · 취소 되돌림은 상쇄 · 이동은 0 · 11-20 ) / 품목 재고 ( 그 품목 모든 LOT · 창고 합 )
            $outQty   = DB::table('stock_ledger')->whereIn('lot_idx', $lots)->whereNotIn('txn_type', ['IN_PURCHASE', 'IN_PRODUCTION', 'IN_LEFTOVER'])
                ->where(fn ($q) => $q->where('txn_type', '!=', 'IN_REPAIR')->orWhere('qty_delta', '<', 0))   // 현물 입고 + 는 LOT 를 만든 입고 ( 12-09 )
                ->groupBy('lot_idx')->selectRaw('lot_idx, -SUM(qty_delta) as n')->pluck('n', 'lot_idx');
            $produced = $this->producedBy($lots);
            $made     = DB::query()->fromSub($this->lotWoQuery(), 'lw')->join('work_order as wo', 'wo.work_order_idx', '=', 'lw.work_order_idx')
                ->whereIn('lw.lot_idx', $lots)->where('wo.status', '!=', 'CANCELED')->get(['lw.lot_idx', 'lw.work_order_idx', 'wo.wo_no'])->keyBy('lot_idx');
            $defects  = $this->defectsByWo($made->pluck('work_order_idx')->all());
            $inDefect = $this->incomingDefectsByLot($lots);
            $rows = DB::table('lot as t')->join('item as i', 'i.item_idx', '=', 't.item_idx')->leftJoin('partner as pt', 'pt.partner_idx', '=', 't.partner_idx')
                ->whereIn('t.lot_idx', $lots)
                ->get(['t.lot_idx', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('t') . ' as lot_no'), 't.external_lot_no', 't.heat_no', 't.source', 't.in_at', 't.item_idx', 'i.item_code', 'i.item_name', 'i.item_kind', 'pt.partner_name'])->keyBy('lot_idx');
            $itemStock = DB::table('stock_balance')->whereIn('item_idx', $rows->pluck('item_idx')->unique()->all())->groupBy('item_idx')->selectRaw('item_idx, SUM(qty) as n')->pluck('n', 'item_idx');
            $runs = $this->runMetaOf($lots);
            foreach ($lots as $lot) {
                $r = $rows[$lot] ?? null;
                if (!$r) continue;
                $run = $runs[$lot] ?? null;
                if ($r->source === 'PROCESS') {
                    // 공정 LOT ( 실적 LOT · 재고 아님 )
                    $who = $run ? ($run->user_name ?: $run->user_id) : '';
                    $nodes["L{$lot}"] = [
                        'id' => "L{$lot}", 'kind' => 'PROCESS', 'title' => $r->lot_no,
                        'item' => $run ? \MesCore\Support\OpSeq::name($run->seq, \MesCore\Support\OpSeq::isRmKey($run->system_key), $run->process_name) : '',
                        'sub'  => $run ? $this->join([substr((string) $run->worked_at, 5, 11), $who]) : '',
                        'qty'  => $run ? '실적 ' . $this->num((float) $run->qty) : '',
                        'lot_idx' => $lot, 'run_idx' => $run ? (int) $run->run_idx : null,
                        'work_order_idx' => $run ? (int) $run->work_order_idx : null,
                    ];
                    continue;
                }
                $isProd = $r->source === 'PRODUCTION';
                $wo     = $made[$lot] ?? null;
                $st     = $this->num((float) ($stock[$lot] ?? 0));
                $date   = $r->in_at ? substr((string) $r->in_at, 5, 5) : '';
                $nodes["L{$lot}"] = [
                    'id' => "L{$lot}", 'kind' => $isProd ? 'PRODUCT' : 'MATERIAL', 'title' => $r->lot_no,
                    'item' => \MesCore\Support\ItemLabel::of($r),
                    'sub'  => $isProd
                        ? $this->join([$wo?->wo_no, $r->item_kind === 'SEMI' ? '반제품' : '', $date ? "생산 {$date}" : '생산 전'])
                        : $this->join([$r->source === 'LEFTOVER' ? '잔재' : '', $r->partner_name, $r->external_lot_no ? "공급처 LOT {$r->external_lot_no}" : '', $r->heat_no ? "Heat {$r->heat_no}" : '', $date ? "입고 {$date}" : '검사대기']),
                    // LOT 기준 : 들어온 수량 · 나간 수량( 자재 = 사용 · 제품 = 출고 ) · LOT 재고 / 품목 재고는 따로 한 줄 ( 11-20 — 품목 재고와 섞여 보였다 )
                    'qty'  => $this->join([
                        $isProd ? '생산 ' . $this->num($produced[$lot] ?? 0) : (isset($inQty[$lot]) ? '입고 ' . $this->num((float) $inQty[$lot]) : ''),
                        (float) ($outQty[$lot] ?? 0) > 0.000001 ? ($isProd ? '출고 ' : '사용 ') . $this->num((float) $outQty[$lot]) : '',
                        "LOT 재고 {$st}",
                    ]),
                    'stock' => '품목 재고 ' . $this->num((float) ($itemStock[$r->item_idx] ?? 0)),
                    // 제품 LOT = 만든 지시의 공정 불량 / 자재 LOT = 수입검사 불합격
                    'defect' => $isProd ? ($wo ? ($defects[$wo->work_order_idx] ?? 0) : 0) : ($inDefect[$lot] ?? 0),
                    'defect_label' => $isProd ? '공정 불량' : '입고 불량',
                    'lot_idx' => $lot, 'work_order_idx' => $wo ? (int) $wo->work_order_idx : null,
                    'run_idx' => $run ? (int) $run->run_idx : null,   // 실적 제품 LOT ( [실적] 탭 )
                ];
            }
        }
        if ($ids['W']) {
            // 출고만 되고 아직 만든 LOT 가 없는 지시 ( 정추적 끝 )
            $defects = $this->defectsByWo($ids['W']);
            foreach (DB::table('work_order as wo')->join('item as i', 'i.item_idx', '=', 'wo.item_idx')->whereIn('wo.work_order_idx', $ids['W'])
                ->get(['wo.work_order_idx', 'wo.wo_no', 'wo.status', 'wo.target_qty', 'wo.start_date', 'wo.due_date', 'i.item_code', 'i.item_name']) as $w) {
                $nodes["W{$w->work_order_idx}"] = [
                    'id' => "W{$w->work_order_idx}", 'kind' => 'WO', 'title' => $w->wo_no, 'item' => \MesCore\Support\ItemLabel::of($w),
                    'sub' => $this->woStatus($w->status) . ' · ' . substr((string) $w->start_date, 5, 5) . ' ~ ' . substr((string) $w->due_date, 5, 5),
                    'qty' => '지시 ' . $this->num((float) $w->target_qty), 'defect' => $defects[$w->work_order_idx] ?? 0, 'defect_label' => '공정 불량',
                    'work_order_idx' => (int) $w->work_order_idx,
                ];
            }
        }
        if ($ids['S']) {
            foreach (DB::table('shipment_line as l')->join('shipment as s', 's.shipment_idx', '=', 'l.shipment_idx')
                ->join('partner as pt', 'pt.partner_idx', '=', 's.partner_idx')
                ->leftJoin('sales_order_line as sol', 'sol.sales_order_line_idx', '=', 'l.sales_order_line_idx')
                ->leftJoin('sales_order as so', 'so.sales_order_idx', '=', 'sol.sales_order_idx')
                ->whereIn('l.shipment_line_idx', $ids['S'])
                ->get(['l.shipment_line_idx', 'l.line_no', 'l.qty', 's.shipment_no', 's.shipped_at', 'pt.partner_name', 'so.customer_po_no', 'so.order_no']) as $r) {
                $nodes["S{$r->shipment_line_idx}"] = [
                    'id' => "S{$r->shipment_line_idx}", 'kind' => 'SHIP', 'title' => "{$r->shipment_no}-{$r->line_no}", 'item' => $r->partner_name,
                    'sub' => $this->join([substr((string) $r->shipped_at, 5, 5), $r->customer_po_no ?: $r->order_no]),
                    'qty' => '출하 ' . $this->num((float) $r->qty),
                ];
            }
        }
        if ($ids['R']) {
            foreach (DB::table('stock_txn_line as l')->join('stock_txn as x', 'x.stock_txn_idx', '=', 'l.stock_txn_idx')
                ->leftJoin('partner as pt', 'pt.partner_idx', '=', 'x.partner_idx')->whereIn('l.stock_txn_line_idx', $ids['R'])
                ->get(['l.stock_txn_line_idx', 'x.txn_no', 'x.occurred_at', 'l.qty', 'l.pass_qty', 'l.fail_qty', 'l.insp_mode', 'l.line_status', 'pt.partner_name']) as $r) {
                $insp = $r->insp_mode === 'NONE' ? '무검사'
                    : ($r->line_status === 'WAIT' ? '검사대기' : '검사 합격 ' . $this->num((float) $r->pass_qty) . ((float) $r->fail_qty > 0 ? ' · 불합격 ' . $this->num((float) $r->fail_qty) : ''));
                $nodes["R{$r->stock_txn_line_idx}"] = [
                    'id' => "R{$r->stock_txn_line_idx}", 'kind' => 'RECEIPT', 'title' => $r->txn_no, 'item' => $r->partner_name,
                    'sub' => $this->join([substr((string) $r->occurred_at, 5, 5), $insp]), 'qty' => '',
                    'defect' => (float) $r->fail_qty, 'defect_label' => '입고 불량',
                ];
            }
        }
        foreach ($ids['K'] as $lot) {
            $parts = $stockOf[$lot] ?? [];
            $nodes["K{$lot}"] = [
                'id' => "K{$lot}", 'kind' => 'STOCK', 'title' => 'LOT 재고',
                'item' => implode(' · ', array_map(fn ($p) => "{$p[0]} " . $this->num($p[1]), $parts)),
                'qty' => $this->num(array_sum(array_column($parts, 1))), 'lot_idx' => $lot,
            ];
        }
        // 그린 순서 그대로
        return array_values(array_filter(array_map(fn ($k) => $nodes[$k] ?? null, $keys)));
    }

    // ---- 아래 패널 ----

    // LOT 이력 ( 원장 — 일시순 )
    public function history(Request $request) {
        $v = $request->validate(['lot_idx' => 'required|integer']);
        // 생산 LOT( 반제품 )가 다음 지시로 나간 출고는 「자재출고」 대신 「다음 지시 투입」 ( 11-20 — 자재 LOT 출고로 헷갈렸다 )
        $isProduct = DB::table('lot')->where('lot_idx', $v['lot_idx'])->value('source') === 'PRODUCTION';
        $rows = DB::table('stock_ledger as g')
            ->join('stock_txn as x', 'x.stock_txn_idx', '=', 'g.stock_txn_idx')
            ->leftJoin('stock_txn_line as l', 'l.stock_txn_line_idx', '=', 'g.stock_txn_line_idx')
            ->leftJoin('work_order as wo', 'wo.work_order_idx', '=', 'l.work_order_idx')
            ->leftJoin('warehouse as w', 'w.warehouse_idx', '=', 'g.warehouse_idx')
            ->leftJoin('partner as pt', 'pt.partner_idx', '=', 'x.partner_idx')
            ->where('g.lot_idx', $v['lot_idx'])
            ->orderBy('g.occurred_at')->orderBy('g.stock_ledger_idx')
            ->get(['g.stock_ledger_idx', 'g.occurred_at', 'g.txn_type', 'g.qty_delta', 'g.reverses_idx', 'x.txn_no', 'w.warehouse_name', 'pt.partner_name', 'wo.wo_no', 'x.remark']);
        $sum = 0.0;
        $ledger = $rows->map(function ($r) use (&$sum, $isProduct) {
            $sum += (float) $r->qty_delta;
            $type = $isProduct && $r->txn_type === 'ISSUE_WO' ? '다음 지시 투입' : (StockTxn::TYPES[$r->txn_type] ?? $r->txn_type);
            return [
                'idx'            => $r->stock_ledger_idx,
                'occurred_at'    => substr((string) $r->occurred_at, 0, 16),
                'type_label'     => $type . ($r->reverses_idx ? ' 취소' : ''),
                'txn_no'         => $r->txn_no,
                'warehouse_name' => $r->warehouse_name,
                'partner_name'   => $r->partner_name,
                'wo_no'          => $r->wo_no,
                'qty'            => (float) $r->qty_delta,
                'balance'        => round($sum, 6),
                'remark'         => $r->remark,
            ];
        });

        // 수입검사 불합격 ( 재고에 안 잡혀 원장에 없다 — 잔량 계산 밖 · 11-10 ) : 유형 · 사유 · 입고번호 · 구매처
        $defects = DB::table('defect as d')
            ->leftJoin('inspection as ins', 'ins.inspection_idx', '=', 'd.inspection_idx')
            ->leftJoin('stock_txn_line as l', fn ($j) => $j->on('l.stock_txn_line_idx', '=', 'ins.ref_idx')->where('ins.ref_type', '=', 'stock_txn_line'))
            ->leftJoin('stock_txn as x', 'x.stock_txn_idx', '=', 'l.stock_txn_idx')
            ->leftJoin('partner as pt', 'pt.partner_idx', '=', 'd.partner_idx')
            ->leftJoin('system_code as c', fn ($j) => $j->on('c.system_code_key', '=', 'd.defect_type_code')->where('c.system_code_group_key', '=', 'DEFECT_TYPE'))
            ->where('d.lot_idx', $v['lot_idx'])->where('d.insp_type', 'INCOMING')->where('d.is_canceled', 'N')
            ->get(['d.defect_idx', 'd.occurred_at', 'd.qty', 'd.reason', 'x.txn_no', 'pt.partner_name', 'c.system_code_name as type_name'])
            ->map(fn ($d) => [
                'idx'            => 'D' . $d->defect_idx,
                'occurred_at'    => substr((string) $d->occurred_at, 0, 16),
                'type_label'     => '수입검사 불합격',
                'txn_no'         => $d->txn_no,
                'warehouse_name' => null,
                'partner_name'   => $d->partner_name,
                'wo_no'          => null,
                'qty'            => (float) $d->qty,
                'balance'        => null,
                'remark'         => trim(($d->type_name ?? '') . ($d->reason ? ' · ' . $d->reason : ''), ' ·'),
                'is_defect'      => true,
            ]);

        return response()->json(['rows' => $ledger->concat($defects)->sortBy('occurred_at')->values()]);
    }

    // 실적 LOT 의 실적 ( [실적] 탭 — 공정 · 작업자 · 일시 · 설비 · 투입 LOT · 받아 간 뒤 공정 )
    public function run(Request $request) {
        $v = $request->validate(['lot_idx' => 'required|integer']);
        $r = DB::table('work_order_op_run as r')->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r.work_order_op_idx')
            ->join('process as p', 'p.process_idx', '=', 'op.process_idx')->join('work_order as wo', 'wo.work_order_idx', '=', 'op.work_order_idx')
            ->leftJoin('account_member as u', 'u.account_idx', '=', 'r.operator_idx')->leftJoin('equipment as e', 'e.equipment_idx', '=', 'r.equipment_idx')
            ->where('r.lot_idx', $v['lot_idx'])->where('r.is_canceled', 'N')
            ->first(['r.run_idx', 'r.qty', 'r.worked_at', 'r.remark', 'op.seq', 'p.process_name', 'p.system_key', 'wo.wo_no', 'u.user_name', 'u.user_id', 'e.equipment_name']);
        if (!$r) return response()->json(['run' => null, 'inputs' => [], 'used_by' => []]);
        $inputs = DB::table('work_order_run_input as x')->join('lot as l', 'l.lot_idx', '=', 'x.lot_idx')->leftJoin('account_member as u', 'u.account_idx', '=', 'x.create_account_idx')
            ->where('x.run_idx', $r->run_idx)->where('x.is_canceled', 'N')->orderBy('x.run_input_idx')
            ->get(['x.input_type', \Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('l') . ' as lot_no'), 'x.qty', 'x.create_datetime', 'u.user_name', 'u.user_id']);
        $usedBy = DB::table('work_order_run_input as x')->join('work_order_op_run as r2', 'r2.run_idx', '=', 'x.run_idx')
            ->join('work_order_op as op', 'op.work_order_op_idx', '=', 'r2.work_order_op_idx')->join('process as p', 'p.process_idx', '=', 'op.process_idx')
            ->join('lot as l', 'l.lot_idx', '=', 'r2.lot_idx')
            ->where('x.lot_idx', $v['lot_idx'])->where('x.is_canceled', 'N')->where('r2.is_canceled', 'N')->orderBy('r2.run_idx')
            ->get([\Illuminate\Support\Facades\DB::raw(\MesCore\Stock\Models\Lot::showSql('l') . ' as lot_no'), 'op.seq', 'p.process_name', 'p.system_key', 'x.qty']);
        return response()->json([
            'run' => [
                'process'   => \MesCore\Support\OpSeq::name($r->seq, \MesCore\Support\OpSeq::isRmKey($r->system_key), $r->process_name), 'wo_no' => $r->wo_no, 'qty' => (float) $r->qty,
                'worked_at' => substr((string) $r->worked_at, 0, 16), 'operator' => $r->user_name ?: $r->user_id, 'equipment' => $r->equipment_name, 'remark' => $r->remark,
            ],
            'inputs'  => $inputs->map(fn ($x) => ['type' => $x->input_type === 'MATERIAL' ? '자재' : ($x->input_type === 'RUN' ? '앞 공정' : '외주'),
                'lot_no' => $x->lot_no, 'qty' => (float) $x->qty, 'by' => $x->user_name ?: $x->user_id, 'at' => substr((string) $x->create_datetime, 0, 16)])->values(),
            'used_by' => $usedBy->map(fn ($x) => ['lot_no' => $x->lot_no, 'process' => \MesCore\Support\OpSeq::name($x->seq, \MesCore\Support\OpSeq::isRmKey($x->system_key), $x->process_name), 'qty' => (float) $x->qty])->values(),
        ]);
    }

    // 작업지시 공정 ( 실적 · 미달 · 외주 · 공정 불량 )
    public function ops(Request $request) {
        $v  = $request->validate(['work_order_idx' => 'required|integer']);
        $wo = DB::table('work_order as wo')->join('item as i', 'i.item_idx', '=', 'wo.item_idx')->where('wo.work_order_idx', $v['work_order_idx'])
            ->first(['wo.work_order_idx', 'wo.wo_no', 'wo.target_qty', 'wo.status', 'i.item_code', 'i.item_name', 'i.spec_unit']);
        if (!$wo) return response()->json(['rows' => []]);
        $defects = DB::table('defect')->where('is_canceled', 'N')->whereIn('insp_type', ['PROCESS', 'SUBCON'])
            ->whereIn('work_order_op_idx', DB::table('work_order_op')->where('work_order_idx', $wo->work_order_idx)->select('work_order_op_idx'))
            ->groupBy('work_order_op_idx')->selectRaw('work_order_op_idx, SUM(qty) as n')->pluck('n', 'work_order_op_idx');
        $subcon = DB::table('subcon_issue as s')->leftJoin('partner as pt', 'pt.partner_idx', '=', 's.partner_idx')
            ->where('s.work_order_idx', $wo->work_order_idx)->where('s.is_canceled', 'N')
            ->groupBy('s.work_order_op_idx', 'pt.partner_name')->selectRaw('s.work_order_op_idx, pt.partner_name, SUM(s.qty) as issued')->get()->groupBy('work_order_op_idx');
        $rows = DB::table('work_order_op as op')->join('process as p', 'p.process_idx', '=', 'op.process_idx')
            ->where('op.work_order_idx', $wo->work_order_idx)->orderBy('op.seq')
            ->get(['op.work_order_op_idx', 'op.seq', 'op.status', 'op.qty', 'op.short_qty', 'p.process_name', 'p.process_type'])
            ->map(fn ($o) => [
                'work_order_op_idx' => $o->work_order_op_idx,
                'process_name'      => $o->process_name,
                'is_subcon'         => $o->process_type === 'SUBCON',
                'status'            => $o->status,
                'status_label'      => $this->woStatus($o->status),
                'qty'               => (float) $o->qty,
                'short_qty'         => $o->short_qty !== null ? (float) $o->short_qty : null,
                'defect_qty'        => (float) ($defects[$o->work_order_op_idx] ?? 0),
                'subcon'            => ($subcon[$o->work_order_op_idx] ?? collect())->map(fn ($s) => "{$s->partner_name} 출고 " . $this->num((float) $s->issued))->implode(' · '),
            ]);
        return response()->json(['work_order' => $wo, 'rows' => $rows->values()]);
    }

    // ---- 도움 ----

    /** @return array<int,float> 자재 LOT → 입고 불량 수량 ( 수입검사 불합격 · 취소 제외 ) */
    private function incomingDefectsByLot(array $lotIdxs): array {
        if (!$lotIdxs) return [];
        return DB::table('defect')->where('is_canceled', 'N')->where('insp_type', 'INCOMING')->whereIn('lot_idx', $lotIdxs)
            ->groupBy('lot_idx')->selectRaw('lot_idx, SUM(qty) as n')->pluck('n', 'lot_idx')->map(fn ($n) => (float) $n)->all();
    }

    /** @return array<int,float> 지시 → 공정 불량 수량 ( 공정검사 · 외주 검사 ) */
    private function defectsByWo(array $woIdxs): array {
        if (!$woIdxs) return [];
        return DB::table('defect as d')->join('work_order_op as op', 'op.work_order_op_idx', '=', 'd.work_order_op_idx')
            ->where('d.is_canceled', 'N')->whereIn('d.insp_type', ['PROCESS', 'SUBCON'])->whereIn('op.work_order_idx', $woIdxs)
            ->groupBy('op.work_order_idx')->selectRaw('op.work_order_idx, SUM(d.qty) as n')->pluck('n', 'work_order_idx')->map(fn ($n) => (float) $n)->all();
    }

    private function join(array $parts): string {
        return implode(' · ', array_filter($parts, fn ($p) => $p !== null && $p !== ''));
    }

    private function woStatus(string $s): string {
        return ['WAIT' => '대기', 'RUN' => '진행', 'DONE' => '완료', 'CANCELED' => '취소'][$s] ?? $s;
    }
}
