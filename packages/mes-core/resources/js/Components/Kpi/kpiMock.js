// KPI 샘플 화면 예시 데이터 ( 12-22 · KPI 10001 ~ 10006 ) — 화면 모양을 정하려는 것 · 숫자 · 이름은 모두 가상
//   같은 KPI · 기간 · 단위 · 나눠 보기면 늘 같은 숫자 ( 씨앗 고정 난수 ) — 조회를 다시 눌러도 바뀌지 않게
//   데이터 연결 때는 이 파일 대신 서버가 같은 모양( trend · rows )을 돌려준다

// ---- 도넛 ( 12-22 ) ----
//   split : 분자 / 나머지 둘로 ( 가동 · 비가동 · 납기 내 · 지연 ) — names = [ 분자 이름, 나머지 이름 ]
//   share : 나눠 보기 줄의 field 비중 ( 앞 4개 + 기타 ) — dim 을 주면 그 기준으로 고정, 없으면 지금 고른 탭
export const DONUTS = {
    risk:     { mode: 'share', field: 'value', title: '건수 구성', unit: '건' },
    uph:      { mode: 'share', field: 'num', title: '양품 수량 구성', unit: 'EA' },
    equip:    { mode: 'split', names: ['가동', '비가동'], title: '계획 시간 구성', unit: 'h' },
    defect:   { mode: 'share', field: 'num', title: '불량 수량 구성', unit: 'EA', dim: 'dtype' },
    leadtime: { mode: 'share', field: 'value', title: '리드타임 구성 ( 공정별 소요 )', unit: '일', dim: 'process', scaleTo: 'current' },   // 공정별 비중 × 이번 기간 리드타임 ( 합 = 카드 값 )
    ontime:   { mode: 'split', names: ['납기 내', '지연'], title: '대상 줄 구성', unit: '줄' },
};

// ---- KPI 정의 ----
//   unit : 화면 단위 · better : 'low' 낮을수록 좋음 / 'high' 높을수록 좋음 · target : 목표 ( 샘플은 고정 — 실제는 시스템 설정 )
//   kind : 'ratio' = 분자 ÷ 분모 ( 기간 합으로 다시 나눈다 ) / 'count' = 건수 합 / 'avg' = 평균
//   cols : 나눠 보기 표의 열 ( num · den 의 이름 )
export const KPI_DEFS = {
    risk: {
        title: '위험작업 건수', unit: '건', better: 'low', target: 3, kind: 'count', decimals: 1,   // 목표 = 한 달 건수 ( 주 · 월 단위면 월 평균과 비교 )
        formula: '기간 안에 기록된 위험작업 · 사고 건수 ( 목표 · 카드는 한 달 기준 — 주 · 월 단위면 월 평균 )',
        source: '아직 기록하는 화면이 없습니다 — 무엇을 셀지( 사고 · 아차사고 · 위험작업 허가 위반 등 ) 정한 뒤 기록 화면을 만듭니다',
        dims: [{ key: 'type', label: '유형별' }, { key: 'process', label: '공정별' }],
        cols: { value: '건수' },
        base: 0.1,   // 하루 평균 건수
    },
    uph: {
        title: '시간당생산량', unit: 'EA/h', better: 'high', target: 120, kind: 'ratio', decimals: 1,
        formula: '양품 수량 ÷ 작업 시간( 실적의 시작 ~ 종료 )',
        source: '공정 실적의 시작 · 종료 시각 — 시작 시각이 없는 실적은 빠집니다 ( 실적 작업 시작 / 종료 설정을 켜면 늘 채워짐 )',
        dims: [{ key: 'equipment', label: '설비별' }, { key: 'item', label: '품목별' }, { key: 'operator', label: '작업자별' }],
        cols: { num: '양품 수량', den: '작업 시간( h )' },
        base: 118, numUnit: 'EA', denUnit: 'h',
    },
    equip: {
        title: '설비가동률', unit: '%', better: 'high', target: 85, kind: 'ratio', decimals: 1, pct: true,
        formula: '가동 시간 ÷ 계획 가동 시간',
        source: '설비 가동 신호( PLC ) 연결 뒤 실제 값 — 지금 모니터링 설비가동률도 예시 값입니다',
        dims: [{ key: 'equipment', label: '설비별' }, { key: 'line', label: '라인별' }],
        cols: { num: '가동 시간( h )', den: '계획 시간( h )' },
        base: 83, numUnit: 'h', denUnit: 'h',
    },
    defect: {
        title: '공정불량률', unit: '%', better: 'low', target: 2.0, kind: 'ratio', decimals: 2, pct: true,
        formula: '공정 불량 수량 ÷ ( 양품 + 불량 )',
        source: '공정 실적에 묶인 불량 기록 · 공정검사 불합격 ( 외주 검사 · 취소 제외 )',
        dims: [{ key: 'process', label: '공정별' }, { key: 'item', label: '품목별' }, { key: 'dtype', label: '불량 유형별' }],
        cols: { num: '불량 수량', den: '생산 수량' },
        base: 1.9, numUnit: 'EA', denUnit: 'EA',
    },
    leadtime: {
        title: '제조리드타임', unit: '일', better: 'low', target: 5, kind: 'avg', decimals: 1,
        formula: '작업지시 첫 공정 시작 → 작업지시 완료 ( 완료된 지시의 평균 )',
        source: '공정 시작 · 완료 시각 ( 실적이 다 차면 자동 완료 — 12-22 )',
        dims: [{ key: 'item', label: '품목별' }, { key: 'process', label: '공정별 소요' }],
        cols: { den: '완료 지시', value: '평균( 일 )', max: '가장 긴( 일 )' },
        base: 4.6,
    },
    ontime: {
        title: '납기준수율', unit: '%', better: 'high', target: 95, kind: 'ratio', decimals: 1, pct: true,
        formula: '납기일 안에 출하를 마친 수주 줄 ÷ 납기가 지난 수주 줄',
        source: '수주 줄 납기일 · 출하 확정일 ( 나눠 출하하면 마지막 출하일 )',
        dims: [{ key: 'customer', label: '고객사별' }, { key: 'item', label: '품목별' }],
        cols: { num: '납기 내', den: '대상 줄', late: '지연' },
        base: 93, numUnit: '줄', denUnit: '줄',
    },
};

