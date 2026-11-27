<?php

namespace MesCore\Config\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MesCore\Basic\Services\PolicyService;
use MesCore\Config\Models\Notice;
use MesCore\Http\Controller;
use MesCore\Menu\Services\MenuPermissionService;

// 공지사항 ( 11-27 · Config/NoticeManage 1019 ) — 모니터링 화면 아래에 흐르는 공지 · 흐름 시간
//   data  : 공지 전체 + 흐름 시간( 초 · 비우면 기본 45초 )
//   save  : 화면의 목록 그대로 저장 ( 순서 = 목록 순서 · 목록에서 빠진 공지 = 삭제 — 삭제 권한 ) + 흐름 시간
//   showing : 모니터링 화면용 — 오늘 게시할 공지 · 흐름 시간 ( 로그인한 누구나 )
class NoticeController extends Controller {

    public const MIN_SEC = 10;
    public const MAX_SEC = 600;
    public const DEFAULT_SEC = 45;   // 흐름 시간을 비워 두면 ( 화면 NOTICE_DEFAULT_SEC 와 맞출 것 · 11-27 )
    private const KEY_SEC = 'monitor.notice_sec';

    public function __construct(private PolicyService $policy) {}

    public function data() {
        return response()->json([
            'notices'    => Notice::orderBy('sort_order')->orderBy('notice_idx')->get()->map(fn (Notice $n) => $this->row($n))->values(),
            'notice_sec' => $this->noticeSec(),
        ]);
    }

    public function save(Request $request, MenuPermissionService $perm) {
        $v = $request->validate([
            'notices'               => 'present|array|max:50',
            'notices.*.notice_idx'  => 'nullable|integer',
            'notices.*.content'     => 'required|string|max:200',
            'notices.*.start_date'  => 'nullable|date',
            'notices.*.end_date'    => 'nullable|date',
            'notices.*.is_use'      => 'required|in:Y,N',
            'notice_sec'            => 'nullable|integer|min:' . self::MIN_SEC . '|max:' . self::MAX_SEC,
        ], [], [
            'notices.*.content' => '공지 내용', 'notices.*.start_date' => '게시 시작일', 'notices.*.end_date' => '게시 종료일', 'notice_sec' => '흐름 시간',
        ]);
        foreach ($v['notices'] as $i => $r) {
            if (!empty($r['start_date']) && !empty($r['end_date']) && $r['end_date'] < $r['start_date']) {
                throw ValidationException::withMessages(["notices.{$i}.end_date" => ['게시 종료일이 시작일보다 앞입니다.']]);
            }
        }
        $keep = collect($v['notices'])->pluck('notice_idx')->filter()->map(fn ($x) => (int) $x)->all();
        $gone = Notice::whereNotIn('notice_idx', $keep ?: [0])->count();
        if ($gone && !$perm->canPageForMe('Config/NoticeManage', 'can_delete')) {
            abort(403, '공지를 지울 권한이 없습니다.');
        }

        DB::transaction(function () use ($v, $keep) {
            Notice::whereNotIn('notice_idx', $keep ?: [0])->delete();
            foreach (array_values($v['notices']) as $i => $r) {
                $n = !empty($r['notice_idx']) ? Notice::find($r['notice_idx']) : null;
                $n ??= new Notice();
                $n->fill([
                    'content'    => trim($r['content']),
                    'sort_order' => $i + 1,
                    'start_date' => $r['start_date'] ?: null,
                    'end_date'   => $r['end_date'] ?: null,
                    'is_use'     => $r['is_use'],
                ])->save();
            }
            $sec = $v['notice_sec'] ?? null;
            if ((string) ($this->policy->get(self::KEY_SEC) ?? '') !== (string) ($sec ?? '')) {
                $this->policy->set(self::KEY_SEC, $sec === null ? null : (string) $sec, 'TENANT', 0, '공지사항 화면에서 변경');
            }
        });

        return response()->json(['message' => 'Success'] + $this->data()->getData(true));
    }

    // 모니터링 화면 아래 공지 ( 오늘 게시 · 순서대로 )
    public function showing() {
        return response()->json([
            'notices'    => Notice::showingToday()->pluck('content')->values(),
            'notice_sec' => $this->noticeSec(),
        ]);
    }

    private function row(Notice $n): array {
        return [
            'notice_idx' => $n->notice_idx,
            'content'    => $n->content,
            'start_date' => $n->start_date?->toDateString(),
            'end_date'   => $n->end_date?->toDateString(),
            'is_use'     => $n->is_use,
        ];
    }

    // 흐름 시간 ( 초 ) — 비우면 기본 45초
    private function noticeSec(): int {
        $n = (int) ($this->policy->get(self::KEY_SEC) ?? 0);
        return $n > 0 ? max(self::MIN_SEC, min(self::MAX_SEC, $n)) : self::DEFAULT_SEC;
    }
}
