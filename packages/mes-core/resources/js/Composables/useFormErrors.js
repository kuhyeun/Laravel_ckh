// 저장 실패 처리 ( 공통 · 11-23 ) — 창( 모달 ) · 패널의 입력 칸 오류
//   const { errors, errorMsg, clear, handle } = useFormErrors(['qty', 'inspected_at', 'defects']);
//   try { … } catch (e) { handle(e, '저장하지 못했습니다.'); }
//
//   422 : errors = 서버 칸별 오류( FormField 가 Toast + 포커스 + 빨간 테두리 · 12-11 ) · shown 에 없는 칸의 문구는 errorMsg 로 모아 Toast ( 줄바꿈 )
//         shown 은 칸 이름 또는 앞부분 — 'defects' 면 'defects.0.qty' 도 칸 아래에서 보인다고 본다
//   403 : errorMsg = forbidden ( 기본 '권한이 없습니다.' ) · 그 밖 : 서버 message 또는 fallback
//   errorMsg 는 화면에 그리지 않는다 — 값이 들어오면 Toast ( 12-11 · toastErrors )
//   돌려주는 값 = 상태 코드 ( 422 면 탭을 옮기는 등 화면이 더 할 일이 있을 때 )
import { ref, watch } from 'vue';
import { withErrorRef } from '@core/Utils/errorRef';
import { message as toastMessage } from '@core/Utils/fieldErrorBus';

// 화면이 따로 가진 errorMsg ref 도 Toast 로 ( 12-11 ) — const errorMsg = ref(''); toastErrors(errorMsg);
export function toastErrors(msgRef) {
    watch(msgRef, v => { if (v) toastMessage(v); }, { flush: 'sync' });   // sync : 지우고 같은 문구를 바로 다시 넣어도 알린다
}

export function useFormErrors(shown = []) {
    const errors   = ref({});
    const errorMsg = ref('');
    toastErrors(errorMsg);

    const isShown = (key) => shown.some(s => key === s || key.startsWith(`${s}.`));

    function clear() {
        errors.value   = {};
        errorMsg.value = '';
    }

    function handle(e, fallback = '처리하지 못했습니다.', forbidden = '권한이 없습니다.') {
        const status = e?.response?.status;
        if (status === 422) {
            errors.value   = e.response.data.errors || {};
            errorMsg.value = Object.entries(errors.value).filter(([k]) => !isShown(k)).flatMap(([, v]) => v).join('\n');
        } else {
            errors.value   = {};
            errorMsg.value = status === 403 ? forbidden : withErrorRef(e?.response?.data?.message || fallback, e);   // 서버 오류면 오류 번호 ( 12-03 )
        }
        if (errorMsg.value) toastMessage(errorMsg.value);   // 같은 문구가 다시 와도 알린다
        return status;
    }

    // 그 칸의 첫 문구 ( 없으면 '' )
    const first = (key) => errors.value[key]?.[0] ?? '';

    return { errors, errorMsg, clear, handle, first };
}
