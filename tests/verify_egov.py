#!/usr/bin/env python3
"""同梱の法令データ（public/kkikenbutsu_table.php）を、e-Gov 法令API の条文と突き合わせる。

  /usr/bin/python3 tests/verify_egov.py            … e-Gov から取って比べる（取った条文は outputs/egov/ に残す）
  /usr/bin/python3 tests/verify_egov.py --offline  … 前に取った outputs/egov/ の条文で比べる

確かめること:
  1. 危険物の規制に関する政令 別表第三 の全行（類・品名・性質・指定数量・単位）が、表と一字一句同じ
  2. 消防法 別表第一 の品名と、政令第一条の品名が、品名の一覧にすべてある
  3. 第4類の品名の定義（引火点の境目）の文が、消防法 別表第一 備考にそのままある
違いがあれば 1 で終わる。
"""
import base64
import json
import pathlib
import re
import subprocess
import sys
import urllib.request
import xml.etree.ElementTree as ET

ROOT = pathlib.Path(__file__).resolve().parent.parent
OUT = ROOT / "outputs" / "egov"
OUT.mkdir(parents=True, exist_ok=True)
LAWS = {"seirei": "334CO0000000306", "shobo": "323AC1000000186"}
KAN = str.maketrans("〇一二三四五六七八九", "0123456789")
bad = []


def fetch(law_id):
    p = OUT / f"{law_id}.json"
    if "--offline" not in sys.argv:
        u = f"https://laws.e-gov.go.jp/api/2/law_data/{law_id}?response_format=json&law_full_text_format=xml"
        req = urllib.request.Request(u, headers={"User-Agent": "kkikenbutsu-verify/1.0"})
        with urllib.request.urlopen(req, timeout=90) as r:
            p.write_bytes(r.read())
    d = json.loads(p.read_text(encoding="utf-8"))
    rev = d["revision_info"]
    print(f"  {rev['law_title']}  版 {rev['law_revision_id']}  更新 {rev['updated']}")
    return ET.fromstring(base64.b64decode(d["law_full_text"]))


def text(e):
    return re.sub(r"\s+", "", "".join(e.itertext()))


def appdx(root, title):
    for t in root.iter("AppdxTable"):
        tt = t.find("AppdxTableTitle")
        if tt is not None and text(tt).startswith(title):
            return t
    raise SystemExit(f"{title} が見つからない")


php = subprocess.run(["php", "-r", "require 'public/kkikenbutsu_table.php'; echo json_encode(['t'=>array_values(kk_table()),'h'=>kk_hinmei_list()], JSON_UNESCAPED_UNICODE);"],
                     cwd=ROOT, capture_output=True, text=True, check=True)
mine = json.loads(php.stdout)
print("e-Gov から取得:")
seirei, shobo = fetch(LAWS["seirei"]), fetch(LAWS["shobo"])

# 1. 別表第三
rows = []
rui = unit = ""
hin = ""
for tr in appdx(seirei, "別表第三").iter("TableRow"):
    cols = [text(c) for c in tr.findall("TableColumn")]
    if cols[0] == "類別":
        continue
    if re.match(r"^第.類$", cols[0]):
        rui, cols = cols[0], cols[1:]
        hin = ""
    m = re.match(r"^(キログラム|リットル)(.*)$", cols[-1])
    if m:
        unit, cols[-1] = m.group(1), m.group(2)
    if len(cols) == 3:
        hin, sei, qty = cols
    else:  # 品名の欄が上の行とつながっている（第一石油類の水溶性液体など）
        sei, qty = cols
    if len(cols) == 3 and hin == "" and sei == "" and rui != "第六類":
        pass
    rows.append((rui, hin, sei, int(qty.translate(KAN).replace("、", "")), "kg" if unit == "キログラム" else "L"))
NUM = {"第一類": 1, "第二類": 2, "第三類": 3, "第四類": 4, "第五類": 5, "第六類": 6}
egov = [(NUM[r[0]], r[1], r[2], r[3], r[4]) for r in rows]
ours = [(t["rui"], t["hinmei"], t["seishitsu"], t["qty"], t["unit"]) for t in mine["t"]]
print(f"\n1. 別表第三: e-Gov {len(egov)} 行 / 同梱 {len(ours)} 行")
for i in range(max(len(egov), len(ours))):
    a = egov[i] if i < len(egov) else None
    b = ours[i] if i < len(ours) else None
    mark = "OK" if a == b else "違う"
    if a != b:
        bad.append(f"別表第三 {i + 1}行目: e-Gov {a} / 同梱 {b}")
    print(f"  {mark}  {a}")

