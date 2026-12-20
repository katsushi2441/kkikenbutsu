#!/usr/bin/env python3
"""通しの試験: ログイン → 事業所 → 保管場所 → 品物（SDS の文から下書き・kg と比重・引火点が分からない品）→ 倍数 → 入出庫 → 引火点が分からない品
→ 印刷 → CSV → 倍数の計算 → 指定数量の表 → MCP（kkikenbutsu_mcp.php を手元のサーバーにつなぐ）→ スマホの幅 → デモ（見本のデータ）。

使い方（ポートは空きを ss -ltn で確かめてから）:
  tests/serve_local.sh 18345 &          … 合言葉ありの普通の置き方
  tests/serve_local.sh 18401 demo &     … デモ（置き場は outputs/local_demo）
  /usr/bin/python3 tests/e2e.py http://127.0.0.1:18345/kkikenbutsu.php [http://127.0.0.1:18401/kkikenbutsu.php]
撮影は outputs/shots/ に入る。JS のエラー・PHP の警告・答えの食い違いが出たら失敗にする。
"""
import csv
import io
import json
import pathlib
import re
import subprocess
import sys
import urllib.request

from playwright.sync_api import sync_playwright

URL = sys.argv[1] if len(sys.argv) > 1 else "http://127.0.0.1:18345/kkikenbutsu.php"
DEMO = sys.argv[2] if len(sys.argv) > 2 else ""
ROOT = pathlib.Path(__file__).resolve().parent.parent
SHOTS = ROOT / "outputs" / "shots"
SHOTS.mkdir(parents=True, exist_ok=True)
errors, checks = [], []

SDS = """安全データシート（見本）
1. 化学品及び会社情報　製品名：試験用トルエン
9. 物理的及び化学的性質
沸点：110.6 ℃
引火点：4 ℃（密閉式）
15. 適用法令
消防法：第4類引火性液体、第一石油類非水溶性液体（危険等級Ⅱ）
"""


def check(what, got, want):
    ok = got == want
    checks.append(ok)
    print(f"  {'OK' if ok else 'NG'}  {what}: {got!r}" + ("" if ok else f"（答え {want!r}）"))
    if not ok:
        errors.append(f"{what}: {got!r} != {want!r}")


def check_page(page, what):
    body = page.content()
    for pat in ("Warning</b>", "Fatal error", "Notice</b>", "Deprecated</b>", "Uncaught", "thrown in", "Stack trace"):
        if pat in body:
            errors.append(f"{what}: PHP {pat}")


def ratio_of(page):
    return page.locator(".ratio").first.inner_text().split()[0]


