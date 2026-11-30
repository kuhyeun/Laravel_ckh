<?php

namespace MesCore\Document\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Auth\Models\User;
use MesCore\Basic\Models\Attachment;
use MesCore\Basic\Services\AttachmentService;
use MesCore\Config\Models\Item;
use MesCore\Document\Models\DrawingVersion;
use MesCore\Http\Controller;

/**
 * 도면 버전 관리 ( 11-27 · DATA 관리 > 도면 버전 관리 11001 · Document/DrawingManage )
 *   items    : 제품 품목( 완제품 · 반제품 ) 목록 + 최신 버전( 가장 나중에 등록 ) · 등록일 · 버전 수 · 파일 수
 *   versions : 한 품목의 버전( 최신순 ) + 버전마다 파일 · 다음 자동 번호
 *   save     : 새 버전( 번호 비우면 V1 · V2 … ) · 고치기( 번호 · 비고 ) — 같은 품목 안에서 같은 번호 막음 · 파일은 공용 첨부 API 로 따로 올린다
 *   delete   : 버전과 그 파일을 같이 지운다 ( 삭제 권한 )
 */
class DrawingController extends Controller {
    use \MesCore\Http\Concerns\SearchesKeyword;   // 검색 조건 ( 11-30 )

    public function __construct(private AttachmentService $attachments) {}

    public function items(Request $request) {
        $v = $request->validate(['keyword' => 'nullable|string|max:100', 'search_field' => 'nullable|string|max:30', 'no_drawing' => 'nullable|in:Y,N']);

        $latest = DB::table('drawing_version')->groupBy('item_idx')
            ->selectRaw('item_idx, MAX(drawing_version_idx) as latest_idx, COUNT(*) as version_count');
        $files  = DB::table('attachment as a')->join('drawing_version as dv', 'dv.drawing_version_idx', '=', 'a.ref_idx')
            ->where('a.ref_type', DrawingVersion::REF_TYPE)->groupBy('dv.item_idx')->selectRaw('dv.item_idx, COUNT(*) as file_count');

        $q = DB::table('item as i')
            ->leftJoinSub($latest, 'lv', 'lv.item_idx', '=', 'i.item_idx')
            ->leftJoin('drawing_version as d', 'd.drawing_version_idx', '=', 'lv.latest_idx')
            ->leftJoinSub($files, 'fc', 'fc.item_idx', '=', 'i.item_idx')
            ->where('i.item_type', 'PRODUCT')->where('i.is_use', 'Y');
        $this->applyKeyword($q, $v['keyword'] ?? null, [   // 검색 조건 ( 11-30 · 통합검색 = 전부 )
            'item_code' => fn ($q, $kw) => $q->where('i.item_code', 'like', $kw),
            'item_name' => fn ($q, $kw) => $q->where('i.item_name', 'like', $kw),
            'spec'      => fn ($q, $kw) => $q->where('i.spec', 'like', $kw),
        ]);
        if (($v['no_drawing'] ?? null) === 'Y') $q->whereNull('lv.latest_idx');

        $rows = $q->orderBy('i.item_code')->limit(3000)->get([
            'i.item_idx', 'i.item_code', 'i.item_name', 'i.spec', 'i.item_kind',
            'd.version_no as latest_no', 'd.create_datetime as latest_at',
            DB::raw('COALESCE(lv.version_count, 0) as version_count'), DB::raw('COALESCE(fc.file_count, 0) as file_count'),
        ]);
        $kinds = ['FINISHED' => '완제품', 'SEMI' => '반제품'];

        return response()->json(['rows' => $rows->map(fn ($r) => [
            'item_idx'      => (int) $r->item_idx,
            'item_code'     => $r->item_code,
            'item_name'     => $r->item_name,
            'item_spec'     => $r->spec,
            'item_kind'     => $kinds[$r->item_kind] ?? $r->item_kind,
            'latest_no'     => $r->latest_no,
            'latest_at'     => $r->latest_at ? substr((string) $r->latest_at, 0, 10) : null,
            'version_count' => (int) $r->version_count,
            'file_count'    => (int) $r->file_count,
        ])->values()]);
    }