# 2. 品名
print("\n2. 品名（消防法 別表第一・政令第一条）")
t1 = appdx(shobo, "別表第一")
art1 = None
for a in seirei.find(".//MainProvision").iter("Article"):
    if a.get("Num") == "1":
        art1 = a
        break
for tr in t1.iter("TableRow"):
    cols = tr.findall("TableColumn")
    if text(cols[0]) == "類別":
        continue
    n = NUM[text(cols[0])]
    items = []
    for it in cols[2].iter("Sentence"):
        s = re.sub(r"^[一二三四五六七八九十]+", "", text(it))   # 先頭の号の番号（一　塩素酸塩類）を外す
        if "その他のもので政令で定めるもの" in s:
            continue
        items.append(s)
    if not items:
        bad.append(f"第{n}類の品名を条文から読めなかった")
    ours_h = {re.sub(r"\s+", "", k) for k in mine["h"][str(n)].keys()}
    for s in items:
        ok = s in ours_h
        if not ok:
            bad.append(f"第{n}類の品名「{s}」が一覧に無い")
        print(f"  {'OK' if ok else '無い'}  第{n}類 {s}")
for para in art1.iter("Paragraph"):
    pn = para.get("Num")
    n = {"1": 1, "2": 3, "3": 5, "4": 6}[pn]
    its = [text(i.find("ItemSentence")) for i in para.iter("Item")]
    if not its:  # 項に号が無い（塩素化けい素化合物・ハロゲン間化合物）
        s = text(para.find("ParagraphSentence"))
        its = [re.search(r"は、(.+)とする。", s).group(1)]
    ours_h = {re.sub(r"\s+", "", k) for k in mine["h"][str(n)].keys()}
    for s in its:
        ok = s in ours_h
        if not ok:
            bad.append(f"政令第一条 第{n}類の品名「{s}」が一覧に無い")
        print(f"  {'OK' if ok else '無い'}  政令第一条 第{n}類 {s}")

# 3. 第4類の定義（kk_guess_class4 の境目）
print("\n3. 第4類の品名の定義（別表第一 備考）")
rem = text(t1.find(".//Remarks"))
need = [
    "特殊引火物とは、ジエチルエーテル、二硫化炭素その他一気圧において、発火点が一〇〇度以下のもの又は引火点が零下二〇度以下で沸点が四〇度以下のものをいう。",
    "第一石油類とは、アセトン、ガソリンその他一気圧において引火点が二一度未満のものをいう。",
    "第二石油類とは、灯油、軽油その他一気圧において引火点が二一度以上七〇度未満のものをいい",
    "第三石油類とは、重油、クレオソート油その他一気圧において引火点が七〇度以上二〇〇度未満のものをいい",
    "第四石油類とは、ギヤー油、シリンダー油その他一気圧において引火点が二〇〇度以上二五〇度未満のものをいい",
    "動植物油類とは、動物の脂肉等又は植物の種子若しくは果肉から抽出したものであつて、一気圧において引火点が二五〇度未満のものをいい",
    "引火性固体とは、固形アルコールその他一気圧において引火点が四〇度未満のものをいう。",
]
for s in need:
    ok = s in rem
    if not ok:
        bad.append("備考の文が見つからない: " + s)
    print(f"  {'OK' if ok else '無い'}  {s[:46]}…")
# 第10条第2項（倍数の合算）
for a in shobo.find(".//MainProvision").iter("Article"):
    if a.get("Num") == "10":
        s = text(a)
        ok = "それぞれの危険物の数量を当該危険物の指定数量で除し、その商の和が一以上となるときは" in s
        print(f"  {'OK' if ok else '無い'}  消防法第十条第二項（商の和が一以上）")
        if not ok:
            bad.append("消防法第十条第二項の文が見つからない")

print("\n結果:", "すべて一致" if not bad else "\n  ".join(["違いあり"] + bad))
sys.exit(1 if bad else 0)
