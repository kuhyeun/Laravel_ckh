<?php

namespace MesCore\Document\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MesCore\Http\Controller;

/**
 * CAD DATA 관리 ( 11002 ) · NC DATA 관리 ( 11003 ) — 12-01 · 품목별 파일 ( 같은 화면 · 데이터만 다르다 )
 *   items : 제품 품목( 완제품 · 반제품 ) + 그 종류 파일 수 · 마지막 올린 때 — 파일 목록 · 올리기 · 받기 · 삭제는 공용 첨부 API( ref_type item_cad · item_nc )
 *   권한 : 보기 · 받기 = 읽기 / 올리기 = 쓰기 / 삭제 = 삭제 ( CoreServiceProvider 첨부 등록 · 메뉴마다 따로 )
 */
class ItemDataController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;

    public const KINDS = ['CAD' => 'item_cad', 'NC' => 'item_nc'];

    public function cadItems(Request $request) { return $this->items($request, 'CAD'); }
    public function ncItems(Request $request)  { return $this->items($request, 'NC'); }

    private function items(Request $request, string $kind) {
        $v = $request->validate([
            'keyword'    => 'nullable|string|max:100',
            'files_only' => 'nullable|in:0,1',
            'item_kind'  => 'nullable|in:FINISHED,SEMI',
        ]);
        $files = DB::table('attachment')->where('ref_type', self::KINDS[$kind])->groupBy('ref_idx')
            ->selectRaw('ref_idx, COUNT(*) AS n, MAX(create_datetime) AS last_at');
        $rows = DB::table('item as i')
            ->leftJoinSub($files, 'f', 'f.ref_idx', '=', 'i.item_idx')
            ->where('i.item_type', 'PRODUCT')->where('i.is_use', 'Y')
            ->when($v['item_kind'] ?? null, fn ($q, $k) => $q->where('i.item_kind', $k))
            ->when(($v['files_only'] ?? '0') === '1', fn ($q) => $q->where('f.n', '>', 0))
            ->tap(fn ($q) => $this->applyKeyword($q, $v['keyword'] ?? null, [
                'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
                'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
                'spec'      => fn ($q, $kw) => $q->where('i.spec', 'like', $kw),
            ]))
            ->orderBy('i.item_code')
            ->get(['i.item_idx', 'i.item_code', 'i.item_name', 'i.spec', 'i.item_kind', DB::raw('COALESCE(f.n, 0) AS file_count'), 'f.last_at']);

        return response()->json(['rows' => $rows->map(fn ($r) => [
            'item_idx' => (int) $r->item_idx, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'item_spec' => $r->spec,
            'item_kind' => $r->item_kind, 'file_count' => (int) $r->file_count, 'last_at' => $r->last_at ? substr((string) $r->last_at, 0, 16) : null,
        ])->values()]);
    }
}