    public function versions(int $itemIdx) {
        $item = Item::where('item_type', 'PRODUCT')->find($itemIdx) ?? abort(404, '품목을 찾을 수 없습니다.');
        $list = DrawingVersion::where('item_idx', $itemIdx)->orderByDesc('drawing_version_idx')->get();
        $people = User::whereIn('account_idx', $list->pluck('create_account_idx')->merge($list->pluck('update_account_idx'))->filter()->unique())
            ->get(['account_idx', 'user_id', 'user_name'])->keyBy('account_idx');
        $counts = Attachment::where('ref_type', DrawingVersion::REF_TYPE)->whereIn('ref_idx', $list->pluck('drawing_version_idx')->all() ?: [0])
            ->groupBy('ref_idx')->selectRaw('ref_idx, COUNT(*) as n')->pluck('n', 'ref_idx');
        $name = fn ($idx) => $idx ? ($people[$idx]->user_name ?? $people[$idx]->user_id ?? null) : null;

        return response()->json([
            'item'     => ['item_idx' => $item->item_idx, 'item_code' => $item->item_code, 'item_name' => $item->item_name, 'item_spec' => $item->spec],
            'next_no'  => DrawingVersion::nextNo($itemIdx),
            'versions' => $list->values()->map(fn (DrawingVersion $d, $i) => [
                'drawing_version_idx' => $d->drawing_version_idx,
                'version_no'          => $d->version_no,
                'remark'              => $d->remark,
                'is_latest'           => $i === 0,
                'created_at'          => substr((string) $d->create_datetime, 0, 16),
                'created_by'          => $name($d->create_account_idx),
                'updated_at'          => $d->update_account_idx ? substr((string) $d->update_datetime, 0, 16) : null,
                'updated_by'          => $name($d->update_account_idx),
                'file_count'          => (int) ($counts[$d->drawing_version_idx] ?? 0),
            ]),
        ]);
    }

    public function save(Request $request) {
        $v = $request->validate([
            'drawing_version_idx' => 'nullable|integer',
            'item_idx'            => 'required_without:drawing_version_idx|nullable|integer',
            'version_no'          => 'nullable|string|max:30',
            'remark'              => 'nullable|string|max:500',
        ], [], ['version_no' => '버전 번호', 'remark' => '비고']);

        return DB::transaction(function () use ($v) {
            $d = !empty($v['drawing_version_idx']) ? DrawingVersion::lockForUpdate()->find($v['drawing_version_idx']) : null;
            if (!empty($v['drawing_version_idx']) && !$d) abort(404, '버전을 찾을 수 없습니다.');
            $itemIdx = $d ? (int) $d->item_idx : (int) $v['item_idx'];
            if (!$d && !Item::where('item_type', 'PRODUCT')->whereKey($itemIdx)->exists()) {
                throw ValidationException::withMessages(['item_idx' => ['제품 품목을 고르세요.']]);
            }
            DB::table('item')->where('item_idx', $itemIdx)->lockForUpdate()->first();   // 같은 품목에 동시에 자동 번호를 매기지 않게

            $no = trim((string) ($v['version_no'] ?? ''));
            if ($no === '') $no = $d ? $d->version_no : DrawingVersion::nextNo($itemIdx);
            $dup = DrawingVersion::where('item_idx', $itemIdx)->where('version_no', $no)
                ->when($d, fn ($q) => $q->where('drawing_version_idx', '!=', $d->drawing_version_idx))->exists();
            if ($dup) throw ValidationException::withMessages(['version_no' => ["{$no} 은( 는 ) 이미 있는 버전입니다."]]);

            $d = $d ?? new DrawingVersion(['item_idx' => $itemIdx]);
            $d->fill(['version_no' => $no, 'remark' => ($v['remark'] ?? null) ?: null])->save();
            return response()->json(['message' => 'Success', 'drawing_version_idx' => $d->drawing_version_idx, 'version_no' => $d->version_no]);
        });
    }

    public function delete(Request $request) {
        $v = $request->validate(['drawing_version_idx' => 'required|integer']);
        $d = DrawingVersion::find($v['drawing_version_idx']) ?? abort(404, '버전을 찾을 수 없습니다.');
        $files = 0;
        DB::transaction(function () use ($d, &$files) {
            foreach ($this->attachments->list(DrawingVersion::REF_TYPE, $d->drawing_version_idx) as $a) {
                $this->attachments->delete($a);
                $files++;
            }
            $d->delete();
        });
        return response()->json(['message' => 'Success', 'version_no' => $d->version_no, 'files' => $files]);
    }
}
