# MES DB ERD 페이지 만들기 — docs/erd/README.md
#   python erd_gen.py <schema.json> <erd.html>   ( schema.json = dump_schema.php 가 뽑은 것 · 보통은 make.sh 로 )
#   영역 나누기 = DOMAINS · 이름으로 추정하는 관계 = ALIAS — 새 표를 만들면 DOMAINS 에 넣는다 ( 안 넣으면 「시스템 · 권한」에 붙고 경고 )
import json, html, re, sys, collections, datetime

SRC = sys.argv[1]
OUT = sys.argv[2]
d = json.load(open(SRC, encoding='utf-8'))

tabs = {t['t']: t['c'] for t in d['tabs']}
cols = collections.defaultdict(list)
for c in d['cols']:
    cols[c['t']].append(c)

SKIP_TABLES = {'cache', 'cache_locks', 'migrations', 'sessions'}

DOMAINS = [
    ('master', '기준정보', 'item partner partner_site partner_contact item_partner item_set_line process process_equipment warehouse lead_time drawing_version tool_info calc_def'),
    ('bom', 'BOM · 라우팅', 'bom bom_line bom_line_substitute bom_change_log routing routing_line routing_line_equipment routing_change_log'),
    ('sales', '수주 · 현물수정', 'sales_order sales_order_line sales_order_change_log repair_link'),
    ('purchase', '구매', 'purchase_request purchase_request_line purchase_order purchase_order_line purchase_order_line_source purchase_order_line_request'),
    ('stock', '재고 · LOT', 'stock_txn stock_txn_line stock_ledger stock_balance lot lot_rule lot_seq lot_title_log tool_txn'),
    ('plan', '생산계획 · 작업지시', 'production_plan production_plan_source work_order_sheet work_order work_order_source work_order_date_log work_order_material wo_stock'),
    ('op', '공정 실적', 'work_order_op work_order_op_equipment work_order_op_worker work_order_op_session work_order_op_run work_order_op_run_idle work_order_run_input wip_txn'),
    ('subcon', '외주', 'subcon_order subcon_order_line subcon_issue subcon_issue_lot subcon_receipt'),
    ('quality', '품질', 'inspection inspection_lot inspection_measure inspection_item inspection_spec inspection_spec_item defect nonconform_action claim claim_line gauge gauge_check'),
    ('ship', '출하', 'shipment shipment_line shipment_pick invoice invoice_line'),
    ('equip', '설비', 'equipment equipment_check equipment_layout'),
    ('doc', '라벨 · 문서 · 첨부', 'barcode_label label_template label_print_log doc_folder doc_seq doc_template attachment'),
    ('system', '시스템 · 권한', 'account_member account_menu_permission permission_template permission_template_menu system_menu system_menu_option system_code_group system_code system_config system_config_history system_config_override user_grid_setting activity_log notice notification notification_pref'),
]
dom_of = {}
for key, name, ts in DOMAINS:
    for t in ts.split():
        dom_of[t] = key
missing = [t for t in tabs if t not in dom_of and t not in SKIP_TABLES]
if missing:
    print('UNASSIGNED', missing)
    DOMAINS[-1] = (DOMAINS[-1][0], DOMAINS[-1][1], DOMAINS[-1][2] + ' ' + ' '.join(missing))
    for t in missing:
        dom_of[t] = 'system'
dom_name = {k: n for k, n, _ in DOMAINS}

