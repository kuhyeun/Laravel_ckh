// 화면 안 목록 검색 ( 12-02 · KeywordField 와 같이 ) — 서버를 거치지 않는 목록( 창 안에서 거르기 )
//   pick : { 조건 키 : (줄) => 글자 } · field 가 '' 이면 모든 조건 중 하나에 · 띄어 쓴 낱말은 모두 들어 있어야 ( 대소문자 무시 )
export function matchKeyword(row, keyword, field, pick) {
    const words = String(keyword ?? '').trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (!words.length) return true;
    const keys = field ? [field] : Object.keys(pick);
    const hay = keys.map(k => String(pick[k]?.(row) ?? '')).join('\n').toLowerCase();
    return words.every(w => hay.includes(w));
}
