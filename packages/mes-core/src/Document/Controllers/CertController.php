<?php

namespace MesCore\Document\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use MesCore\Basic\Models\Attachment;
use MesCore\Http\Controller;
use MesCore\Http\Concerns\RespondsWithList;
use MesCore\Http\Concerns\SearchesKeyword;
use MesCore\Stock\Models\Lot;
use MesCore\Support\OpSeq;

/**
 * 성적서 관리 ( 12-01 · Document/CertManage ) — 첨부 파일( attachment )을 두 갈래로 모아 본다 · 새 테이블 없음
 *   [수주] orders : 수주 목록 + 성적서( CERT ) 수 — 오른쪽 파일은 공용 첨부 API( ref_type sales_order · 수주 첨부 탭과 같은 파일 · 이 화면 권한으로도 올림 )
 *   [LOT]  lots   : 검사 화면에서 올린 파일 ( 조회 · 받기만 )
 *          수입 = 입고 품목( receipt_line → 그 LOT ) · 공정 = 지시 공정( work_order_op → 지시 LOT · 없으면 작업지시 번호 / 실적 LOT 은 검색에만 )
 *          출하 = 출하 품목( shipment_line → 출하 LOT 배정 shipment_pick )
 *   download : [LOT] 탭 받기 — 검사 화면 권한이 없어도 이 화면 읽기 권한으로 ( 검사 · 수주 첨부만 )
 */
class CertController extends Controller {
    use SearchesKeyword, RespondsWithList;

    public const CERT = 'CERT';
    private const INSP_REFS = ['INCOMING' => 'receipt_line', 'PROCESS' => 'work_order_op', 'SHIPPING' => 'shipment_line'];

