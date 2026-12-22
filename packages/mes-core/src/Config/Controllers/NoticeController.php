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
//   긴급 공지 ( 11-27 ) : urgent( 띄우기 — 내용 · 분 ) · urgentStop( 내리기 ) · urgentNow( 모니터링이 10초마다 — 지금 띄우는 것 하나 · 남은 초 )
//     한 번에 하나 — 새로 띄우면 앞의 것은 끝 시각을 지금으로 · 일반 공지 목록 · 저장과는 따로 ( 저장이 긴급 공지를 지우지 않는다 )
class NoticeController extends Controller {

    public const MIN_SEC = 10;
    public const MAX_SEC = 180;   // 12-22 : 600 → 180 ( 화면 NoticeManage MAX_SEC 와 맞출 것 · 이미 저장된 큰 값은 읽을 때 180 으로 )
    public const DEFAULT_SEC = 45;
    public const URGENT_MAX_MIN = 1440;   // 긴급 공지 최대 하루   // 흐름 시간을 비워 두면 ( 화면 NOTICE_DEFAULT_SEC 와 맞출 것 · 11-27 )
    private const KEY_SEC = 'monitor.notice_sec';

    public function __construct(private PolicyService $policy) {}

    public function data() {
        return response()->json([
            'notices'    => Notice::regular()->orderBy('sort_order')->orderBy('notice_idx')->get()->map(fn (Notice $n) => $this->row($n))->values(),
            'urgent'     => $this->urgentRow(Notice::urgentNow()->first()),
            'urgent_count' => Notice::where('is_urgent', 'Y')->count(),   // [지난 긴급 공지 n건] 단추 ( 12-03 · 목록은 urgentHistory 창 )
            'notice_sec' => $this->noticeSec(),
        ]);
    }

