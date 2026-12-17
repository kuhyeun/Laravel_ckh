// 화면 표시 형식 — packages/mes-core/docs/style-guide.md §8
//   숫자 : 천 단위 · 소수 최대 6 자리 ( 수량 · 금액 공통 ) / 비어 있으면 0
//   해당 없음은 '—' ( dash ) — 실제 0 과 구분한다

import { usePage } from '@inertiajs/vue3';

export const fmtNum = (v, digits = 6) => Number(v ?? 0).toLocaleString(undefined, { maximumFractionDigits: digits });

// 수량 + 단위 ( "1,200 EA" ) — 단위가 없으면 숫자만
export const fmtQty = (v, unit = '') => unit ? `${fmtNum(v)} ${unit}` : fmtNum(v);

// 값이 없으면 '—' ( null · undefined · '' ), 있으면 fmt 로
export const dash = (v, fmt = fmtNum) => (v === null || v === undefined || v === '') ? '—' : fmt(v);

// 품목 표시 ( 12-16 ) — 순서 · 모양은 시스템 설정 「품목 표시형식」( Common.item_label_format ) · 서버 Support/ItemLabel 과 같은 규칙
//   NAME_CODE 「품명 [품번]」( 기본 ) · CODE_NAME 「품번 [품명]」 · NAME 「품명」 · CODE 「품번」 — 고른 값이 비면 있는 쪽을 보인다
//   row 의 item_name · item_code 를 읽는다 · 품번과 품명을 화면에서 직접 이어 붙이지 않는다 ( 규격 · 재질은 따로 칸 — 스타일 가이드 §5-0-1 )
export const itemParts = (row) => {
    const code   = String(row?.item_code ?? '').trim();
    const name   = String(row?.item_name ?? '').trim();
    const format = usePage().props?.itemLabelFormat || 'NAME_CODE';
    const [main, sub] = format.startsWith('CODE') ? [code, name] : [name, code];
    if (!main) return { main: sub, sub: '' };
    return { main, sub: format.includes('_') ? sub : '' };
};
// 글자만 ( 그리드 escapeHTML · title · 문장 ) — 화면 칸에서 뒤쪽을 흐리게 보이려면 Components/Common/ItemName.vue
export const itemLabel = (row) => {
    const { main, sub } = itemParts(row);
    return main + (sub ? ` [${sub}]` : '');
};
// 좁은 곳( 일정 막대 등 ) — 앞에 오는 값 하나만
export const itemMain = (row) => itemParts(row).main;

// 표시 글에 규격을 붙인다 — "PN-A 환봉" + "Φ10×1000" → "PN-A 환봉 · Φ10×1000" ( 같은 품번 자재를 구분 )
export const withSpec = (label, spec) => spec ? `${label} · ${spec}` : label;

// 규격 비교 값 ( 서버 Item::specKey 와 같다 — 공백 · 대소문자 무시 · x / × → X )
export const specKey = (spec) => String(spec ?? '').replace(/\s+/g, '').replace(/[x×]/g, 'X').toUpperCase();

// 실적 작업 시간 : '시작 ~ 종료' ( 같은 날이면 종료는 시각만 ) · 시작이 없으면 종료만 — 'YYYY-MM-DD HH:mm'
export const runTimeText = (start, end) => {
    if (!start) return end ?? '';
    if (!end) return start;
    return `${start} ~ ${start.slice(0, 10) === end.slice(0, 10) ? end.slice(11) : end}`;
};

// 걸린 시간 ( 12-17 ) — 두 일시( 'YYYY-MM-DD HH:mm' · 'T' 도 ) 사이 분 · 하나라도 비면 null / 90 → '1시간 30분'
export const minutesBetween = (start, end) => {
    if (!start || !end) return null;
    const t = (v) => new Date(String(v).replace(' ', 'T')).getTime();
    const m = Math.round((t(end) - t(start)) / 60000);
    return Number.isFinite(m) ? m : null;
};
export const minText = (m) => m >= 60 ? `${fmtNum(Math.floor(m / 60))}시간${m % 60 ? ` ${m % 60}분` : ''}` : `${m ?? 0}분`;

// 금액 → 한글 읽기 ( 11-25 · 문서 양식 「합계금액 ( 한글 )」 ) — 11970000 → '천백구십칠만' · 123456789 → '일억이천삼백사십오만육천칠백팔십구'
//   천 · 백 · 십 앞의 「일」은 뺀다 ( 천백 · 십만 ) · 맨 앞 1만은 '만' · 억 · 조는 '일억' 그대로 · 0 은 '영' · 소수는 버린다
export function koreanAmount(v) {
    const num = Number(v);
    if (v === null || v === undefined || v === '' || !Number.isFinite(num)) return '';
    let n = Math.floor(Math.abs(num));
    if (!n) return '영';
    const DIGIT = ['', '일', '이', '삼', '사', '오', '육', '칠', '팔', '구'];
    const SMALL = ['', '십', '백', '천'];
    const BIG   = ['', '만', '억', '조', '경'];
    const parts = [];
    for (let u = 0; n > 0; u++, n = Math.floor(n / 10000)) {
        const g = n % 10000;
        if (!g) continue;
        let t = '';
        String(g).padStart(4, '0').split('').map(Number).forEach((d, i) => {
            const pos = 3 - i;   // 3 = 천 · 0 = 일
            if (d) t += (d === 1 && pos > 0 ? '' : DIGIT[d]) + SMALL[pos];
        });
        if (u === 1 && t === '일' && n < 10000) t = '';   // 맨 앞 1만만 '만' ( 10000 → 만 · 15000 → 만오천 ) — 억 뒤는 '이십억일만'
        parts.unshift(t + BIG[u]);
    }
    return (num < 0 ? '마이너스 ' : '') + parts.join('');
}
