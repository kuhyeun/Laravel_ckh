import { defineStore } from 'pinia';
import { ref } from 'vue';

export const useUiStore = defineStore('ui', () => {
    // State: 현재 페이지 제목을 저장하는 반응형 변수
    const title = ref( 'Top Frame Area' ); // 기본 제목

    // Action: 페이지 제목을 변경하는 함수
    function setTitle(newTitle) {
        title.value = newTitle;
    }

    // 왼쪽 메뉴 접힘 ( 12-07 ) — html.sidebar-collapsed( app.blade.php 가 화면이 뜨기 전에 붙인다 )와 같이 움직인다
    const collapsed = ref( document.documentElement.classList.contains('sidebar-collapsed') );
    function toggleSidebar() {
        collapsed.value = document.documentElement.classList.toggle('sidebar-collapsed');
        localStorage.setItem('sidebar-collapsed', collapsed.value);
    }

    return { title, setTitle, collapsed, toggleSidebar };
});