// ---- 나눠 보기 이름 ( 가상 ) ----
const NAMES = {
    type:      ['아차사고', '보호구 미착용', '위험작업 허가 누락', '경상 사고', '협착 위험'],
    process:   ['010 절단', '020 가공', '030 용접', '040 도장', '050 조립', '060 포장'],
    equipment: ['CNC-01', 'CNC-02', 'MCT-01', '프레스-01', '용접기-01', '도장 부스-01', '조립 라인-01'],
    item:      ['브라켓 A (예시)', '하우징 B (예시)', '샤프트 C (예시)', '커버 D (예시)', '플레이트 E (예시)', '플랜지 F (예시)'],
    operator:  ['작업자 1', '작업자 2', '작업자 3', '작업자 4', '작업자 5'],
    line:      ['1 라인', '2 라인', '3 라인'],
    dtype:     ['치수 불량', '외관 긁힘', '버 · 이물', '용접 불량', '도장 얼룩'],
    customer:  ['가온테크 (예시)', '누리기계 (예시)', '다솜전자 (예시)', '라온산업 (예시)', '미르정밀 (예시)'],
};

// 나눠 보기 치우침 ( 12-22 · 예시를 그럴듯하게 ) — 불량 유형은 몇 개가 대부분( 파레토 ) · 리드타임은 가공 · 용접이 오래
//   비율 KPI = 그 줄의 양( 분모 · 분자 ) 배수 · 평균 KPI = 값 배수
const SKEW = {
    'defect|dtype':     [0.45, 0.8, 2.6, 1.5, 0.35],   // 치수 · 긁힘 · 버 · 용접 · 도장
    'leadtime|process': [0.45, 1.8, 1.4, 0.9, 0.7, 0.3],
};

// ---- 씨앗 고정 난수 ----
function seedOf(s) {
    let h = 2166136261;
    for (const c of s) { h ^= c.charCodeAt(0); h = Math.imul(h, 16777619); }
    return h >>> 0;
}
function rng(seed) {
    let a = seed;
    return () => { a = (a + 0x6D2B79F5) | 0; let t = Math.imul(a ^ (a >>> 15), 1 | a); t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t; return ((t ^ (t >>> 14)) >>> 0) / 4294967296; };
}
const round = (v, d) => Math.round(v * 10 ** d) / 10 ** d;

// 한 칸( 기간 칸 또는 나눠 보기 한 줄 )의 숫자 — 비율이면 분자 · 분모
function cell(def, r, scale = 1) {
    const wobble = 0.75 + r() * 0.5;   // ±25%
    if (def.kind === 'count') {
        return { value: Math.floor(def.base * scale * wobble * 1.3 + r()) };   // 드문 일 — 평균 근처의 정수
    }
    if (def.kind === 'avg') {
        const den = Math.max(1, Math.round(6 * scale * (0.6 + r())));
        const v   = round(def.base * wobble, 1);
        return { den, value: v, max: round(v * (1.3 + r() * 0.8), 1) };
    }
    // ratio
    const den = def.key === 'uph' ? round(40 * scale * (0.6 + r()), 1)
        : def.key === 'equip' ? round(160 * scale * (0.8 + r() * 0.3), 1)
        : def.key === 'ontime' ? Math.max(1, Math.round(30 * scale * (0.6 + r())))
        : Math.round(4000 * scale * (0.6 + r()));
    const rate = def.base * (def.better === 'low' ? wobble : 0.92 + r() * 0.12);
    let num = def.pct ? den * Math.min(rate, 100) / 100 : den * rate;
    num = def.key === 'equip' || def.key === 'uph' ? round(num, 1) : Math.round(num);
    return { num, den, ...(def.key === 'ontime' ? { late: den - num } : {}) };
}

