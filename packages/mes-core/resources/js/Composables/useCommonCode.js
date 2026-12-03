import { reactive, ref, onMounted } from 'vue';
import { route } from 'ziggy-js';

// 공통코드 조회 ( GET /common/codes ) + 그룹 단위 캐시
//   같은 페이지 세션 안에서는 한 번만 요청한다. 코드관리에서 저장·삭제하면 clearCommonCodeCache() 로 비운다.
//   12-03 : 화면 · 창이 열릴 때( useCommonCode 의 load ) 30초 넘게 묵은 그룹은 다시 받는다 · 규격 고르기는 펼칠 때 3초 ( SpecPicker )
const cache = new Map();   // group_key → Promise<[{ key, name, value }]>
const cachedAt = new Map(); // group_key → 받은 시각 ( ms · 12-03 — refreshIfStale )

export async function fetchCommonCodes( groups ) {
    const missing = groups.filter( g => !cache.has( g ) );

    if( missing.length ) {
        const request = window.axios.get( route( 'common.codes' ), { params: { groups: missing } } )
            .then( ({ data }) => data.codes ?? {} );

        missing.forEach( g => {
            const p = request.then( codes => codes[g] ?? [] );
            // 실패한 요청은 캐시에 남기지 않음 ( 다음 호출에서 재시도 )
            p.catch( () => { cache.delete( g ); cachedAt.delete( g ); } );
            cache.set( g, p );
            cachedAt.set( g, Date.now() );
        });
    };

    const lists = await Promise.all( groups.map( g => cache.get( g ) ) );
    return Object.fromEntries( groups.map( (g, i) => [ g, lists[i] ] ) );
}

export function clearCommonCodeCache( groups = null ) {
    if( groups ) {
        groups.forEach( g => { cache.delete( g ); cachedAt.delete( g ); } );
    } else {
        cache.clear();
        cachedAt.clear();
    };
}

// 받은 지 maxAgeMs 가 지난 그룹만 비운다 → 다음 fetch 가 새로 받는다 ( 12-03 )
//   다른 화면 · 저장에서 서버 코드가 늘었을 수 있을 때 ( 예 : 품목 저장이 새 규격을 코드에 더함 ) — 규격 고르기를 펼칠 때
//   반환 : 비운 것이 있으면 true
export function expireCommonCodes( groups, maxAgeMs = 3000 ) {
    const now = Date.now();
    const stale = groups.filter( g => cache.has( g ) && now - ( cachedAt.get( g ) ?? 0 ) > maxAgeMs );
    stale.forEach( g => { cache.delete( g ); cachedAt.delete( g ); } );
    return stale.length > 0;
}

/**
 * 화면에서 사용
 *   const { codes, options } = useCommonCode( ['UNIT'] );
 *   <BaseSelect :options="options('UNIT')" v-model="form.spec_unit" />
 * @param {string[]} groups - 조회할 코드 그룹키
 */
export function useCommonCode( groups ) {
    const codes   = reactive( Object.fromEntries( groups.map( g => [ g, [] ] ) ) );
    const loading = ref( false );
    const error   = ref( null );

    // BaseSelect 옵션 형식 [{ value, label }] ( value = 코드키 )
    const options = ( group ) => ( codes[group] ?? [] ).map( c => ({ value: c.key, label: c.name }) );

    // 코드키 → 코드명 ( 그리드 formatter 등 )
    const nameOf = ( group, key ) => ( codes[group] ?? [] ).find( c => c.key === key )?.name ?? key;

    async function load() {
        loading.value = true;
        error.value   = null;
        // 창 · 화면이 열릴 때 30초 넘게 묵은 그룹은 새로 받는다 ( 12-03 — 다른 사람 · 다른 탭이 코드관리를 바꿨거나
        //   품목 저장이 규격 · 재질 코드를 더했을 때, 페이지를 새로고침하기 전까지 옛 목록이 보였다 ) — 같은 창 안 여러 칸은 한 번만
        expireCommonCodes( groups, 30000 );
        try {
            Object.assign( codes, await fetchCommonCodes( groups ) );
        } catch( e ) {
            error.value = e;
        } finally {
            loading.value = false;
        }
    }

    onMounted( load );

    return { codes, options, nameOf, loading, error, reload: load };
}
