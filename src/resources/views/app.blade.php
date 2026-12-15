<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- 탭 이름 ( 12-15 ) = 자사정보관리 상호 · 비었거나 못 읽으면 .env APP_NAME( 기본 MES ) · 로그인 화면은 user/login.blade.php 「로그인」 그대로 --}}
    @php
        try { $tabTitle = trim((string) app(\MesCore\Basic\Services\PolicyService::class)->get('company.name')); } catch (\Throwable $e) { $tabTitle = ''; }
    @endphp
    <title inertia>{{ $tabTitle !== '' ? $tabTitle : config('app.name', 'MES') }}</title>
    @php $favicon = app(\MesCore\Config\Services\SiteConfigService::class)->faviconHref(); @endphp   {{-- 사이트설정 파비콘 · 없으면 기본 favicon.svg ( 12-15 ) --}}
    <link rel="icon" href="{{ $favicon['href'] }}" type="{{ $favicon['type'] }}">
    {{-- 왼쪽 메뉴 접힘 상태 복원 ( 11-25 ) — 저장은 TopFrame.vue toggleSidebar( localStorage 'sidebar-collapsed' ) · 화면이 뜨기 전에 붙여야 펼쳤다 접히는 움직임이 안 보인다 --}}
    <script>
        try { if (localStorage.getItem('sidebar-collapsed') === 'true') document.documentElement.classList.add('sidebar-collapsed'); } catch (e) {}
    </script>

    @routes
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @inertiaHead
</head>
<body class="bg-gray-100">
    @inertia
</body>
</html>