// 칸의 값 ( 표 · 그래프에 그리는 숫자 )
export function valueOf(def, c) {
    if (def.kind !== 'ratio') return c.value ?? null;
    if (!c.den) return null;
    return round(def.pct ? c.num / c.den * 100 : c.num / c.den, def.decimals);
}

// 여러 칸을 합친 값 — 비율은 분자 · 분모 합으로 다시 나눈다 ( 칸 비율의 평균이 아니다 ) · 평균은 건수 가중
export function sumOf(def, cells) {
    if (def.kind === 'count') return { value: cells.reduce((s, c) => s + c.value, 0) };
    if (def.kind === 'avg') {
        const den = cells.reduce((s, c) => s + c.den, 0);
        return { den, value: den ? round(cells.reduce((s, c) => s + c.value * c.den, 0) / den, 1) : null, max: Math.max(0, ...cells.map(c => c.max ?? 0)) };
    }
    const num = cells.reduce((s, c) => s + c.num, 0);
    const den = cells.reduce((s, c) => s + c.den, 0);
    return { num: round(num, 1), den: round(den, 1), ...(def.key === 'ontime' ? { late: den - num } : {}) };
}

// ---- 기간 칸 ( 12-22 다시 — 고른 기간 안을 그 단위로 쪼갠다 ) ----
//   보기 DAY   : 기간 = 달( 2026-12 ) → 1일 ~ 말일
//   보기 WEEK  : 기간 = 달( 2026-12 ) → 그 달의 주 4 ~ 6개 ( 월요일 시작 · 달을 걸친 주는 그 달 날짜만 — 다 더하면 그 달 )
//   보기 MONTH : 기간 = 해( 2026 )    → 1월 ~ 12월
//   오지 않은 칸은 future ( 그래프에서 비운다 ) · w = 칸의 무게( 예시 숫자 크기 — 일요일 · 일한 날 수 )
const pad = (n) => String(n).padStart(2, '0');
const md  = (d) => `${pad(d.getMonth() + 1)}.${pad(d.getDate())}`;
const todayAt = () => { const t = new Date(); t.setHours(0, 0, 0, 0); return t; };
export function buckets(period, unit) {
    const today = todayAt();
    const out = [];
    if (unit === 'MONTH') {
        const y = Number(String(period).slice(0, 4));
        for (let m = 1; m <= 12; m++) {
            const at = new Date(y, m - 1, 1);
            out.push({ key: `${y}-${pad(m)}`, label: `${m}월`, range: '', future: at > today, start: at, w: 26 });
        }
        return out;
    }
    const [y, m] = period.split('-').map(Number);
    const last = new Date(y, m, 0).getDate();
    if (unit === 'DAY') {
        for (let d = 1; d <= last; d++) {
            const at = new Date(y, m - 1, d);
            out.push({ key: `${period}-${pad(d)}`, label: `${d}일`, range: '', future: at > today, start: at, w: at.getDay() === 0 ? 0.15 : 1 });
        }
        return out;
    }
    // WEEK
    for (let d = 1, n = 1; d <= last; n++) {
        const at  = new Date(y, m - 1, d);
        const end = Math.min(last, d + (6 - (at.getDay() + 6) % 7));   // 그 주 일요일 ( 달 끝에서 자른다 )
        let work = 0;
        for (let k = d; k <= end; k++) if (new Date(y, m - 1, k).getDay() !== 0) work++;
        out.push({ key: `${period}-W${n}`, label: `${n}주`, range: `${md(at)} ~ ${md(new Date(y, m - 1, end))}`, future: at > today, start: at, w: Math.max(0.15, work) });
        d = end + 1;
    }
    return out;
}

