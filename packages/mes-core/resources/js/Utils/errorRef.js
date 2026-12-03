// 오류 번호 ( 12-03 ) — 서버 오류( 500 대 )의 요청 번호( 응답 머리 X-Request-Id · 서버 RequestId )를 오류 문구 끝에 붙인다
//   업체가 「오류 번호 r-…」 만 알려 주면 서버 로그( sql.log · error.log )에서 그 요청을 바로 찾는다
//   refOf( e )       : axios 오류에서 번호 ( 500 대만 · 없으면 '' )
//   withErrorRef( t, e ) : 문구 + 번호 줄 — e 가 없으면 방금( 3초 안 ) 받은 서버 오류의 번호 ( bootstrap.js 가로채기가 기억 )
//   이미 번호가 든 문구는 그대로 ( 두 번 붙지 않게 )
let last = { id: '', at: 0 };

export function refOf(e) {
    const r = e?.response;
    if (!r || r.status < 500) return '';
    return r.headers?.['x-request-id'] || '';
}

export function rememberErrorRef(e) {
    const id = refOf(e);
    if (id) last = { id, at: Date.now() };
}

export function withErrorRef(text, e = null) {
    const id = e ? refOf(e) : (Date.now() - last.at <= 3000 ? last.id : '');
    if (!id || String(text ?? '').includes(id)) return text;
    if (!e) last = { id: '', at: 0 };   // 한 번만
    return `${text}\n( 오류 번호 ${id} — 문의할 때 알려 주세요 )`;
}
