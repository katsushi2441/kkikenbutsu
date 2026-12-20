#!/usr/bin/env python3
"""公開したデモ（https://proto.exbridge.jp/kkikenbutsu/）を、ブラウザで通しで確かめる。
見本のデータ → AI の下書き（SDS を貼る）→ 品物を保存（SDS の PDF つき）→ 入出庫 → 倍数 → 印刷 → CSV。
  /usr/bin/python3 tests/live_check.py [URL]
訪問者ごとの置き場で動くので、ほかの人のデモには影響しない（2日で消える）。撮影は outputs/shots/live_*.png。
"""
import pathlib
import re
import sys
import tempfile

from playwright.sync_api import sync_playwright

URL = sys.argv[1] if len(sys.argv) > 1 else "https://proto.exbridge.jp/kkikenbutsu/kkikenbutsu.php"
SHOTS = pathlib.Path(__file__).resolve().parent.parent / "outputs" / "shots"
SHOTS.mkdir(parents=True, exist_ok=True)
errors, n = [], [0]
SDS = """安全データシート（試験）
1. 製品名：試験用洗浄剤B　会社名：見本化学株式会社
9. 物理的及び化学的性質　沸点：82 ℃　引火点：12 ℃（タグ密閉式）
15. 適用法令　消防法：第4類引火性液体、アルコール類（危険等級Ⅱ）"""


def check(what, got, want):
    n[0] += 1
    ok = got == want
    print(f"  {'OK' if ok else 'NG'}  {what}: {got!r}" + ("" if ok else f"（答え {want!r}）"))
    if not ok:
        errors.append(what)


pdf = pathlib.Path(tempfile.mkdtemp()) / "sds_test.pdf"
pdf.write_bytes(b"%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[]/Count 0>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n")
with sync_playwright() as p:
    b = p.chromium.launch()
    ctx = b.new_context(viewport={"width": 1280, "height": 900}, locale="ja-JP", accept_downloads=True)
    page = ctx.new_page()
    page.on("pageerror", lambda e: errors.append(f"JS: {e}"))
    page.goto(URL)
    check("見本の倍数", [r.split()[0] for r in page.locator("a.pl .ratio").all_inner_texts()], ["0.231", "0.853", "4.716", "0.065"])
    page.locator("a.pl", has_text="品質管理室").click()
    place = page.url
    page.goto(place.replace("p=place&id=", "p=item_edit&place="))
    page.fill("textarea[name=sds_text]", SDS)
    page.click("button:has-text('AI に下書きさせる')")
    page.wait_for_load_state(timeout=180000)
    body = page.inner_text("body")
    check("AI の下書きが入った", "AIから下書きを入れました" in body, True)
    check("　製品名", page.locator("input[name=name]").input_value(), "試験用洗浄剤B")
    check("　区分（アルコール類）", page.locator("#kb").input_value(), "4-alc")
    check("　引火点", page.locator("#fl").input_value(), "12")
    page.screenshot(path=str(SHOTS / "live_ai.png"), full_page=True)
    page.fill("input[name=q0]", "40")
    page.set_input_files("input[name=sds]", str(pdf))
    page.click("button[name=act][value=save]")
    page.wait_for_url(re.compile(r"p=item&id="))
    item = page.url
    check("SDS の PDF のリンク", page.locator("a", has_text="sds_test.pdf").count(), 1)
    r = ctx.request.get(URL + "?p=sds&id=" + item.split("id=")[1].split("&")[0])
    check("SDS の PDF が開く", (r.status, r.headers.get("content-type")), (200, "application/pdf"))
    page.goto(place)
    check("品質管理室の倍数 0.065＋40÷400＝0.165", page.locator(".ratio").first.inner_text().split()[0], "0.165")
    check("　判定（5分の1未満の上限0.2の8割以上）", page.locator(".lv").first.inner_text(), "超えそう")
    page.goto(item)
    page.select_option("select[name=kind]", "in")
    page.fill("input[name=q]", "20")
    page.click("button:has-text('記録する')")
    page.wait_for_url(re.compile(r"ok=1"))
    page.goto(place)
    check("20L 入れると 0.065＋60÷400＝0.215", page.locator(".ratio").first.inner_text().split()[0], "0.215")
    check("　判定", page.locator(".lv").first.inner_text(), "区分を超えた")
    page.screenshot(path=str(SHOTS / "live_place.png"), full_page=True)
    page.goto(place.replace("p=place&id=", "p=print&place="))
    check("印刷に倍数", "0.215 倍" in page.inner_text("body"), True)
    with page.expect_download() as dl:
        page.evaluate("u => { const a = document.createElement('a'); a.href = u; document.body.appendChild(a); a.click(); }", place.replace("p=place&id=", "p=csv&place="))
    txt = pathlib.Path(dl.value.path()).read_text(encoding="utf-8-sig")
    check("CSV に新しい品物", "試験用洗浄剤B" in txt, True)
    b.close()
print(f"\n確かめた数: {n[0]}  エラー: {errors or 'なし'}")
sys.exit(1 if errors else 0)
