<!-- 공통 검색바 — 화면정의 CMP-02 MesSearchBar
     - :model-value="search" : { date_basis, from, to, keyword } ( 화면이 칸을 더 넣어도 된다 — 슬롯의 칸은 같은 객체에 v-model )
       객체 안의 칸만 바꾸고 객체를 갈아 끼우지 않는다 → v-model 이 아니라 :model-value 로 넘긴다
       ( 12-03 · v-model="search" 로 묶으면 const reactive 라 컴파일러가 「v-model cannot update a const」 경고 — 동작은 같다 )
     - date-bases : 기간 기준 [{ value, label }] — 비우면 기간 칸이 없다. 하나면 고르는 칸 없이 이름만
     - 기간 기본값은 화면이 정하지 않는다 : 정책 ui.search_range_* ( GET /common/search-defaults )
       처음 열릴 때 from · to 가 비어 있으면 기본값을 채우고 search 를 한 번 쏜다 ( auto-search )
     - 주소에 ?kw= 가 있으면( 알림에서 온 화면 ) 그 값을 검색어로, 기간은 비우고 조회
     - 조회하지 않는다 — search · reset 을 쏘기만. 조회는 화면이
     - 슬롯 : default( 화면별 칸 — 상태 · 고객사 … ) — 검색 조건 · 검색어 앞에 놓인다
     - 높이는 모두 32px( md · 버튼과 같다 · 11-25 전 36px ) — 화면별 칸도 size 를 주지 않는다 ( 2026-10-30 )
     - 오른쪽 순서 : [ 화면별 칸 ] [ 검색 조건 ▾ ] [ 검색어 ] [ 조회 ] [ 초기화 ] ( 2026-10-30 · 스타일 가이드 §3 )
     - fields : 검색 조건 [{ value, label }] — 맨 앞 "통합검색"( '' )은 자동. v-model 의 search_field 로 ( 서버 SearchesKeyword )
       비우면 조건 칸이 없다 ( 통합검색만 )
     - stacked ( 11-23 ) : 기간은 윗줄, 화면별 칸 · 검색 조건 · 검색어 · [조회] [초기화] 는 아랫줄 — 칸이 많아 [초기화] 만 혼자 내려가던 화면용
     - 슬롯 prepend ( 12-08 ) : 맨 왼쪽 단추 자리 — 쓰면 나머지 칸은 오른쪽으로 붙는다 -->
<template>
    <div class="flex flex-wrap items-center gap-x-2 px-3 py-2 mb-3 border border-gray-200 bg-gray-50/70 shrink-0" :class="[stacked ? 'gap-y-0' : 'gap-y-2', $slots.prepend ? 'justify-end' : '']">
        <div v-if="$slots.prepend" class="mr-auto flex items-center gap-2"><slot name="prepend" /></div>
        <template v-if="dateBases.length">
            <BaseSelect v-if="dateBases.length > 1" v-model="model.date_basis" :options="dateBases" class="w-32" />
            <span v-else class="text-xs text-gray-500">{{ dateBases[0].label }}</span>
            <BaseDatePicker v-model="model.from" class="w-36" />
            <span class="text-gray-400">~</span>
            <BaseDatePicker v-model="model.to" class="w-36" />
            <div class="flex items-center gap-0.5">
                <button v-for="q in QUICK" :key="q.key" type="button" class="h-[30px] px-2.5 text-xs rounded border border-gray-300 bg-white text-gray-600 hover:bg-gray-50" @click="quick(q.key)">{{ q.label }}</button>
            </div>
            <span v-if="!stacked" class="w-px h-5 bg-gray-200 mx-1"></span>
            <!-- 줄 바꿈 : 줄 사이 = 이 칸 높이 8px 하나만 ( 세로 gap 을 끄고 — 켜 두면 빈 줄 위아래로 두 번 들어가 넓어진다 ) -->
            <div v-else class="basis-full h-2"></div>
        </template>

        <slot />
        <BaseSelect v-if="fields.length" v-model="model.search_field" :options="fieldOptions" class="w-32" />
        <BaseInput v-model="model.keyword" :placeholder="placeholder" :class="$slots.prepend ? 'w-44' : 'w-60'" @keyup.enter="emitSearch" />
        <BaseButton variant="primary" :disabled="showBusy" @click="emitSearch">조회</BaseButton>
        <BaseButton variant="secondary" @click="reset">초기화</BaseButton>
        <slot name="append"></slot>
        <FieldError :error="rangeError" />
    </div>
</template>

<script>
// 기본값은 페이지 세션 안에서 한 번만 받는다 ( 날짜가 바뀌는 자정 넘김은 새로고침으로 )
let defaultsPromise = null;
</script>

<script setup>
import { ymd } from '@core/Utils/calendar';
import { computed, onMounted } from 'vue';
import { route } from 'ziggy-js';
import { usePage } from '@inertiajs/vue3';
import { useDelayedBusy } from '@core/Composables/useDelayedBusy';
import BaseInput from '@core/Components/Base/BaseInput.vue';
import BaseDatePicker from '@core/Components/Base/BaseDatePicker.vue';
import BaseSelect from '@core/Components/Base/BaseSelect.vue';
import BaseButton from '@core/Components/Base/BaseButton.vue';
import FieldError from '@core/Components/Common/FieldError.vue';

