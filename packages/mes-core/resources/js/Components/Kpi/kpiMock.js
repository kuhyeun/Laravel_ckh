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

// ---- 기간 칸 ----
//   DAY : 고른 달의 날짜 · WEEK : 고른 달 끝에서 거꾸로 12주 · MONTH : 고른 달까지 12개월
//   오늘 뒤의 칸은 비운다 ( 아직 오지 않은 날 )
export function buckets(month, unit) {
    const [y, m] = month.split('-').map(Number);
    const today  = new Date(); today.setHours(0, 0, 0, 0);
    const out = [];
    if (unit === 'DAY') {
        const days = new Date(y, m, 0).getDate();
        for (let d = 1; d <= days; d++) {
            const at = new Date(y, m - 1, d);
            out.push({ key: `${month}-${String(d).padStart(2, '0')}`, label: `${d}일`, future: at > today, off: at.getDay() === 0 });
        }
    } else if (unit === 'WEEK') {
        const end = new Date(y, m, 0);
        for (let i = 11; i >= 0; i--) {
            const at = new Date(end); at.setDate(end.getDate() - i * 7 - ((end.getDay() + 6) % 7));
            out.push({ key: `W${at.toISOString().slice(0, 10)}`, label: `${at.getMonth() + 1}/${at.getDate()}주`, future: at > today });
        }
    } else {
        for (let i = 11; i >= 0; i--) {
            const at = new Date(y, m - 1 - i, 1);
            out.push({ key: `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}`, label: `${String(at.getFullYear()).slice(2)}.${at.getMonth() + 1}`, future: at > today });
        }
    }
    return out;
}

// 앞 기간 ( 지난달 · 지난 12주 앞 · 지난해 같은 12개월 ) — 카드의 「지난 기간」
const prevMonth = (month) => { const [y, m] = month.split('-').map(Number); const d = new Date(y, m - 2, 1); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`; };

/**
 * 한 KPI 의 예시 데이터
 * @return {{ trend: Array<{label, future, value, cell}>, total: object, prevTotal: object, rows: Array<{name, cell, value}> }}
 */
export function mockKpi(key, month, unit, dim) {
    const def   = { ...KPI_DEFS[key], key };
    const scale = unit === 'DAY' ? 1 : unit === 'WEEK' ? 6 : 26;
    const make  = (mo) => buckets(mo, unit).map(b => {
        if (b.future) return { label: b.label, future: true, value: null, cell: null };
        const r = rng(seedOf(`${key}|${unit}|${b.key}`));
        const c = cell(def, r, b.off ? 0.15 : scale);
        return { label: b.label, future: false, value: valueOf(def, c), cell: c };
    });
    const trend     = make(month);
    const done      = trend.filter(t => !t.future);
    const total     = sumOf(def, done.map(t => t.cell));
    const prev      = make(prevMonth(month)).filter(t => !t.future);
    const prevTotal = prev.length ? sumOf(def, prev.map(t => t.cell)) : null;

    // 나눠 보기 : 이름마다 한 줄 · 합이 전체와 같게 맞추지는 않는다 ( 샘플 )
    const names = NAMES[dim] ?? [];
    const rows  = names.map(name => {
        const r = rng(seedOf(`${key}|${month}|${unit}|${dim}|${name}`));
        const c = cell(def, r, (scale * done.length) / names.length);
        return { name, cell: c, value: valueOf(def, c) };
    });
    return { def, trend, total, prevTotal, rows };
}

// 기간 고르기 : 이번 달부터 거꾸로 12개월
export function monthOptions() {
    const d = new Date(); d.setDate(1);
    return Array.from({ length: 12 }, (_, i) => {
        const at = new Date(d.getFullYear(), d.getMonth() - i, 1);
        const v  = `${at.getFullYear()}-${String(at.getMonth() + 1).padStart(2, '0')}`;
        return { value: v, label: `${at.getFullYear()}년 ${at.getMonth() + 1}월` };
    });
}