with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP", accept_downloads=True)
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))
    page.on("console", lambda m: m.type == "error" and errors.append(f"console: {m.text}"))
    page.on("dialog", lambda d: d.accept())
    page.goto(URL)
    page.fill("input[name=pass]", "localtest")
    page.click("button")
    print("1. 事業所と保管場所")
    page.goto(URL + "?p=site")
    page.fill("input[name=name]", "試験工場")
    page.fill("input[name=address]", "試験県試験市1-1")
    page.click("button:has-text('保存')")
    page.goto(URL + "?p=place_edit")
    page.fill("input[name=name]", "塗装場")
    page.select_option("select[name=kind]", "作業場")
    page.select_option("select[name=permit]", "shoryo")
    page.click("button:has-text('保存')")
    page.wait_for_url(re.compile(r"p=place&id="))
    place_a = page.url
    page.goto(URL + "?p=place_edit")
    page.fill("input[name=name]", "第2倉庫")
    page.select_option("select[name=permit]", "miman")
    page.click("button:has-text('保存')")
    page.wait_for_url(re.compile(r"p=place&id="))
    place_b = page.url
    check_page(page, "場所")

    print("2. 品物（SDS の文から下書き）")
    page.goto(place_a.replace("p=place&id=", "p=item_edit&place="))
    page.fill("textarea[name=sds_text]", SDS)
    page.click("button:has-text('SDS の文から読み取る')")
    page.wait_for_load_state()
    check_page(page, "SDS 読み取り")
    check("品名に入った値", page.locator("#hn").input_value(), "4|第一石油類")
    check("区分に入った値", page.locator("#kb").input_value(), "4-1n")
    check("引火点に入った値", page.locator("#fl").input_value(), "4")
    check("沸点に入った値", page.locator("input[name=boil]").input_value(), "110.6")
    page.screenshot(path=str(SHOTS / "item_sds.png"), full_page=True)
    page.fill("input[name=name]", "試験用トルエン")
    page.fill("input[name=container]", "18L 缶")
    page.fill("#pq", "18")
    page.fill("input[name=n0]", "5")
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=item&id="))
    item1 = page.url
    check("トルエン 18L×5缶の在庫", page.locator(".ratio").first.inner_text().replace("\n", " "), "90 L")

    print("3. 品物（kg で持つ第4類・比重で換算）")
    page.goto(place_a.replace("p=place&id=", "p=item_edit&place="))
    page.fill("input[name=name]", "試験用塗料")
    page.select_option("#hn", "4|第二石油類")
    page.select_option("#kb", "4-2n")
    page.fill("#fl", "30")
    page.select_option("#un", "kg")
    page.fill("input[name=sg]", "1.3")
    page.fill("input[name=q0]", "130")
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=item&id="))
    page.goto(place_a)
    check("塗装場の倍数 90÷200＋(130÷1.3)÷1,000＝0.45＋0.1", ratio_of(page), "0.550")
    check("　→ 区分の目安", page.locator(".band").first.inner_text(), "少量危険物")
    check("　→ 判定", page.locator(".lv").first.inner_text(), "範囲内")

    print("4. 品物（引火点が分からない・区分が未定）")
    page.goto(place_b.replace("p=place&id=", "p=item_edit&place="))
    page.fill("input[name=name]", "試験用防錆剤")
    page.fill("input[name=q0]", "4")
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=item&id="))
    page.goto(place_b)
    check("第2倉庫の倍数（区分が未定の品は入らない）", ratio_of(page), "0.000")
    check("　→ 倍数に入っていない品の注意", "倍数に入っていない品が 1件" in page.inner_text("body"), True)

    print("5. 入出庫と倍数の推移")
    page.goto(item1)
    page.select_option("select[name=kind]", "in")
    page.fill("input[name=n]", "3")
    page.fill("input[name=memo]", "納品")
    page.click("button:has-text('記録する')")
    page.wait_for_url(re.compile(r"ok=1"))
    check("18L×3缶を入れたあとの在庫", page.locator(".ratio").first.inner_text().replace("\n", " "), "144 L")
    page.goto(place_a)
    check("塗装場の倍数 144÷200＋0.1＝0.82", ratio_of(page), "0.820")
    check("　→ 判定（少量危険物の上限1倍の8割以上）", page.locator(".lv").first.inner_text(), "超えそう")
    page.goto(item1)
    page.select_option("select[name=kind]", "use")
    page.fill("input[name=q]", "10")
    page.click("button:has-text('記録する')")
    page.wait_for_url(re.compile(r"ok=1"))
    page.select_option("select[name=kind]", "use")
    page.fill("input[name=q]", "500")
    page.click("button:has-text('記録する')")
    page.wait_for_load_state()
    check("在庫より多く使うと止める", "より多くは減らせません" in page.inner_text(".err"), True)
    page.goto(place_a)
    check("10L使ったあと 134÷200＋0.1＝0.77", ratio_of(page), "0.770")
    check("倍数の推移のグラフがある", page.locator(".chart svg path").count(), 1)
    page.screenshot(path=str(SHOTS / "place.png"), full_page=True)
    page.goto(URL)
    check_page(page, "一覧")
    first = page.locator("a.pl b").first.inner_text()
    check("一覧の先頭（超えそうな場所が上）", first, "塗装場")
    page.screenshot(path=str(SHOTS / "home.png"), full_page=True)

    print("6. 引火点が分からない品")
    page.goto(URL + "?p=unknown")
    check_page(page, "unknown")
    check("引火点が分からない品に防錆剤が出る", "試験用防錆剤" in page.inner_text("body"), True)
    page.screenshot(path=str(SHOTS / "unknown.png"), full_page=True)

    print("7. 印刷と CSV")
    page.goto(place_a.replace("p=place&id=", "p=print&place="))
    check_page(page, "print")
    check("印刷に倍数の合計", "0.770 倍" in page.inner_text("body"), True)
    page.screenshot(path=str(SHOTS / "print.png"), full_page=True)
    page.pdf(path=str(SHOTS / "print.pdf"), format="A4")
    with page.expect_download() as dl:
        page.evaluate("u => { const a = document.createElement('a'); a.href = u; a.download = ''; document.body.appendChild(a); a.click(); }", URL + "?p=csv")
    rows = list(csv.reader(io.StringIO(pathlib.Path(dl.value.path()).read_text(encoding="utf-8-sig"))))
    check("CSV の行数（見出し＋品物3）", len(rows), 4)
    head = rows[0]
    tol = [r for r in rows if r[head.index("製品名")] == "試験用トルエン"][0]
    check("CSV のトルエンの倍数", tol[head.index("倍数")], "0.670")
    check("CSV のトルエンの指定数量", tol[head.index("指定数量")] + tol[head.index("指定数量の単位")], "200L")
    check("CSV の場所の倍数の合計", tol[head.index("場所の倍数の合計")], "0.770")

    print("8. 倍数の計算・指定数量の表")
    page.goto(URL + "?p=calc")
    check_page(page, "calc")
    check("計算（例：ガソリン100L＋灯油500L）", ratio_of(page), "1.000")
    page.locator("#ct tr.row .q").first.fill("50")
    check("ガソリンを50Lにすると 0.25＋0.5", ratio_of(page), "0.750")
    page.screenshot(path=str(SHOTS / "calc.png"), full_page=True)
    page.goto(URL + "?p=table")
    check_page(page, "table")
    check("指定数量の表の行数（別表第三は31行）", page.locator("table").first.locator("tr").count() - 1, 31)

    print("9. スマホの幅")
    m = b.new_context(viewport={"width": 390, "height": 844}, device_scale_factor=2, is_mobile=True, storage_state=ctx.storage_state())
    mp = m.new_page()
    mp.on("pageerror", lambda e: errors.append(f"JS(mobile): {e}"))
    for name, u in (("m_home", URL), ("m_place", place_a), ("m_item", item1), ("m_edit", item1.replace("p=item&", "p=item_edit&")), ("m_calc", URL + "?p=calc")):
        mp.goto(u)
        mp.screenshot(path=str(SHOTS / f"{name}.png"), full_page=True)
        sw = mp.evaluate("document.documentElement.scrollWidth")
        if sw > 392:
            errors.append(f"スマホで横にはみ出す（{name}）: {sw}px")
    print("  画面の横幅を確かめた（5画面）")

    if DEMO:
        print("10. デモ（見本のデータ）")
        d = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP")
        dp = d.new_page()
        dp.on("pageerror", lambda e: errors.append(f"JS(demo): {e}"))
        dp.goto(DEMO)
        check_page(dp, "demo")
        names = dp.locator("a.pl b").all_inner_texts()
        ratios = [r.split()[0] for r in dp.locator("a.pl .ratio").all_inner_texts()]
        check("デモの並び（超えた→超えそう→範囲内）", names, ["第2倉庫", "塗装場", "危険物倉庫", "品質管理室"])
        check("デモの倍数", ratios, ["0.231", "0.853", "4.716", "0.065"])
        dp.screenshot(path=str(SHOTS / "demo_home.png"), full_page=True)
        dp.locator("a.pl").nth(1).click()
        dp.screenshot(path=str(SHOTS / "demo_place.png"), full_page=True)
        dp.goto(DEMO.replace("kkikenbutsu.php", "index.php"))
        check_page(dp, "demo index")
        dp.screenshot(path=str(SHOTS / "demo_index.png"), full_page=True)
        mm = b.new_context(viewport={"width": 390, "height": 844}, is_mobile=True)
        mi = mm.new_page()
        mi.goto(DEMO.replace("kkikenbutsu.php", "index.php"))
        if mi.evaluate("document.documentElement.scrollWidth") > 392:
            errors.append("スマホで紹介ページが横にはみ出す")
    b.close()