const QUICK = [
    { key: 'today', label: '오늘' },
    // { key: 'week',  label: '이번 주' },
    // { key: 'month', label: '이번 달' },
];

const props = defineProps({
    dateBases:   { type: Array,   default: () => [] },
    placeholder: { type: String,  default: '검색어를 입력하세요' },
    fields:      { type: Array,   default: () => [] },   // 검색 조건 [{ value, label }] ( 통합검색은 자동 )
    loading:     { type: Boolean, default: false },
    autoSearch:  { type: Boolean, default: true },
    stacked:     { type: Boolean, default: false },   // 기간 윗줄 · 나머지 아랫줄 ( 11-23 )
    urlKeyword:  { type: Boolean, default: true },    // 주소 ?kw= 를 검색어로 ( 창 안의 검색바는 끈다 — 지금 화면의 검색어라서 )
    blank:       { type: Function, default: null },   // 초기화 때 화면별 칸의 값 ( 기간 · 검색어 말고 )
});
const emit  = defineEmits(['search', 'reset']);
const model = defineModel({ type: Object, required: true });

const fieldOptions = computed(() => [{ value: '', label: '통합검색' }, ...props.fields]);
if (model.value.search_field === undefined) model.value.search_field = '';

let today = null;   // 서버 기준 오늘
const inertiaPage = usePage();   // 화면 공용 값 ( searchDefaults · 12-04 )

// 조회 버튼 비활성은 조회가 길어질 때만 보인다 ( 빠른 조회에서 버튼이 깜빡이지 않도록 )
//   중복 조회는 emitSearch 에서 loading 으로 막는다
const showBusy = useDelayedBusy(() => props.loading);

function loadDefaults() {
    // 화면 공용 값에 있으면 묻지 않는다 ( 12-04 · HandleInertiaRequests searchDefaults — 목록 조회가 기다리지 않게 )
    const shared = inertiaPage.props.searchDefaults;
    if (shared?.from) return Promise.resolve(shared);
    defaultsPromise ??= window.axios.get(route('common.searchDefaults'))
        .then(({ data }) => data)
        .catch((e) => { defaultsPromise = null; throw e; });
    return defaultsPromise;
}

async function applyDefaults() {
    if (!props.dateBases.length) return;
    try {
        const d = await loadDefaults();
        today = d.today;
        model.value.from = d.from;
        model.value.to   = d.to;
    } catch (e) {
        // 기본값을 못 받으면 기간 없이 ( 전체 ) — 조회는 막지 않는다
        model.value.from = '';
        model.value.to   = '';
    }
    if (!model.value.date_basis) model.value.date_basis = props.dateBases[0].value;
}

const rangeError = computed(() => (model.value.from && model.value.to && model.value.from > model.value.to) ? '시작일이 종료일보다 늦습니다.' : '');

function emitSearch() {
    if (rangeError.value || props.loading) return;
    emit('search');
}

async function reset() {
    if (props.blank) Object.assign(model.value, props.blank());
    model.value.keyword = '';
    model.value.search_field = '';
    if (props.dateBases.length) model.value.date_basis = props.dateBases[0].value;
    await applyDefaults();
    emit('reset');
    emit('search');
}

// 빠른 기간 ( 이번 주 = 월 ~ 일 )
function quick(key) {
    const base = today ? new Date(today + 'T00:00:00') : new Date();
    let from = new Date(base), to = new Date(base);
    if (key === 'week') {
        const dow = (base.getDay() + 6) % 7;   // 월 = 0
        from.setDate(base.getDate() - dow);
        to = new Date(from); to.setDate(from.getDate() + 6);
    } else if (key === 'month') {
        from = new Date(base.getFullYear(), base.getMonth(), 1);
        to   = new Date(base.getFullYear(), base.getMonth() + 1, 0);
    }
    model.value.from = ymd(from);   // 공용 날짜 글자 ( Utils/calendar )
    model.value.to   = ymd(to);
    emitSearch();
}

// 주소의 ?kw= ( 알림을 눌러 온 화면 — 문서 번호 ) : 검색어로 넣고 기간은 비운다( 전체 ) ( 11-13 )
function keywordFromUrl() {
    try {
        return new URLSearchParams(window.location.search).get('kw')?.trim() || '';
    } catch (e) {
        return '';
    }
}

onMounted(async () => {
    const kw = props.urlKeyword ? keywordFromUrl() : '';
    if (kw) {
        model.value.keyword = kw;
        model.value.search_field = '';
        if (props.dateBases.length) {
            model.value.from = '';
            model.value.to   = '';
            if (!model.value.date_basis) model.value.date_basis = props.dateBases[0].value;
        }
    } else if (props.dateBases.length && !model.value.from && !model.value.to) {
        await applyDefaults();
    }
    if (props.autoSearch) emit('search');
});
</script>
