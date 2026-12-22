// 모니터링 아래 공지 ( 11-27 ) — 기준정보관리 > 공지사항 에서 고친 공지 · 흐름 시간
//   loadMonitorNotices() : 오늘 게시할 공지 · 흐름 시간( 초 )을 서버에서 ( production.monitor.notices )
//   NOTICE_DEFAULT_SEC : 흐름 시간을 비워 두면 45초 ( 11-27 · 서버 NoticeController::DEFAULT_SEC 와 맞출 것 — 전에는 글 길이에 맞춰 자동 )
import { route } from 'ziggy-js';

export const NOTICE_DEFAULT_SEC = 45;

// 긴급 공지 ( 11-27 ) — 지금 띄우는 것 하나 ( 없으면 null )
//   12-22 : 5초마다 「공지 도장」만 묻고( loadNoticeStamp · 세션 없이 ) 바뀌면 긴급 · 아래 공지를 새로 · 긴급 공지는 끝나는 때에도 다시
//           1분마다 한 번은 그대로 다시 받는다 ( 도장을 못 받는 경우 대비 · 모니터 화면 로그인도 이 요청으로 유지된다 )
export const STAMP_POLL_MS  = 5 * 1000;
export const URGENT_POLL_MS = 60 * 1000;
export const URGENT_BIG_MS  = 10 * 1000;   // 처음 보인 뒤 이만큼 화면 가운데 크게 → 그 뒤는 위쪽 띠
export async function loadUrgent() {
    const { data } = await window.axios.get(route('production.monitor.urgent'));
    return data.urgent ?? null;
}

// 공지 도장 ( ChangeStamp notice ) — 공지 저장 · 긴급 띄우기 · 내리기 때 바뀐다
export async function loadNoticeStamp() {
    const { data } = await window.axios.get(route('stamp', 'notice'), { background: true });
    return data?.v ?? '';
}

export async function loadMonitorNotices() {
    const { data } = await window.axios.get(route('production.monitor.notices'));
    return { notices: data.notices ?? [], sec: data.notice_sec ?? null };
}