print("11. MCP（手元の PC のブリッジ → サーバーの窓口）")
env = {"KKIKENBUTSU_URL": URL, "KKIKENBUTSU_TOKEN": "testtoken123", "PATH": "/usr/bin:/bin"}
msgs = [
    {"jsonrpc": "2.0", "id": 1, "method": "initialize", "params": {"protocolVersion": "2025-06-18"}},
    {"jsonrpc": "2.0", "method": "notifications/initialized"},
    {"jsonrpc": "2.0", "id": 2, "method": "tools/list"},
    {"jsonrpc": "2.0", "id": 3, "method": "tools/call", "params": {"name": "kk_places", "arguments": {}}},
    {"jsonrpc": "2.0", "id": 4, "method": "tools/call", "params": {"name": "kk_items", "arguments": {"needs_check": True}}},
    {"jsonrpc": "2.0", "id": 5, "method": "tools/call", "params": {"name": "kk_moves", "arguments": {"limit": 3}}},
    {"jsonrpc": "2.0", "id": 6, "method": "tools/call", "params": {"name": "kk_table", "arguments": {}}},
]
out = subprocess.run(["php", str(ROOT / "public/kkikenbutsu_mcp.php")], input="\n".join(json.dumps(m, ensure_ascii=False) for m in msgs) + "\n",
                     capture_output=True, text=True, env=env, timeout=60).stdout.strip().splitlines()