# ---- 관계 : 외래키 + 이름으로 추정 ----
ALIAS = {
    'run_idx': 'work_order_op_run', 'sheet_idx': 'work_order_sheet', 'parent_lot_idx': 'lot', 'to_warehouse_idx': 'warehouse',
    'repair_line_idx': 'stock_txn_line', 'repair_run_idx': 'work_order_op_run', 'repair_work_order_idx': 'work_order',
    'account_idx': 'account_member', 'op_equipment_idx': 'work_order_op_equipment', 'template_idx': 'permission_template',
    'label_idx': 'barcode_label', 'site_idx': 'partner_site', 'parent_idx': None, 'child_item_idx': 'item',
    'operator_idx': 'account_member', 'manager_idx': 'account_member', 'base_item_idx': 'item', 'substitute_of_idx': 'work_order_material',
    'parent_work_order_idx': 'work_order', 'parent_folder_idx': 'doc_folder', 'base_bom_idx': 'bom', 'base_routing_idx': 'routing',
    'default_partner_idx': 'partner', 'reverses_idx': 'stock_ledger', 'reversed_by_idx': 'stock_ledger',
}
AUDIT = {'create_account_idx', 'update_account_idx', 'canceled_by', 'created_by', 'updated_by', 'approved_by'}
fk = {}
for f in d['fk']:
    fk[(f['t'], f['c'])] = (f['rt'], True)
pk = {}
for t, cs in cols.items():
    for c in cs:
        if c['k'] == 'PRI':
            pk.setdefault(t, []).append(c['c'])
for t, cs in cols.items():
    if t in SKIP_TABLES:
        continue
    for c in cs:
        n = c['c']
        if (t, n) in fk or n in AUDIT or not n.endswith('_idx') or n in pk.get(t, []):
            continue
        target = ALIAS.get(n, n[:-4]) if n in ALIAS else n[:-4]
        if n == 'parent_idx':
            target = t
        if target and target in tabs and target not in SKIP_TABLES:
            fk[(t, n)] = (target, False)

# ---- 보여 줄 컬럼 : PK · 관계 · 번호 · 상태 · 구분 · 수량 ----
KEYISH = re.compile(r'(_no|^status|_status|_type|^kind|^qty|_qty|_code|_name|_key)$')
def shown(t):
    out = []
    extra = 0
    for c in cols[t]:
        n = c['c']
        if n in AUDIT or n in ('create_datetime', 'update_datetime'):
            continue
        ref = fk.get((t, n))
        if c['k'] == 'PRI':
            out.append((n, 'pk', None))
        elif ref:
            out.append((n, 'fk' if ref[1] else 'ref', ref[0]))
        elif KEYISH.search(n) and extra < 5:
            out.append((n, 'col', None))
            extra += 1
    return out

def esc(s):
    return html.escape(str(s or ''), quote=True)

def tw(s, size=12):
    w = 0
    for ch in s:
        w += size * (1.0 if ord(ch) > 0x2e80 else 0.58)
    return w

def clip(s, width, size=12):
    if tw(s, size) <= width:
        return s
    while s and tw(s + '…', size) > width:
        s = s[:-1]
    return s + '…'

BW, HH, RH = 268, 44, 19

