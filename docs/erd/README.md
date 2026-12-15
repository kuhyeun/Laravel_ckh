# DB ERD

`erd.html` — 개발 DB 의 표와 관계를 업무 영역별로 그린 페이지 ( 브라우저로 바로 연다 · 파일 하나 )

- 맨 위 : 영역 지도( 선이 굵을수록 영역 사이 관계가 많다 · 상자를 누르면 그 영역 그림 ) · 관계가 많은 곳 순위
- 영역마다 그림 한 장 : 표 이름 · 한글 설명 · PK · 관계 칸 · 번호 · 상태 · 수량 칸만
  - 실선 = DB 외래키 / 점선 = `xxx_idx` 이름으로 추정한 관계( 외래키 없이 코드가 지킨다 )
  - 다른 영역을 가리키는 칸은 선 대신 오른쪽에 「→ 표 이름」
- 표 이름 검색 · 영역마다 [표 목록]
- 빠지는 것 : 작성자 · 수정자 칸( `create_account_idx` 등 ) · Laravel 내부 표( `cache` · `cache_locks` · `migrations` · `sessions` ) · `ref_type` + `ref_idx` 처럼 여러 표를 가리키는 칸
- 글꼴은 Google Fonts — 인터넷이 막힌 곳에서는 기본 글꼴로 보인다( 내용은 같다 )

## 다시 만들기

스키마가 바뀌면( 마이그레이션 뒤 ) :

```bash
bash docs/erd/make.sh
```

- Git Bash 또는 WSL · 컨테이너 `laravel_php` 가 떠 있어야 한다 · python 3 ( `python3` → `python` → `py` 순으로 찾는다 · 없으면 WSL 은 `sudo apt install python3` )
- 순서 : `dump_schema.php` 를 컨테이너에 넣어 tinker 로 `information_schema` 를 JSON 으로 뽑음 → `erd_gen.py` 가 `erd.html` 을 만듦 → JSON 지움

## 새 표를 만들었으면

- `erd_gen.py` 의 `DOMAINS` 에서 맞는 영역 줄에 표 이름을 더한다 ( 안 넣으면 「시스템 · 권한」에 붙고 `UNASSIGNED` 경고 )
- 외래키 없이 이름이 표와 다른 관계 칸( 예 : `run_idx` → `work_order_op_run` )은 `ALIAS` 에 더한다
- 새 영역을 만들면 `DOMAINS` 와 영역 지도 자리 `GRID` 둘 다에 넣는다

## 파일

| 파일 | 하는 일 |
|---|---|
| `erd.html` | 결과 페이지 |
| `make.sh` | 한 번에 다시 만들기 |
| `dump_schema.php` | 컨테이너 안에서 스키마 JSON 뽑기 ( tinker ) |
| `erd_gen.py` | JSON → HTML ( 영역 · 배치 · 관계 추정 · 그림 ) |