res = {j["id"]: j for j in map(json.loads, out)}
check("MCP の道具", [t["name"] for t in res[2]["result"]["tools"]], ["kk_places", "kk_place", "kk_items", "kk_moves", "kk_table"])
places = json.loads(res[3]["result"]["content"][0]["text"])["places"]
check("MCP kk_places の先頭", (places[0]["name"], places[0]["ratio"], places[0]["level"]), ("塗装場", 0.77, "ok"))
pid = places[0]["id"]
out2 = subprocess.run(["php", str(ROOT / "public/kkikenbutsu_mcp.php")], input=json.dumps({"jsonrpc": "2.0", "id": 7, "method": "tools/call", "params": {"name": "kk_place", "arguments": {"id": pid}}}) + "\n",
                      capture_output=True, text=True, env=env, timeout=60).stdout
pl = json.loads(json.loads(out2)["result"]["content"][0]["text"])
check("MCP kk_place の品物の倍数", sorted((i["name"], i.get("ratio")) for i in pl["items"]), [("試験用トルエン", 0.67), ("試験用塗料", 0.1)])
check("MCP kk_items（確かめが要る品）", [i["name"] for i in json.loads(res[4]["result"]["content"][0]["text"])], ["試験用防錆剤"])
check("MCP kk_moves の件数", len(json.loads(res[5]["result"]["content"][0]["text"])), 3)
check("MCP kk_table の行数", len(json.loads(res[6]["result"]["content"][0]["text"])["rows"]), 31)
bad = subprocess.run(["php", str(ROOT / "public/kkikenbutsu_mcp.php")], input=json.dumps({"jsonrpc": "2.0", "id": 8, "method": "tools/call", "params": {"name": "kk_places", "arguments": {}}}) + "\n",
                     capture_output=True, text=True, env=dict(env, KKIKENBUTSU_TOKEN="wrong"), timeout=60).stdout
check("MCP 合言葉が違うと断る", json.loads(bad)["result"]["isError"], True)
try:
    urllib.request.urlopen(urllib.request.Request(URL + "?api=mcp", data=b"{}", headers={"X-KKIKENBUTSU-Token": "wrong"}), timeout=10)
    code = 200
except urllib.error.HTTPError as e:
    code = e.code
check("窓口に違う合言葉 → HTTP 401", code, 401)

print(f"\n確かめた数: {len(checks)}（OK {sum(checks)}）")
print("エラー:", errors or "なし")
sys.exit(1 if errors else 0)