def draw_domain(key):
    ts = [t for t in tabs if dom_of.get(t) == key and t not in SKIP_TABLES]
    seq = [t for k, n, s in DOMAINS if k == key for t in s.split() if t in tabs]
    inner = collections.defaultdict(set)   # 자식 → 부모 ( 같은 영역 )
    for (t, c), (rt, real) in fk.items():
        if dom_of.get(t) == key and dom_of.get(rt) == key and rt != t:
            inner[t].add(rt)
    depth = {}
    def dep(t, seen=()):
        if t in depth:
            return depth[t]
        if t in seen:
            return 0
        ps = [p for p in inner[t] if p != t]
        v = 0 if not ps else 1 + max(dep(p, seen + (t,)) for p in ps)
        depth[t] = v
        return v
    for t in seq:
        dep(t)
    maxd = max(depth.values()) if depth else 0
    # 관계가 하나도 없는 표는 마지막 칸 오른쪽에 모은다
    linked = set(inner) | {p for ps in inner.values() for p in ps}
    colsx = collections.defaultdict(list)
    for t in seq:
        c = depth[t] if t in linked else maxd + 1 if linked else 0
        colsx[c].append(t)
    # 한 칸에 너무 많으면 둘로 나눈다
    ncol = max(colsx) + 1 if colsx else 1
    layout = []
    for c in range(ncol):
        items = colsx.get(c, [])
        hsum = sum(HH + RH * len(shown(t)) + 26 for t in items)
        if hsum > 1500 and len(items) > 2:
            half = (len(items) + 1) // 2
            layout.append(items[:half]); layout.append(items[half:])
        else:
            layout.append(items)
    layout = [l for l in layout if l]
    GAP = 120
    pos = {}
    H = 0
    for i, items in enumerate(layout):
        y = 20
        for t in items:
            h = HH + RH * len(shown(t))
            pos[t] = (20 + i * (BW + GAP), y, h)
            y += h + 26
        H = max(H, y)
    W = 20 + len(layout) * (BW + GAP) - GAP + 20 + 60
    parts = []
    edges = []
    for t in seq:
        x, y, h = pos[t]
        rows = shown(t)
        for i, (n, kind, ref) in enumerate(rows):
            if kind in ('fk', 'ref') and ref and dom_of.get(ref) == key:
                if ref == t:
                    yy = y + HH + RH * i + RH / 2
                    edges.append(f'<path d="M{x+BW} {yy} h26 v-{RH*0.9:.0f} h-26" class="e {"" if kind=="fk" else "d"}" marker-end="url(#ah{key})"/>')
                    continue
                px, py, ph = pos[ref]
                y1 = y + HH + RH * i + RH / 2
                y2 = py + 22
                if px + BW <= x:
                    x1, x2 = x, px + BW
                    mx = (x1 + x2) / 2
                    p = f'M{x1} {y1:.0f} C{mx:.0f} {y1:.0f} {mx:.0f} {y2:.0f} {x2} {y2:.0f}'
                elif px >= x + BW:
                    x1, x2 = x + BW, px
                    mx = (x1 + x2) / 2
                    p = f'M{x1} {y1:.0f} C{mx:.0f} {y1:.0f} {mx:.0f} {y2:.0f} {x2} {y2:.0f}'
                else:   # 같은 칸 : 오른쪽으로 돌아간다
                    x1 = x2 = x + BW
                    bend = x + BW + 40 + (abs(y1 - y2) / 30)
                    p = f'M{x1} {y1:.0f} C{bend:.0f} {y1:.0f} {bend:.0f} {y2:.0f} {x2} {y2:.0f}'
                edges.append(f'<path d="{p}" class="e {"" if kind=="fk" else "d"}" marker-end="url(#ah{key})"><title>{esc(t)}.{esc(n)} → {esc(ref)}</title></path>')
        comment = tabs.get(t, '')
        parts.append(f'<g class="tb" id="t-{esc(t)}"><rect x="{x}" y="{y}" width="{BW}" height="{h}" rx="6" class="box"/>'
                     f'<rect x="{x}" y="{y}" width="{BW}" height="{HH}" rx="6" class="hd"/><rect x="{x}" y="{y+HH-6}" width="{BW}" height="6" class="hd"/>'
                     f'<text x="{x+10}" y="{y+18}" class="tn">{esc(t)}</text>'
                     f'<text x="{x+10}" y="{y+35}" class="tc">{esc(clip(comment, BW-20, 11))}<title>{esc(comment)}</title></text>')
        for i, (n, kind, ref) in enumerate(rows):
            yy = y + HH + RH * i + 14
            mark = {'pk': 'PK', 'fk': 'FK', 'ref': 'ref', 'col': ''}[kind]
            parts.append(f'<text x="{x+10}" y="{yy}" class="k {kind}">{mark}</text><text x="{x+40}" y="{yy}" class="cn {kind}">{esc(clip(n, 130))}</text>')
            if ref and dom_of.get(ref) != key:
                parts.append(f'<text x="{x+BW-10}" y="{yy}" class="xr" text-anchor="end">→ {esc(clip(ref, 92, 11))}<title>{esc(ref)} ( {esc(dom_name.get(dom_of.get(ref), ""))} )</title></text>')
    svg = (f'<svg viewBox="0 0 {W:.0f} {H:.0f}" width="{W:.0f}" role="img" aria-label="{esc(dom_name[key])} 영역 표 {len(seq)}개와 관계">'
           f'<defs><marker id="ah{key}" viewBox="0 0 10 10" refX="9" refY="5" markerWidth="7" markerHeight="7" orient="auto-start-reverse"><path d="M0 0L10 5L0 10z" fill="currentColor"/></marker></defs>'
           + ''.join(edges) + ''.join(parts) + '</svg>')
    return seq, svg

