<!DOCTYPE html>
{{-- 로그인 화면 ( 12-17 새 디자인 ) — 연회색 바탕 + 자사 로고 + 흰 카드 · Vite 앱과 따로라 모양은 이 파일 안에서 끝난다 --}}
@php
    $site    = app(\MesCore\Config\Services\SiteConfigService::class);
    $favicon = $site->faviconHref();    // 사이트설정 파비콘 · 없으면 기본 favicon.svg ( 12-15 )
    $brand   = $site->loginBrand();     // 자사정보관리 로고 · 상호 ( 없으면 첫 글자 네모 + 상호 · 상호도 없으면 MES )
@endphp
<html lang="ko">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>로그인</title>
    <link rel="icon" href="{{ $favicon['href'] }}" type="{{ $favicon['type'] }}">
    @vite('resources/css/fonts.css')
    <style>
        * { box-sizing: border-box; }
        body, input, button { font-family: 'Noto Sans KR', 'Malgun Gothic', sans-serif; }
        body { margin: 0; min-height: 100vh; padding: 32px 20px; background: #f3f4f6; color: #111827; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 28px; }
        svg { flex: none; fill: none; stroke: currentColor; stroke-width: 1.5; stroke-linecap: round; stroke-linejoin: round; }

        .brand { display: flex; align-items: center; justify-content: center; gap: 10px; max-width: 100%; font-size: 19px; font-weight: 700; }
        .brand img { display: block; height: 56px; width: auto; max-width: 280px; object-fit: contain; }
        .mark { flex: none; display: grid; place-items: center; width: 36px; height: 36px; border-radius: 8px; background: #2563eb; color: #fff; font-size: 17px; }

        .card { width: 100%; max-width: 400px; padding: 36px; border: 1px solid #e5e7eb; border-radius: 14px; background: #fff; }
        h1 { margin: 0 0 24px; font-size: 22px; font-weight: 700; line-height: 1.4; }
        .msg { display: flex; align-items: center; gap: 8px; margin: 0 0 18px; padding: 12px 14px; border-radius: 8px; font-size: 14px; line-height: 1.5; }
        .msg.error { background: #fef2f2; color: #b91c1c; }
        /* 입력을 시작하면 자리까지 접는다 — 입력칸이 갑자기 튀지 않게 짧게 */
        .msg.cleared { height: 0 !important; margin: 0; padding-top: 0; padding-bottom: 0; overflow: hidden; opacity: 0; visibility: hidden; transition: all .18s ease-out; }
        @media (prefers-reduced-motion: reduce) { .msg.cleared { transition: none; } }
        .msg.success { background: #f0fdf4; color: #166534; }

        .field { margin-bottom: 18px; }
        label { display: block; margin-bottom: 7px; font-size: 14px; font-weight: 500; color: #374151; }
        input { width: 100%; height: 46px; padding: 0 14px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #111827; font-size: 15px; }
        input:focus { outline: 2px solid #2563eb; outline-offset: -1px; }
        .has-error input:not(:focus) { border-color: #dc2626; }
        .password { position: relative; }
        .password input { padding-right: 48px; }
        .password input::-ms-reveal { display: none; }   /* Edge 자체 눈 단추와 겹치지 않게 */

        button { border: 0; cursor: pointer; }
        button:focus-visible { outline: 2px solid #1e3a8a; outline-offset: 2px; }
        .eye { position: absolute; top: 1px; right: 1px; display: grid; place-items: center; width: 44px; height: 44px; padding: 0; border-radius: 8px; background: transparent; color: #6b7280; }
        .eye:hover { color: #111827; }
        .eye:focus-visible { outline-offset: -4px; }
        .eye .off, .eye[aria-pressed="true"] .on { display: none; }
        .eye[aria-pressed="true"] .off { display: block; }
        .submit { width: 100%; height: 48px; margin-top: 6px; border-radius: 8px; background: #2563eb; color: #fff; font-size: 16px; font-weight: 700; }
        .submit:hover { background: #1d4ed8; }

        .help { margin: 0; font-size: 13px; color: #6b7280; }
    </style>
</head>
<body>
    <div class="brand">
        @if($brand['logo'])
            <img src="{{ $brand['logo'] }}" alt="{{ $brand['name'] }}">
        @else
            <span class="mark" aria-hidden="true">{{ $brand['mark'] }}</span>
            <span>{{ $brand['name'] }}</span>
        @endif
    </div>

    <main class="card">
        <h1>로그인</h1>
        
        {{-- 로그인 실패 · 빈 칸 --}}
        @if($errors->any())
            <p class="msg error" role="alert">
                <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 9v3.75m9-.75a9 9 0 1 1-18 0 9 9 0 0 1 18 0Zm-9 3.75h.008v.008H12v-.008Z"/></svg>
                <span>{{ $errors->first() }}</span>
            </p>
        @endif

        @if(session('success'))
            <p class="msg success" role="status">{{ session('success') }}</p>
        @endif

        <form method="POST" action="{{ route('user.login.process') }}" @class(['has-error' => $errors->any()])>
            @csrf

            <div class="field">
                <label for="user_id">아이디</label>
                <input id="user_id" type="text" name="user_id" value="{{ old('user_id') }}" autocomplete="username" required @if(!old('user_id')) autofocus @endif>
            </div>

            {{-- 실패하고 돌아오면 아이디는 남으니 비밀번호 칸부터 --}}
            <div class="field">
                <label for="password">비밀번호</label>
                <div class="password">
                    <input id="password" type="password" name="password" autocomplete="current-password" required @if(old('user_id')) autofocus @endif>
                    <button type="button" class="eye" id="eye" aria-label="비밀번호 보기" aria-pressed="false" title="비밀번호 보기">
                        <svg class="on" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M2.036 12.322a1.012 1.012 0 0 1 0-.639C3.423 7.51 7.36 4.5 12 4.5c4.638 0 8.573 3.007 9.963 7.178.07.207.07.431 0 .639C20.577 16.49 16.64 19.5 12 19.5c-4.638 0-8.573-3.007-9.963-7.178Z"/><path d="M15 12a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z"/></svg>
                        <svg class="off" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M3.98 8.223A10.477 10.477 0 0 0 1.934 12C3.226 16.338 7.244 19.5 12 19.5c.993 0 1.953-.138 2.863-.395M6.228 6.228A10.451 10.451 0 0 1 12 4.5c4.756 0 8.773 3.162 10.065 7.498a10.522 10.522 0 0 1-4.293 5.774M6.228 6.228 3 3m3.228 3.228 3.65 3.65m7.894 7.894L21 21m-3.228-3.228-3.65-3.65m0 0a3 3 0 1 0-4.243-4.243m4.242 4.242L9.88 9.88"/></svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="submit">로그인</button>
        </form>
    </main>

    <script>
        // 비밀번호 보기 / 숨기기
        document.getElementById('eye').addEventListener('click', function () {
            const input = document.getElementById('password');
            const show  = input.type === 'password';
            input.type = show ? 'text' : 'password';
            this.setAttribute('aria-pressed', show);
            this.title = show ? '비밀번호 숨기기' : '비밀번호 보기';
            input.focus();
        });

        // 실패 뒤 아이디 · 비밀번호를 고치기 시작하면 빨간 테두리와 메시지를 지운다 ( inputType 없음 = 브라우저 자동 채움 → 메시지를 읽기 전에 지워지지 않게 )
        const form = document.querySelector('form.has-error');
        form?.addEventListener('input', (e) => {
            if (!e.inputType) return;
            form.classList.remove('has-error');
            const msg = document.querySelector('.msg.error');
            msg.style.height = msg.offsetHeight + 'px';   // 지금 높이에서 0 으로 접히게
            msg.offsetHeight;                             // 높이를 먼저 적용
            msg.classList.add('cleared');
        });
    </script>
</body>
</html>