// 앞 기간 ( 비교 대상 ) — 일별 · 주별 = 앞 달 · 월별 = 앞 해
export function prevBase(period, unit) {
    if (unit === 'MONTH') return String(Number(String(period).slice(0, 4)) - 1);
    const [y, m] = period.split('-').map(Number);
    const d = new Date(y, m - 2, 1);
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}`;
}

// 기간 이름 — { title : 2026년 12월 · 2026년 , range : 1일 ~ 22일 · 오늘까지 / 1월 ~ 12월 }
export function periodName(period, unit) {
    const today = todayAt();
    if (unit === 'MONTH') {
        const y = Number(String(period).slice(0, 4));
        const done = y < today.getFullYear() ? 12 : y > today.getFullYear() ? 0 : today.getMonth() + 1;
        return { title: `${y}년`, range: y < today.getFullYear() ? '1월 ~ 12월' : done ? `1월 ~ ${done}월 · 이번 달까지` : '아직 없음' };
    }
    const [y, m] = period.split('-').map(Number);
    const last = new Date(y, m, 0).getDate();
    const cur  = y === today.getFullYear() && m === today.getMonth() + 1;
    const fut  = new Date(y, m - 1, 1) > today;
    return { title: `${y}년 ${m}월`, range: fut ? '아직 없음' : cur && today.getDate() < last ? `1일 ~ ${today.getDate()}일 · 오늘까지` : `1일 ~ ${last}일` };
}

/**
 * 한 KPI 의 예시 데이터
 * @param period 보기가 MONTH 면 해( '2026' ) · 아니면 달( '2026-12' )
 * @return {{ trend: Array<{label, range, future, value, cell}>, total: object, prevTotal: object, prevN: number, rows: Array<{name, cell, value}> }}
 */
export function mockKpi(key, period, unit, dim) {
    const def  = { ...KPI_DEFS[key], key };
    const make = (p) => buckets(p, unit).map(b => {
        if (b.future) return { label: b.label, range: b.range, future: true, value: null, cell: null, w: b.w };
        const r = rng(seedOf(`${key}|${unit}|${b.key}`));
        const c = cell(def, r, b.w);
        return { label: b.label, range: b.range, future: false, value: valueOf(def, c), cell: c, w: b.w };
    });
    const trend     = make(period);
    const done      = trend.filter(t => !t.future);
    const total     = sumOf(def, done.map(t => t.cell));
    const prev      = make(prevBase(period, unit)).filter(t => !t.future);
    const prevTotal = prev.length ? sumOf(def, prev.map(t => t.cell)) : null;

    // 나눠 보기 : 이름마다 한 줄 · 합이 전체와 같게 맞추지는 않는다 ( 샘플 )
    const names  = NAMES[dim] ?? [];
    const weight = done.reduce((s, t) => s + t.w, 0);
    const rows   = names.map((name, i) => {
        const r = rng(seedOf(`${key}|${period}|${unit}|${dim}|${name}`));
        const k = SKEW[`${key}|${dim}`]?.[i] ?? 1;
        const c = cell(def, r, weight / names.length * (def.kind === 'avg' ? 1 : k));
        if (def.kind === 'avg' && k !== 1) { c.value = round(c.value * k, 1); c.max = round(c.max * k, 1); }
        return { name, cell: c, value: valueOf(def, c) };
    });
    return { def, trend, total, prevTotal, prevN: prev.length, rows };
}

// 무사고 일수 ( 12-22 · 위험작업 ) — 오늘부터 거꾸로 하루씩 보며 건수가 있던 마지막 날을 찾는다 ( 일별 추이와 같은 씨앗 — 그래프와 맞다 )
//   { days : 마지막 발생 다음 날부터 오늘까지 · 0 = 오늘 발생 , last : 'YYYY-MM-DD' | null ( max 일 안에 없음 ) }
export function quietDays(key, max = 730) {
    const def = { ...KPI_DEFS[key], key };
    const t   = todayAt();
    for (let i = 0; i < max; i++) {
        const d = new Date(t); d.setDate(t.getDate() - i);
        const k = `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
        const c = cell(def, rng(seedOf(`${key}|DAY|${k}`)), d.getDay() === 0 ? 0.15 : 1);
        if ((valueOf(def, c) ?? 0) > 0) return { days: i, last: k };
    }
    return { days: max, last: null };
}

// 기간 고르기 — 달 : 이번 달부터 거꾸로 n개월 ( 기본 36 = 해 고르기와 같은 3년 ) · 해 : 올해부터 거꾸로 3년
export function monthOptions(n = 36) {
    const d = new Date(); d.setDate(1);
    return Array.from({ length: n }, (_, i) => {
        const at = new Date(d.getFullYear(), d.getMonth() - i, 1);
        return { value: `${at.getFullYear()}-${pad(at.getMonth() + 1)}`, label: `${at.getFullYear()}년 ${at.getMonth() + 1}월` };
    });
}
export function yearOptions(n = 3) {
    const y = new Date().getFullYear();
    return Array.from({ length: n }, (_, i) => ({ value: String(y - i), label: `${y - i}년` }));
}