# ---- 영역 사이 관계 수 ( 전체 지도 ) ----
cross = collections.Counter()
for (t, c), (rt, real) in fk.items():
    a, b = dom_of.get(t), dom_of.get(rt)
    if a and b and a != b and t not in SKIP_TABLES and rt not in SKIP_TABLES:
        cross[tuple(sorted((a, b)))] += 1
# 배치 : 흐름 순서로 3줄
GRID = {
    'system': (0, 0), 'master': (1, 0), 'bom': (2, 0), 'equip': (3, 0), 'doc': (4, 0),
    'sales': (0, 1), 'plan': (1, 1), 'op': (2, 1), 'subcon': (3, 1), 'quality': (4, 1),
    'purchase': (0, 2), 'stock': (1.5, 2), 'ship': (3, 2),
}
NW, NH, GX, GY = 190, 76, 240, 150
counts = collections.Counter(dom_of[t] for t in tabs if t not in SKIP_TABLES)
def center(k):
    gx, gy = GRID[k]
    return 40 + gx * GX + NW / 2, 30 + gy * GY + NH / 2
ov = []
mx = max(cross.values())
for (a, b), n in sorted(cross.items(), key=lambda x: x[1]):
    (x1, y1), (x2, y2) = center(a), center(b)
    w = 1 + 6 * n / mx
    ov.append(f'<line x1="{x1:.0f}" y1="{y1:.0f}" x2="{x2:.0f}" y2="{y2:.0f}" class="ol" stroke-width="{w:.1f}"><title>{esc(dom_name[a])} ↔ {esc(dom_name[b])} : 관계 {n}</title></line>')
for k, gpos in GRID.items():
    cx, cy = center(k)
    hub = k in ('master', 'stock', 'plan')
    ov.append(f'<a href="#{k}"><g class="on{" hub" if hub else ""}"><rect x="{cx-NW/2:.0f}" y="{cy-NH/2:.0f}" width="{NW}" height="{NH}" rx="10"/>'
              f'<text x="{cx:.0f}" y="{cy-2:.0f}" text-anchor="middle" class="onn">{esc(dom_name[k])}</text>'
              f'<text x="{cx:.0f}" y="{cy+22:.0f}" text-anchor="middle" class="onc">표 {counts[k]}개</text></g></a>')
OW = 40 + 4 * GX + NW + 40
OH = 30 + 2 * GY + NH + 30
overview = f'<svg viewBox="0 0 {OW} {OH}" role="img" aria-label="업무 영역 {len(DOMAINS)}개와 영역 사이 관계 수 — 선이 굵을수록 관계가 많다">' + ''.join(ov) + '</svg>'

n_tables = sum(counts.values())
n_fk = sum(1 for v in fk.values() if v[1])
n_ref = sum(1 for v in fk.values() if not v[1])
top_cross = sorted(cross.items(), key=lambda x: -x[1])[:5]

sections = []
nav = []
for k, name, _ in DOMAINS:
    seq, svg = draw_domain(k)
    nav.append(f'<a href="#{k}">{esc(name)} <span>{len(seq)}</span></a>')
    rows = ''.join(f'<tr><td><code>{esc(t)}</code></td><td>{esc(tabs.get(t, ""))}</td></tr>' for t in seq)
    sections.append(f'<section id="{k}"><h2>{esc(name)}</h2><p class="sub">표 {len(seq)}개 · 다른 영역을 가리키는 칸은 오른쪽에 「→ 표 이름」</p>'
                    f'<figure><div class="scroll fig">{svg}</div><figcaption>{esc(name)} 영역의 표와 관계. 실선은 DB 외래키, 점선은 컬럼 이름으로 추정한 관계( 외래키 없이 코드로만 지키는 것 ).</figcaption></figure>'
                    f'<details><summary>표 목록</summary><table class="stack"><thead><tr><th>표</th><th>설명</th></tr></thead><tbody>{rows}</tbody></table></details></section>')