    public function save(Request $request, MenuPermissionService $perm) {
        $v = $request->validate([
            'notices'               => 'present|array|max:50',
            'notices.*.notice_idx'  => 'nullable|integer',
            'notices.*.content'     => 'required|string|max:200',
            'notices.*.start_date'  => 'nullable|date',   // 일시 ( 화면 2026-11-27T09:00 · 11-27 )
            'notices.*.end_date'    => 'nullable|date',
            'notices.*.is_use'      => 'required|in:Y,N',
            'notice_sec'            => 'nullable|integer|min:' . self::MIN_SEC . '|max:' . self::MAX_SEC,
        ], [], [
            'notices.*.content' => '공지 내용', 'notices.*.start_date' => '게시 시작 일시', 'notices.*.end_date' => '게시 종료 일시', 'notice_sec' => '흐름 시간',
        ]);
        foreach ($v['notices'] as $i => $r) {
            if (!empty($r['start_date']) && !empty($r['end_date']) && strtotime($r['end_date']) < strtotime($r['start_date'])) {
                throw ValidationException::withMessages(["notices.{$i}.end_date" => ['게시 종료 일시가 시작 일시보다 앞입니다.']]);
            }
        }
        $keep = collect($v['notices'])->pluck('notice_idx')->filter()->map(fn ($x) => (int) $x)->all();
        $gone = Notice::regular()->whereNotIn('notice_idx', $keep ?: [0])->count();
        if ($gone && !$perm->canPageForMe('Config/NoticeManage', 'can_delete')) {
            abort(403, '공지를 지울 권한이 없습니다.');
        }

        DB::transaction(function () use ($v, $keep) {
            Notice::regular()->whereNotIn('notice_idx', $keep ?: [0])->delete();
            foreach (array_values($v['notices']) as $i => $r) {
                $n = !empty($r['notice_idx']) ? Notice::regular()->find($r['notice_idx']) : null;
                $n ??= new Notice();
                $n->fill([
                    'content'    => trim($r['content']),
                    'sort_order' => $i + 1,
                    'start_date' => $this->dt($r['start_date'] ?? null),
                    'end_date'   => $this->dt($r['end_date'] ?? null),
                    'is_use'     => $r['is_use'],
                ])->save();
            }
            $sec = $v['notice_sec'] ?? null;
            if ((string) ($this->policy->get(self::KEY_SEC) ?? '') !== (string) ($sec ?? '')) {
                $this->policy->set(self::KEY_SEC, $sec === null ? null : (string) $sec, 'TENANT', 0, '공지사항 화면에서 변경');
            }
            \MesCore\Support\ChangeStamp::touch(\MesCore\Support\ChangeStamp::NOTICE);   // 모니터링이 5초 안에 다시 받는다 ( 12-22 )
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

    // ---- 긴급 공지 ( 11-27 ) ----
    public function urgent(Request $request) {
        $v = $request->validate([
            'content' => 'required|string|max:200',
            'minutes' => 'required|integer|min:1|max:' . self::URGENT_MAX_MIN,
        ], [], ['content' => '긴급 공지 내용', 'minutes' => '띄울 시간']);
        $now = now();
        DB::transaction(function () use ($v, $now) {
            Notice::urgentNow()->update(['end_date' => $now->format('Y-m-d H:i:s'), 'update_account_idx' => \Illuminate\Support\Facades\Auth::id()]);   // 앞의 것은 지금 끝
            Notice::create([
                'content' => trim($v['content']), 'sort_order' => 0, 'is_use' => 'Y', 'is_urgent' => 'Y',
                'start_date' => $now->format('Y-m-d H:i:s'), 'end_date' => $now->copy()->addMinutes((int) $v['minutes'])->format('Y-m-d H:i:s'),
            ]);
            \MesCore\Support\ChangeStamp::touch(\MesCore\Support\ChangeStamp::NOTICE);
        });
        return response()->json(['message' => 'Success'] + $this->data()->getData(true));
    }

    public function urgentStop() {
        Notice::urgentNow()->update(['end_date' => now()->format('Y-m-d H:i:s'), 'update_account_idx' => \Illuminate\Support\Facades\Auth::id()]);
        \MesCore\Support\ChangeStamp::touch(\MesCore\Support\ChangeStamp::NOTICE);
        return response()->json(['message' => 'Success'] + $this->data()->getData(true));
    }

    // 지난 긴급 공지 ( 12-03 · [지난 긴급 공지] 창 ) — 10건씩 · 내용으로 찾기 · 띄운 일시 최신순 / 오래된순
    //   줄 : 띄운 일시 · 끝난 일시( 내렸으면 내린 때 ) · 띄운 시간( 분 ) · 띄운 사람 · 지금 띄우는 중인지
    public function urgentHistory(Request $request) {
        $v = $request->validate([
            'page'    => 'nullable|integer|min:1',
            'keyword' => 'nullable|string|max:100',
            'dir'     => 'nullable|in:asc,desc',
        ]);
        $per  = 10;
        $dir  = $v['dir'] ?? 'desc';
        $now  = now();
        $q = Notice::query()->from('notice as n')->leftJoin('account_member as a', 'a.account_idx', '=', 'n.create_account_idx')
            ->where('n.is_urgent', 'Y')
            ->when(filled($v['keyword'] ?? null), function ($q) use ($v) {
                foreach (preg_split('/\s+/u', trim($v['keyword'])) as $w) {   // 띄어 쓴 낱말이 모두 내용에
                    $q->where('n.content', 'like', '%' . addcslashes($w, '%_\\') . '%');
                }
            });
        $total = (clone $q)->count();
        $last  = max(1, (int) ceil($total / $per));
        $page  = min((int) ($v['page'] ?? 1), $last);
        $rows  = $q->orderBy('n.start_date', $dir)->orderBy('n.notice_idx', $dir)->forPage($page, $per)
            ->get(['n.notice_idx', 'n.content', 'n.start_date', 'n.end_date', 'n.is_use', 'a.user_name']);
        return response()->json([
            'rows' => $rows->map(fn ($n) => [
                'notice_idx' => $n->notice_idx,
                'content'    => $n->content,
                'start'      => $n->start_date?->format('Y-m-d H:i'),
                'end'        => $n->end_date?->format('Y-m-d H:i'),
                'minutes'    => $n->start_date && $n->end_date ? (int) round($n->start_date->diffInSeconds($n->end_date) / 60) : null,
                'user_name'  => $n->user_name,
                'live'       => $n->is_use === 'Y' && $n->start_date && $n->end_date && $n->start_date <= $now && $n->end_date > $now,
            ])->values(),
            'pagination' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'last_page' => $last],
        ]);
    }

    // 모니터링 화면 — 지금 띄우는 긴급 공지 하나 ( 없으면 null ) · 도장( ChangeStamp notice )이 바뀔 때 · 1분마다 · 끝날 때
    public function urgentNow() {
        return response()->json(['urgent' => $this->urgentRow(Notice::urgentNow()->first())]);
    }

    private function urgentRow(?Notice $n): ?array {
        if (!$n) return null;
        return [
            'notice_idx' => $n->notice_idx,
            'content'    => $n->content,
            'start'      => $n->start_date?->format('H:i'),
            'end'        => $n->end_date?->format('H:i'),
            'total_sec'  => max(1, $n->end_date->getTimestamp() - $n->start_date->getTimestamp()),
            'remain_sec' => max(0, $n->end_date->getTimestamp() - now()->getTimestamp()),   // 서버 기준 남은 초 ( 화면 시계가 틀려도 )
        ];
    }

    private function row(Notice $n): array {
        return [
            'notice_idx' => $n->notice_idx,
            'content'    => $n->content,
            'start_date' => $n->start_date?->format('Y-m-d\TH:i'),   // 화면 날짜 칸( datetime ) 형식
            'end_date'   => $n->end_date?->format('Y-m-d\TH:i'),
            'is_use'     => $n->is_use,
        ];
    }

    // 화면 일시( 2026-11-27T09:00 · 날짜만이어도 ) → DB 일시 · 비면 null
    private function dt(?string $v): ?string {
        return $v ? date('Y-m-d H:i:s', strtotime(str_replace('T', ' ', $v))) : null;
    }

    // 흐름 시간 ( 초 ) — 비우면 기본 45초
    private function noticeSec(): int {
        $n = (int) ($this->policy->get(self::KEY_SEC) ?? 0);
        return $n > 0 ? max(self::MIN_SEC, min(self::MAX_SEC, $n)) : self::DEFAULT_SEC;
    }
}
