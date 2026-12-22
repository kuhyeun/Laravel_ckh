<?php

namespace MesCore\Approval\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use MesCore\Approval\Services\ApprovalService;
use MesCore\Auth\Models\User;
use MesCore\Http\Controller;
use MesCore\Menu\Services\MenuPermissionService;

/**
 * 결재함 ( Approval/ApprovalBox · 12-21 ) — docs/전자결재-설계.md §6-1
 *   탭 : 내가 결재할( 지금 단계 · 대기 ) · 내가 올린 · 참조 · 내가 처리한
 *   상세 : 상신할 때의 요약 + 회차별 진행 + 원본 화면 주소( 내가 읽을 수 있을 때 )
 *   원본 상태 ( 12-22 ) : 목록 · 상세에 원본 삭제됨 · 취소됨 · 승인 뒤 변경됨 ( ApprovalService::originStates — 결재 기록은 그대로 )
 *   승인 · 반려 · 전결 : 지금 단계 결재자만 ( 메뉴 쓰기 권한과 별개 — 결재선이 권한 ) · 회수 : 올린 사람
 */
class ApprovalBoxController extends Controller {

    public const TABS = ['todo', 'mine', 'ref', 'done'];

    public function __construct(private ApprovalService $approvals) {}

    public function list(Request $request) {
        $v = $request->validate([
            'tab'     => 'required|in:' . implode(',', self::TABS),
            'status'  => 'nullable|in:' . implode(',', array_keys(ApprovalService::DOC_STATUSES)),
            'keyword' => 'nullable|string|max:100',
        ]);
        $uid = (int) Auth::id();
        $q = DB::table('approval_doc as d');
        match ($v['tab']) {
            'todo' => $q->where('d.status', 'PENDING')->whereExists(fn ($e) => $e->from('approval_action as a')
                ->whereColumn('a.approval_doc_idx', 'd.approval_doc_idx')->whereColumn('a.round', 'd.round')->whereColumn('a.seq', 'd.current_seq')
                ->where('a.account_idx', $uid)->where('a.status', 'WAITING')),
            'mine' => $q->where('d.drafted_by', $uid),
            'ref'  => $q->whereExists(fn ($e) => $e->from('approval_action as a')->whereColumn('a.approval_doc_idx', 'd.approval_doc_idx')
                ->where('a.account_idx', $uid)->where('a.status', 'NOTIFIED')),
            'done' => $q->whereExists(fn ($e) => $e->from('approval_action as a')->whereColumn('a.approval_doc_idx', 'd.approval_doc_idx')
                ->where('a.account_idx', $uid)->whereIn('a.status', ['APPROVED', 'AGREED', 'REJECTED'])),
        };
        if (!empty($v['status']) && $v['tab'] !== 'todo') {
            $q->where('d.status', $v['status']);
        }
        if (!empty($v['keyword'])) {
            $kw = '%' . str_replace(['%', '_'], ['\%', '\_'], $v['keyword']) . '%';
            $q->where(fn ($w) => $w->where('d.doc_no', 'like', $kw)->orWhere('d.title', 'like', $kw));
        }
        $rows  = $q->orderByDesc('d.drafted_at')->limit(500)->get();
        $names = User::namesFor($rows->pluck('drafted_by'));
        $now   = $this->currentStep($rows);
        $orig  = $this->approvals->originStates($rows);   // 원본 상태 ( 12-22 )

        return response()->json([
            'rows'   => $rows->map(fn ($d) => [
                'approval_doc_idx' => (int) $d->approval_doc_idx,
                'type_name'   => ApprovalService::typeName($d->doc_type),
                'doc_no'      => $d->doc_no,
                'title'       => $d->title,
                'amount'      => $d->amount === null ? null : (float) $d->amount,
                'drafter'     => $names[$d->drafted_by] ?? '',
                'drafted_at'  => substr((string) $d->drafted_at, 0, 16),
                'round'       => (int) $d->round,
                'status'      => $d->status,
                'status_name' => ApprovalService::DOC_STATUSES[$d->status],
                'step'        => $now[$d->approval_doc_idx] ?? '',
                'closed_at'   => $d->closed_at ? substr((string) $d->closed_at, 0, 16) : '',
                'origin_state'      => $orig[$d->approval_doc_idx] ?? null,
                'origin_state_name' => ApprovalService::ORIGIN_STATES[$orig[$d->approval_doc_idx] ?? ''] ?? '',
            ])->values(),
            'counts' => ['todo' => $this->todoCount($uid)],
        ]);
    }