top_html = ''.join(f'<li><span class="bar" style="width:{n / top_cross[0][1] * 100:.0f}%"></span><b>{esc(dom_name[a])} ↔ {esc(dom_name[b])}</b> <em>{n}</em></li>' for (a, b), n in top_cross)

page = f'''<!DOCTYPE html>
<html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>MES DB ERD</title>
<meta name="claude:search" content="MES 데이터베이스의 개체 관계도(ERD). 업무 영역별로 표와 외래키 · 추정 관계를 상자와 화살표로 그렸고, 맨 위에 영역 사이 관계 지도가 있다. 표 이름 검색과 영역 목록으로 이동할 수 있다.">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@500;700&family=Inter:wght@400;600&family=Noto+Sans+KR:wght@400;600;700&display=swap" rel="stylesheet">
<style>
:root{{color-scheme:light dark;--bg:light-dark(#dff1f7,#06222e);--ink:light-dark(#06222e,#dff1f7);--mut:light-dark(#4a6873,#8fb3bf);--card:light-dark(#ffffff,#0c3242);--line:light-dark(#9cc3d0,#2b5a6b);--acc:#ff2e7e;--hd:light-dark(#06222e,#dff1f7);--hdi:light-dark(#dff1f7,#06222e)}}
:root[data-theme=light]{{color-scheme:light}}:root[data-theme=dark]{{color-scheme:dark}}
*{{box-sizing:border-box;min-width:0}}
body{{margin:0;background:var(--bg);color:var(--ink);font:16px/1.55 Inter,"Noto Sans KR",system-ui,sans-serif;overflow-x:clip}}
pre,.scroll{{overflow-x:auto}}.scroll a{{flex:none}}code{{overflow-wrap:anywhere}}html{{scroll-padding-top:72px}}
main{{max-width:1240px;margin:0 auto;padding:0 20px 60px}}
h1,h2{{font-family:"Space Grotesk","Noto Sans KR",sans-serif;line-height:1.05;margin:0}}
h1{{font-size:clamp(32px,5vw,50px);font-weight:700}}
h2{{font-size:30px;margin-top:56px}}
.top{{display:grid;grid-template-columns:minmax(0,1.6fr) minmax(0,1fr);gap:28px;align-items:center;padding:32px 0 8px}}
@media(max-width:820px){{.top{{grid-template-columns:minmax(0,1fr)}}}}
.lead{{font-size:17px;color:var(--mut);max-width:60ch;margin:14px 0 18px}}
.nums{{display:flex;flex-wrap:wrap;gap:22px;margin:0 0 18px}}
.nums div{{display:flex;flex-direction:column}}.nums b{{font:700 40px/1 "Space Grotesk",sans-serif}}.nums span{{font-size:13px;color:var(--mut)}}
.ovw svg{{width:100%;height:auto;display:block}}
.ol{{stroke:var(--line)}}
.on rect{{fill:var(--card);stroke:var(--line);stroke-width:1.5}}.on.hub rect{{stroke:var(--acc);stroke-width:2.5}}
.on:hover rect{{stroke:var(--acc)}}
.onn{{font:600 21px Inter,"Noto Sans KR",sans-serif;fill:var(--ink)}}.onc{{font:17px Inter,"Noto Sans KR",sans-serif;fill:var(--mut)}}
.links h3{{font-size:14px;margin:0 0 8px;color:var(--mut);font-weight:600}}
.links ul{{list-style:none;margin:0;padding:0;display:grid;gap:8px}}
.links li{{position:relative;padding:6px 10px;background:var(--card);border-radius:6px;font-size:14px;overflow:hidden}}
.links .bar{{position:absolute;inset:0 auto 0 0;background:color-mix(in srgb,var(--acc) 16%,transparent)}}
.links b,.links em{{position:relative}}.links em{{float:right;font-style:normal;font-weight:700;color:var(--acc)}}
nav{{position:sticky;top:0;z-index:5;background:var(--bg);border-bottom:1px solid var(--line);padding:8px 0;margin-top:10px}}
nav .row{{display:flex;gap:6px;flex-wrap:nowrap;align-items:center;padding:6px 4px 10px}}
nav a{{flex:none;color:var(--ink);text-decoration:none;font-size:14px;padding:8px 12px;border-radius:999px;background:var(--card);min-height:40px;display:inline-flex;align-items:center;gap:6px}}
nav a span{{color:var(--mut);font-size:12px}}nav a:hover,nav a:focus-visible{{outline:2px solid var(--acc)}}
@media(max-width:900px){{nav{{position:static}}}}
.find{{display:flex;gap:10px;align-items:center;margin:14px 0 0;flex-wrap:wrap}}
.find input{{font:16px Inter,"Noto Sans KR",sans-serif;padding:10px 12px;border-radius:8px;border:1px solid var(--line);background:var(--card);color:var(--ink);width:min(360px,100%);min-height:44px}}
.find input:focus-visible{{outline:2px solid var(--acc)}}
#hits{{font-size:14px;color:var(--mut)}}#hits a{{color:var(--ink);margin-right:10px}}
.legend{{display:flex;gap:20px;flex-wrap:wrap;font-size:14px;color:var(--mut);margin-top:12px}}
.legend svg{{vertical-align:middle;margin-right:6px}}
.sub{{color:var(--mut);margin:6px 0 12px;font-size:14px}}
figure{{margin:0}}.fig{{background:var(--card);border-radius:10px;padding:6px}}
.fig svg{{display:block;max-width:none;height:auto;color:var(--mut)}}
figcaption{{font-size:13px;color:var(--mut);margin-top:6px}}
.box{{fill:var(--card);stroke:var(--line)}}.hd{{fill:var(--hd)}}
.tn{{font:700 13px "Space Grotesk",Inter,sans-serif;fill:var(--hdi)}}.tc{{font:11px Inter,"Noto Sans KR",sans-serif;fill:var(--hdi);opacity:.8}}
.k{{font:600 10px Inter,sans-serif;fill:var(--mut)}}.k.pk{{fill:var(--acc)}}
.cn{{font:12px Inter,sans-serif;fill:var(--ink)}}.cn.pk{{font-weight:700}}.cn.col{{fill:var(--mut)}}
.xr{{font:11px Inter,sans-serif;fill:var(--mut)}}
.e{{fill:none;stroke:currentColor;stroke-width:1.3}}.e.d{{stroke-dasharray:5 4}}
.tb.hit .box{{stroke:var(--acc);stroke-width:3}}
details{{margin-top:10px}}summary{{cursor:pointer;font-size:14px;color:var(--mut);min-height:32px}}
table{{border-collapse:collapse;width:100%;font-size:14px;margin-top:6px}}td,th{{text-align:left;padding:6px 10px;border-bottom:1px solid var(--line)}}
.note{{font-size:13px;color:var(--mut);margin-top:40px}}
@media(max-width:600px){{table{{font-size:13px}}.stack thead{{display:none}}.stack tr{{display:grid;padding-block:10px}}.stack td{{display:flow-root;border:0;padding:3px 0;padding-inline-start:8em;text-align:start}}.stack td::before{{content:attr(data-l);float:inline-start;width:7.5em;margin-inline-start:-8em;white-space:normal}}.stack td:empty{{display:none}}}}
</style><script>new MutationObserver(()=>{{for(const c of document.querySelectorAll('.stack td:not([data-l])')){{let i=0,p=c;while(p=p.previousElementSibling)i+=p.colSpan;c.dataset.l=c.closest('table').rows[0].cells[i]?.textContent||''}}}}).observe(document,{{childList:true,subtree:true}})</script></head><body>
<main>
<div class="top">
<div>
<h1>MES 데이터베이스는 품목 · 재고 · 작업지시를 축으로 이어진다</h1>
<p class="lead">업무 표 {n_tables}개를 영역 {len(DOMAINS)}개로 나눠 그렸습니다. 영역 지도의 선이 굵을수록 두 영역을 잇는 관계가 많고, 분홍 테두리는 가장 많이 참조되는 축입니다. 상자를 누르면 그 영역 그림으로 갑니다.</p>
<div class="nums"><div><b>{n_tables}</b><span>업무 표</span></div><div><b>{n_fk}</b><span>DB 외래키</span></div><div><b>{n_ref}</b><span>이름으로 추정한 관계</span></div></div>
<div class="ovw">{overview}</div>
</div>
<div class="links"><h3>영역 사이 관계가 많은 곳</h3><ul>{top_html}</ul>
<p class="sub" style="margin-top:14px">기준정보( 품목 · 거래처 · 창고 · 공정 )는 거의 모든 영역이 가리킵니다. 재고 · LOT 는 구매 입고 · 생산 투입 · 출하 · 현물수정이 모두 지나가는 곳입니다.</p></div>
</div>
<nav><div class="row scroll">{"".join(nav)}</div></nav>
<div class="find"><input id="q" type="search" placeholder="표 이름으로 찾기 ( 예 : repair_link )" aria-label="표 이름으로 찾기"><span id="hits"></span></div>
<div class="legend">
<span><svg width="40" height="10"><line x1="0" y1="5" x2="40" y2="5" stroke="currentColor" stroke-width="1.5"/></svg>DB 외래키 ( FK )</span>
<span><svg width="40" height="10"><line x1="0" y1="5" x2="40" y2="5" stroke="currentColor" stroke-width="1.5" stroke-dasharray="5 4"/></svg>이름으로 추정 ( ref — 코드가 지킨다 )</span>
<span>화살표는 가리키는 표( 부모 ) 쪽 · 칸은 PK · 관계 · 번호 · 상태 · 수량만 추렸습니다</span>
</div>
{"".join(sections)}
<p class="note">개발 DB( {datetime.date.today().isoformat()} 기준 )의 information_schema 에서 생성( docs/erd/make.sh ). 작성자 · 수정자 칸( create_account_idx 등 )과 Laravel 내부 표( cache · cache_locks · migrations · sessions )는 뺐습니다. 「추정」 관계는 <code>xxx_idx</code> 이름이 표 이름과 맞는 것만 잡았습니다 — ref_type + ref_idx 처럼 여러 표를 가리키는 칸은 빠집니다.</p>
</main>
<script>{{
const q=document.getElementById('q'),hits=document.getElementById('hits');
const all=[...document.querySelectorAll('.tb')];
q.addEventListener('input',()=>{{
  const v=q.value.trim().toLowerCase();
  all.forEach(g=>g.classList.remove('hit'));
  hits.textContent='';
  if(!v)return;
  const found=all.filter(g=>g.id.slice(2).includes(v)).slice(0,12);
  found.forEach(g=>g.classList.add('hit'));
  if(!found.length){{hits.textContent='없음';return}}
  found.forEach(g=>{{const a=document.createElement('a');a.href='#'+g.closest('section').id;a.textContent=g.id.slice(2);a.addEventListener('click',e=>{{e.preventDefault();g.scrollIntoView({{block:'center',inline:'center',behavior:'smooth'}})}});hits.appendChild(a)}});
}});
}}</script>
</body></html>'''
open(OUT, 'w', encoding='utf-8').write(page)
print('tables', n_tables, 'fk', n_fk, 'ref', n_ref, 'bytes', len(page.encode('utf-8')))