    // ---- [수주] ----
    public function orders(Request $request) {
        $v = $request->validate([
            'from'       => 'nullable|date_format:Y-m-d',
            'to'         => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'keyword'    => 'nullable|string|max:100',
            'certs_only' => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);
        $files = DB::table('attachment')->where('ref_type', 'sales_order')->where('category_code', self::CERT)->groupBy('ref_idx')
            ->selectRaw('ref_idx, COUNT(*) AS n, MAX(create_datetime) AS last_at');
        $q = DB::table('sales_order as so')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 'so.partner_idx')
            ->leftJoinSub($files, 'f', 'f.ref_idx', '=', 'so.sales_order_idx')
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('so.order_date', '>=', $d))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('so.order_date', '<=', $d))
            ->when(($v['certs_only'] ?? '0') === '1', fn ($q) => $q->where('f.n', '>', 0))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'order_no'       => fn ($q, $kw) => $q->where('so.order_no', 'like', $kw),
                'partner_name'   => fn ($q, $kw) => $q->where('p.partner_name', 'like', $kw),
                'order_name'     => fn ($q, $kw) => $q->where('so.order_name', 'like', $kw),
                'customer_po_no' => fn ($q, $kw) => $q->where('so.customer_po_no', 'like', $kw),
            ]))
            ->orderByDesc('so.order_date')->orderByDesc('so.sales_order_idx')
            ->select(['so.sales_order_idx', 'so.order_no', 'so.order_date', 'so.order_name', 'so.customer_po_no', 'p.partner_name', DB::raw('COALESCE(f.n, 0) AS cert_count'), 'f.last_at']);
        return $this->listResponse($request, $q, ['order_no' => 'so.order_no', 'order_date' => 'so.order_date', 'partner_name' => 'p.partner_name', 'cert_count' => DB::raw('COALESCE(f.n, 0)')], 'rows',
            fn ($r) => [
                'sales_order_idx' => (int) $r->sales_order_idx, 'order_no' => $r->order_no, 'order_date' => $r->order_date ? substr((string) $r->order_date, 0, 10) : null,
                'order_name' => $r->order_name, 'customer_po_no' => $r->customer_po_no, 'partner_name' => $r->partner_name,
                'cert_count' => (int) $r->cert_count, 'last_at' => $r->last_at ? substr((string) $r->last_at, 0, 16) : null,
            ]);
    }

    // ---- [LOT] ----
    public const NO_LOT = '( LOT 없음 )';   // LOT 을 못 찾은 파일 ( 출하 배정 전 등 )

    // 왼쪽 : LOT 목록 ( 12-02 — LOT 하나에 성적서 여럿 · 고르면 오른쪽에 그 LOT 의 파일 ) — 파일이 LOT 여럿에 걸리면 각 LOT 에 다 센다
    public function lotGroups(Request $request) {
        $v = $this->lotFilter($request);
        $groups = [];
        foreach ($this->lotRows($v) as $r) {
            foreach ($r['lots'] ?: [self::NO_LOT] as $lot) {
                $g = $groups[$lot] ??= ['lot_no' => $lot, 'item_code' => $r['item_code'], 'item_name' => $r['item_name'], 'item_spec' => $r['item_spec'],
                                        'insp' => [], 'file_count' => 0, 'last_at' => '', 'partners' => []];
                $g['insp'][$r['insp_type']] = true;
                $g['file_count']++;
                if ($r['created_at'] > $g['last_at']) $g['last_at'] = $r['created_at'];
                if ($r['partner_name']) $g['partners'][$r['partner_name']] = true;
                $groups[$lot] = $g;
            }
        }
        $rows = collect($groups)->map(fn ($g) => [...$g, 'insp' => array_keys($g['insp']), 'partner_text' => implode(', ', array_keys($g['partners']))])
            ->sortByDesc('last_at')->values();
        if (($v['export'] ?? '0') === '1') return response()->json(['rows' => $rows]);
        $per = (int) ($v['perPage'] ?? 50);
        $page = max(1, min((int) ($v['page'] ?? 1), (int) max(1, ceil($rows->count() / $per))));
        return response()->json(['rows' => $rows->forPage($page, $per)->values(), 'total' => $rows->count(), 'page' => $page, 'perPage' => $per]);
    }

    // 오른쪽 · 엑셀 : 파일 줄 — lot_no 를 주면 그 LOT 의 파일만 ( 12-02 )
    public function lots(Request $request) {
        $v = $this->lotFilter($request);
        $rows = $this->lotRows($v);
        if (!empty($v['lot_no'])) {
            $rows = $rows->filter(fn ($r) => $v['lot_no'] === self::NO_LOT ? !$r['lots'] : in_array($v['lot_no'], $r['lots'], true))->values();
        }
        if (($v['export'] ?? '0') === '1' || !empty($v['lot_no'])) return response()->json(['rows' => $rows]);
        $per = (int) ($v['perPage'] ?? 50);
        $page = max(1, min((int) ($v['page'] ?? 1), (int) max(1, ceil($rows->count() / $per))));
        return response()->json(['rows' => $rows->forPage($page, $per)->values(), 'total' => $rows->count(), 'page' => $page, 'perPage' => $per]);
    }

    private function lotFilter(Request $request): array {
        return $request->validate([
            'from'         => 'nullable|date_format:Y-m-d',
            'to'           => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'insp_type'    => ['nullable', Rule::in(array_keys(self::INSP_REFS))],
            'category'     => 'nullable|string|max:30',   // 비우면 전부 · 화면 기본 CERT
            'keyword'      => 'nullable|string|max:100',
            'search_field' => 'nullable|in:lot_no,item_code,item_name,ref_no,file_name',
            'lot_no'       => 'nullable|string|max:100',
            'page'         => 'nullable|integer|min:1',
            'perPage'      => 'nullable|integer|in:20,50,100,200',
            'export'       => 'nullable|in:0,1',
        ], [], ['from' => '시작일', 'to' => '종료일']);
    }

    // 조건에 맞는 파일 줄 ( 검사별로 모아 검색어 · 정렬 )
    private function lotRows(array $v): Collection {
        $types = !empty($v['insp_type']) ? [$v['insp_type']] : array_keys(self::INSP_REFS);
        $rows = collect();
        foreach ($types as $t) $rows = $rows->concat($this->{'rows' . ucfirst(strtolower($t))}($v));

        // 검색어 ( LOT 은 줄마다 여럿이라 여기서 )
        $kw = trim((string) ($v['keyword'] ?? ''));
        if ($kw !== '') {
            $needle = mb_strtolower($kw);
            $has = fn (?string $s) => $s !== null && str_contains(mb_strtolower($s), $needle);
            $field = $v['search_field'] ?? '';
            $lotHit = fn ($r) => collect([...$r['lots'], ...$r['search_lots']])->contains(fn ($l) => $has($l));
            $rows = $rows->filter(fn ($r) => match ($field) {
                'lot_no'    => $lotHit($r),
                'item_code' => $has($r['item_code']),
                'item_name' => $has($r['item_name']),
                'ref_no'    => $has($r['ref_no']),
                'file_name' => $has($r['file_name']),
                default     => $lotHit($r) || $has($r['item_code']) || $has($r['item_name']) || $has($r['ref_no']) || $has($r['file_name']),
            });
        }
        return $rows->sortByDesc(fn ($r) => $r['created_at'] . sprintf('%012d', $r['attachment_idx']))->values()
            ->map(fn ($r) => $r + ['lot_text' => implode(', ', $r['lots'])]);
    }

    public function download(int $attachmentIdx) {
        $a = Attachment::findOrFail($attachmentIdx);
        abort_unless(in_array($a->ref_type, [...array_values(self::INSP_REFS), 'sales_order'], true), 403, 'Permission Denied.');
        $disk = Storage::disk($a->storage_disk);
        abort_unless($disk->exists($a->storage_path), 404, '파일이 없습니다.');
        return $disk->download($a->storage_path, $a->file_name);
    }

    // ---- 검사별 줄 ----

    /** 공통 : 그 ref_type 의 파일 + 기간 · 구분 */
    private function files(string $refType, array $v) {
        return DB::table('attachment as a')->where('a.ref_type', $refType)
            ->leftJoin('account_member as u', 'u.account_idx', '=', 'a.create_account_idx')
            ->when($v['category'] ?? null, fn ($q, $c) => $q->where('a.category_code', $c))
            ->when($v['from'] ?? null, fn ($q, $d) => $q->where('a.create_datetime', '>=', $d . ' 00:00:00'))
            ->when($v['to'] ?? null, fn ($q, $d) => $q->where('a.create_datetime', '<=', $d . ' 23:59:59'));
    }
    // $searchLots : 목록에는 안 보이고 LOT 검색에만 쓰는 번호 ( 공정 — 실적 LOT )
    private function base($r, string $type, array $lots, ?string $refNo, ?string $partner, array $searchLots = []): array {
        return [
            'attachment_idx' => (int) $r->attachment_idx, 'insp_type' => $type, 'lots' => array_values(array_unique(array_filter($lots))),
            'search_lots' => array_values(array_unique(array_filter($searchLots))),
            'item_code' => $r->item_code, 'item_name' => $r->item_name, 'item_spec' => $r->item_spec,
            'ref_no' => $refNo, 'partner_name' => $partner, 'file_name' => $r->file_name, 'file_size' => (int) $r->file_size,
            'category_code' => $r->category_code, 'created_by' => $r->user_name ?: $r->user_id, 'created_at' => substr((string) $r->create_datetime, 0, 16),
        ];
    }
    private const FILE_COLS = ['a.attachment_idx', 'a.file_name', 'a.file_size', 'a.category_code', 'a.create_datetime', 'u.user_name', 'u.user_id', 'it.item_code', 'it.item_name', 'it.spec as item_spec'];

    // 수입 : 입고 품목 → 그 LOT · 입고번호 · 구매처
    private function rowsIncoming(array $v): Collection {
        return $this->files('receipt_line', $v)
            ->join('stock_txn_line as tl', 'tl.stock_txn_line_idx', '=', 'a.ref_idx')
            ->leftJoin('stock_txn as t', 't.stock_txn_idx', '=', 'tl.stock_txn_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 't.partner_idx')
            ->leftJoin('item as it', 'it.item_idx', '=', 'tl.item_idx')
            ->leftJoin('lot as l', 'l.lot_idx', '=', 'tl.lot_idx')
            ->get([...self::FILE_COLS, 't.txn_no', 'p.partner_name', DB::raw(Lot::showSql('l') . ' AS lot_no')])
            ->map(fn ($r) => $this->base($r, 'INCOMING', [$r->lot_no], $r->txn_no, $r->partner_name));
    }

    // 공정 : 지시 공정 → 지시 LOT ( 실적별 LOT 방식이면 그 공정 실적 LOT 들도 ) · 작업지시 · 공정
    private function rowsProcess(array $v): Collection {
        $rows = $this->files('work_order_op', $v)
            ->join('work_order_op as o', 'o.work_order_op_idx', '=', 'a.ref_idx')
            ->join('work_order as w', 'w.work_order_idx', '=', 'o.work_order_idx')
            ->leftJoin('process as pr', 'pr.process_idx', '=', 'o.process_idx')
            ->leftJoin('item as it', 'it.item_idx', '=', 'w.item_idx')
            ->leftJoin('lot as l', 'l.lot_idx', '=', 'w.lot_idx')
            ->get([...self::FILE_COLS, 'a.ref_idx as op_idx', 'w.wo_no', 'w.lot_mode', 'o.seq', 'pr.process_name', 'pr.system_key', DB::raw(Lot::showSql('l') . ' AS lot_no')]);
        $runOps = $rows->where('lot_mode', 'RUN')->pluck('op_idx')->unique()->all();
        $runLots = $runOps ? DB::table('work_order_op_run as r')->join('lot as l', 'l.lot_idx', '=', 'r.lot_idx')
            ->whereIn('r.work_order_op_idx', $runOps)->where('r.is_canceled', 'N')->orderBy('r.run_idx')
            ->get(['r.work_order_op_idx', DB::raw(Lot::showSql('l') . ' AS lot_no')])->groupBy('work_order_op_idx') : collect();
        // 보이는 LOT = 지시 LOT( 없으면 작업지시 번호 ) 하나 · 실적 LOT( WO-…-P020-003 )은 안 보이고 검색에만 ( 12-01 )
        return $rows->map(fn ($r) => $this->base($r, 'PROCESS', [$r->lot_no ?: $r->wo_no],
            trim($r->wo_no . ' · ' . OpSeq::name($r->seq, OpSeq::isRmKey($r->system_key), $r->process_name), ' ·'), null,
            ($runLots[$r->op_idx] ?? collect())->pluck('lot_no')->all()));
    }

    // 출하 : 출하 품목 → 배정 LOT( shipment_pick ) · 출하번호 - 줄 · 고객사
    private function rowsShipping(array $v): Collection {
        $rows = $this->files('shipment_line', $v)
            ->join('shipment_line as sl', 'sl.shipment_line_idx', '=', 'a.ref_idx')
            ->join('shipment as s', 's.shipment_idx', '=', 'sl.shipment_idx')
            ->leftJoin('partner as p', 'p.partner_idx', '=', 's.partner_idx')
            ->leftJoin('item as it', 'it.item_idx', '=', 'sl.item_idx')
            ->get([...self::FILE_COLS, 'a.ref_idx as line_idx', 's.shipment_no', 'sl.line_no', 'p.partner_name']);
        $lineIds = $rows->pluck('line_idx')->unique()->all();
        $picks = $lineIds ? DB::table('shipment_pick as sp')->join('lot as l', 'l.lot_idx', '=', 'sp.lot_idx')->whereIn('sp.shipment_line_idx', $lineIds)
            ->orderBy('sp.shipment_pick_idx')->get(['sp.shipment_line_idx', DB::raw(Lot::showSql('l') . ' AS lot_no')])->groupBy('shipment_line_idx') : collect();
        return $rows->map(fn ($r) => $this->base($r, 'SHIPPING', ($picks[$r->line_idx] ?? collect())->pluck('lot_no')->all(),
            $r->shipment_no ? "{$r->shipment_no} - {$r->line_no}" : null, $r->partner_name));
    }
}