    public function show(int $docIdx, MenuPermissionService $perms) {
        if (!$this->approvals->canView($docIdx)) {
            return response()->json(['message' => '이 결재 문서를 볼 수 없습니다.'], 403);
        }
        $p = $this->approvals->progress($docIdx);
        if (!$p) {
            return response()->json(['message' => 'NotFound'], 404);
        }
        // 원본 — 그 화면을 읽을 수 있을 때만 : 결재함은 상세 창을 모달로 연다( can_origin · 12-22 ) · 주소는 알림처럼 ?kw=문서 번호
        $page    = ApprovalService::DOC_TYPES[$p['doc_type']]['page'] ?? null;
        $origin  = $this->approvals->originStates([(object) ['approval_doc_idx' => $p['approval_doc_idx'], 'doc_type' => $p['doc_type'], 'ref_idx' => $p['ref_idx'], 'status' => $p['status']]])[$p['approval_doc_idx']] ?? null;   // 원본 상태 ( 12-22 )
        $canRead = $page && $origin !== 'DELETED' && $perms->canPageForMe($page, 'can_read');   // 지워진 원본은 열 것이 없다
        $url     = $canRead
            ? DB::table('system_menu')->where('is_use', 'Y')->where('page_component', $page)->whereNotNull('url_path')->value('url_path')
            : null;
        return response()->json(['doc' => $p + ['origin_state' => $origin, 'origin_state_name' => ApprovalService::ORIGIN_STATES[$origin ?? ''] ?? '', 'can_origin' => (bool) $canRead, 'origin_url' => $url ? $url . '?kw=' . rawurlencode($p['doc_no']) : null]]);
    }

    public function approve(Request $request) {
        $v = $request->validate(['approval_doc_idx' => 'required|integer', 'comment' => 'nullable|string|max:500', 'final' => 'boolean'], [], ['comment' => '의견']);
        $status = $this->approvals->decide((int) $v['approval_doc_idx'], true, $v['comment'] ?? null, (bool) ($v['final'] ?? false));
        return response()->json(['message' => 'Success', 'status' => $status]);
    }

    public function reject(Request $request) {
        $v = $request->validate(['approval_doc_idx' => 'required|integer', 'comment' => 'required|string|max:500'], [], ['comment' => '반려 사유']);
        $status = $this->approvals->decide((int) $v['approval_doc_idx'], false, $v['comment']);
        return response()->json(['message' => 'Success', 'status' => $status]);
    }

    public function recall(Request $request) {
        $v = $request->validate(['approval_doc_idx' => 'required|integer']);
        $this->approvals->recall((int) $v['approval_doc_idx']);
        return response()->json(['message' => 'Success']);
    }

    private function todoCount(int $uid): int {
        return DB::table('approval_doc as d')->where('d.status', 'PENDING')
            ->join('approval_action as a', fn ($j) => $j->on('a.approval_doc_idx', '=', 'd.approval_doc_idx')->on('a.round', '=', 'd.round')->on('a.seq', '=', 'd.current_seq'))
            ->where('a.account_idx', $uid)->where('a.status', 'WAITING')->count();
    }

    // 결재 중인 문서의 지금 단계 — 「2단계 결재 · 홍길동 외 1」
    private function currentStep($rows): array {
        $pending = $rows->where('status', 'PENDING')->filter(fn ($d) => $d->current_seq !== null);
        if ($pending->isEmpty()) return [];
        $acts = DB::table('approval_action as a')
            ->join('approval_stage as s', fn ($j) => $j->on('s.approval_doc_idx', '=', 'a.approval_doc_idx')->on('s.round', '=', 'a.round')->on('s.seq', '=', 'a.seq'))
            ->whereIn('a.approval_doc_idx', $pending->pluck('approval_doc_idx'))
            ->get(['a.approval_doc_idx', 'a.round', 'a.seq', 'a.account_idx', 'a.status', 's.step_type']);
        $names = User::namesFor($acts->pluck('account_idx'));
        $out = [];
        foreach ($pending as $d) {
            $mine = $acts->filter(fn ($a) => (int) $a->approval_doc_idx === (int) $d->approval_doc_idx && (int) $a->round === (int) $d->round && (int) $a->seq === (int) $d->current_seq);
            $wait = $mine->where('status', 'WAITING')->map(fn ($a) => $names[$a->account_idx] ?? '')->values();
            $type = ApprovalService::STEP_TYPES[$mine->first()->step_type ?? 'APPROVAL'];
            $out[$d->approval_doc_idx] = "{$d->current_seq}단계 {$type} · " . ($wait->first() ?? '') . ($wait->count() > 1 ? ' 외 ' . ($wait->count() - 1) : '');
        }
        return $out;
    }
}
