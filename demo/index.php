<?php
// デモのトップ：Kurage 危険物 指定数量台帳 の説明。台帳の画面は kkikenbutsu.php
require (is_file(__DIR__ . '/kkikenbutsu_table.php') ? __DIR__ : dirname((string)$_SERVER['SCRIPT_FILENAME'])) . '/kkikenbutsu_table.php';   // 手元の試験ではリンクで置くので、開いた場所の表を読む
$url = 'https://proto.exbridge.jp/kkikenbutsu/';
$kapp = 'f5b6e025d5205bc7';   // kappstore の商品ID（出品したら入れる）
$title = '危険物の指定数量と倍数の計算｜第4類危険物の一覧と在庫台帳（Kurage 危険物 指定数量台帳）';
$desc = '消防法の危険物の在庫を保管場所ごとに記録し、指定数量の倍数を自動で計算する台帳システムのデモです。第4類（引火性液体）の品名と引火点、指定数量の一覧、少量危険物・製造所等の区分の目安、入出庫の記録と倍数の推移、消防への届出の資料の下書き（印刷・CSV）まで。';
$share = '【Kurage 危険物 指定数量台帳】危険物の在庫を保管場所ごとに記録して、指定数量の倍数を自動で計算する台帳システムのデモ。';
$faq = array(
    array('指定数量の倍数はどう計算しますか？', '同じ場所に置くそれぞれの危険物の数量を、その危険物の指定数量で割り、その商を足します。品名や指定数量が違う危険物が2つ以上あるときも、商の和が1以上なら指定数量以上の危険物を貯蔵・取り扱っているとみなされます（消防法第10条第2項）。たとえばガソリン100L（第一石油類・非水溶性、指定数量200L）と灯油500L（第二石油類・非水溶性、指定数量1,000L）なら、0.5＋0.5で1.0倍です。'),
    array('倍数が1以上になると何が必要ですか？', '指定数量以上の危険物は、製造所・貯蔵所・取扱所（製造所等）でなければ貯蔵・取扱いができません（消防法第10条第1項）。製造所等を置くには許可が要ります（第11条）。指定数量未満の危険物の貯蔵・取扱いの基準は、市町村の火災予防条例で決まっています（第9条の4）。多くの市町村では、指定数量の5分の1以上・指定数量未満を「少量危険物」として届出の対象にしています。'),
    array('少量危険物の範囲は全国で同じですか？', '同じとは限りません。指定数量未満の危険物の扱いは市町村の条例で決まるので、届出の要否や基準は所轄の消防に確認してください。このシステムの区分の表示は、倍数から出した目安です。下限の倍数（初めは5分の1）は設定で変えられます。'),
    array('引火点が分からない品はどうなりますか？', '第4類の品名（第一石油類・第二石油類など）は引火点で決まるので、引火点が分からないと指定数量が決まりません。そうした品は「引火点が分からない品」の一覧に出て、区分が決まるまで倍数に入らないことを画面に示します。SDS（安全データシート）の「物理的及び化学的性質」と「適用法令」の欄で確かめます。'),
    array('kg で持っている第4類の品も数えられますか？', '数えられます。第4類の指定数量はリットル、ほかの類はキログラムなので、単位が違う品は比重を入れると換算して倍数に入れます。比重が無い品は、換算できない品として画面に出します。'),
    array('AI は何をしますか？', 'SDS の文章を貼ると、消防法の類・品名・性質と引火点を読み取って、品物の登録の下書きを作ります。保存するのは人です。AI を使わなくても、SDS の「適用法令」の決まった書き方から読み取る機能があり、台帳と計算はすべて動きます。'),
    array('データはどこに置かれますか？', '自社のサーバーやレンタルサーバーに置いた PHP と SQLite のファイルに入ります。外部のクラウドサービスへは送りません（AI を社外のサービスにつないだときは、貼った SDS の文章だけが送られます）。'),
);
$ld = array('@context' => 'https://schema.org', '@graph' => array(
    array('@type' => 'WebPage', 'name' => $title, 'url' => $url, 'description' => $desc, 'inLanguage' => 'ja'),
    array('@type' => 'SoftwareApplication', 'name' => 'Kurage 危険物 指定数量台帳', 'applicationCategory' => 'BusinessApplication', 'operatingSystem' => 'Web（PHP）',
          'url' => $url, 'image' => $url . 'kkikenbutsu-ogp.png', 'description' => $desc, 'publisher' => array('@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/')),
    array('@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => array('@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array('@type' => 'Answer', 'text' => $q[1])), $faq)),
    array('@type' => 'BreadcrumbList', 'itemListElement' => array(
        array('@type' => 'ListItem', 'position' => 1, 'name' => 'デモ一覧', 'item' => 'https://proto.exbridge.jp/'),
        array('@type' => 'ListItem', 'position' => 2, 'name' => 'Kurage 危険物 指定数量台帳', 'item' => $url))),
));
function e($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
$t = kk_table();
$ex4 = array('4-tokushu' => 'ジエチルエーテル、二硫化炭素など', '4-1n' => 'ガソリンなど', '4-1w' => 'アセトンなど', '4-alc' => '炭素数1〜3の飽和一価アルコール', '4-2n' => '灯油、軽油など', '4-2w' => '', '4-3n' => '重油、クレオソート油など', '4-3w' => '', '4-4' => 'ギヤー油、シリンダー油など', '4-dosyoku' => '動植物から抽出した油');
$def4 = array('4-tokushu' => '発火点100℃以下、または引火点−20℃以下で沸点40℃以下', '4-1n' => '引火点21℃未満', '4-1w' => '引火点21℃未満', '4-alc' => '（組成で決まる）', '4-2n' => '引火点21℃以上70℃未満', '4-2w' => '引火点21℃以上70℃未満', '4-3n' => '引火点70℃以上200℃未満', '4-3w' => '引火点70℃以上200℃未満', '4-4' => '引火点200℃以上250℃未満', '4-dosyoku' => '引火点250℃未満');
?><!doctype html>
<html lang="ja"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= e($title) ?></title>
<meta name="description" content="<?= e($desc) ?>">
<link rel="canonical" href="<?= e($url) ?>">
<meta name="robots" content="index,follow,max-image-preview:large">
<meta name="color-scheme" content="light only">
<meta property="og:type" content="website"><meta property="og:site_name" content="株式会社エクスブリッジ">
<meta property="og:title" content="<?= e($title) ?>"><meta property="og:description" content="<?= e($desc) ?>">
<meta property="og:url" content="<?= e($url) ?>"><meta property="og:image" content="<?= e($url) ?>kkikenbutsu-ogp.png"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image"><meta name="twitter:image" content="<?= e($url) ?>kkikenbutsu-ogp.png">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
:root{--b:#c2410c;--bd:#8a2e08;--ink:#1d1a17;--mut:#6b625b;--line:#e6ddd5;--paper:#faf6f2}
*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}
body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",sans-serif;line-height:1.8}
img{max-width:100%;height:auto}a{color:var(--bd)}
.wrap{width:min(1060px,calc(100% - 32px));margin:0 auto}
header{background:#fff;border-bottom:1px solid var(--line)}
header .wrap{display:flex;align-items:center;gap:10px;padding:12px 0}
header a.brand{display:flex;align-items:center;gap:9px;color:var(--ink);text-decoration:none;font-weight:900}
.brand-mark{width:32px;height:32px;object-fit:contain}
.hero{display:grid;grid-template-columns:minmax(0,1.4fr) minmax(0,.8fr);gap:28px;align-items:center;padding:36px 0 18px}
.hero>*{min-width:0}
.eyebrow{display:inline-block;background:#fdeee4;color:var(--bd);border-radius:99px;padding:4px 12px;font-size:12.5px;font-weight:900}
h1{font-size:clamp(25px,5.4vw,40px);line-height:1.35;margin:12px 0}
.lead{color:var(--mut);font-size:16.5px;margin:0 0 14px}
.mascot{width:240px;height:auto;object-fit:contain;justify-self:center}
.btns{display:flex;gap:10px;flex-wrap:wrap}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--b);color:#fff;font-weight:900;text-decoration:none;padding:13px 24px;border-radius:999px;border:0;font-size:16px;font-family:inherit;cursor:pointer}
.btn.ghost{background:#fff;color:var(--bd);border:1.5px solid var(--b)}
.pshare{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin:0 0 18px}
.pshare .btn{padding:7px 15px;font-size:13.5px;background:#fff;color:var(--ink);border:1.5px solid #cfc4ba}
.pshare .btn.xb{background:#1d1a17;color:#fff;border-color:#1d1a17}.pshare .ok{font-size:13px;color:var(--bd);font-weight:800}
.hint{font-size:13px;color:var(--mut);margin-top:8px}
section{padding:22px 0}
h2{font-size:23px;margin:0 0 12px}
h3{font-size:17px;margin:0 0 6px}
.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:18px 20px;box-shadow:0 1px 2px rgba(29,26,23,.04);min-width:0}
.card p{margin:0;font-size:15px;color:#3b342e}
.tag{display:inline-block;font-size:12px;font-weight:900;color:var(--bd);background:#fdeee4;border-radius:99px;padding:2px 10px;margin-bottom:8px}
.rule{border-left:6px solid var(--b)}
.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch}
table{border-collapse:collapse;width:100%;font-size:14.5px;background:#fff}th,td{border:1px solid var(--line);padding:8px 10px;text-align:left;vertical-align:top}th{background:#f7f1ec;white-space:nowrap}td.n{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.calc{font-size:17px;background:#fff;border:1px solid var(--line);border-radius:14px;padding:14px 18px}
.steps{counter-reset:s;display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}
.steps .card::before{counter-increment:s;content:counter(s);display:inline-flex;width:30px;height:30px;border-radius:50%;background:var(--b);color:#fff;font-weight:900;align-items:center;justify-content:center;margin-bottom:8px}
details{background:#fff;border:1px solid var(--line);border-radius:12px;padding:12px 16px;margin:0 0 10px}
summary{font-weight:800;cursor:pointer}details p{margin:8px 0 0;color:#3b342e}
footer{padding:26px 0 36px;text-align:center;font-size:13px;color:var(--mut)}footer a{color:var(--mut)}
[hidden]{display:none!important}
@media(max-width:760px){.hero,.grid3,.grid2,.steps{grid-template-columns:minmax(0,1fr)}.mascot{width:170px}}
</style><script>(function(){var s=document.createElement("script");s.src="https://kurage.exbridge.jp/simpletrack.php?url="+encodeURIComponent(location.href)+"&ref="+encodeURIComponent(document.referrer);s.async=true;document.head.appendChild(s)})();</script></head><body>
<header><div class="wrap"><a class="brand" href="./"><img class="brand-mark" src="https://exbridge.jp/images/logo-mark-128.png" width="32" height="32" alt="株式会社エクスブリッジ">Kurage 危険物 指定数量台帳</a></div></header>
<main class="wrap">
<div class="hero">
  <div>
    <span class="eyebrow">消防法の危険物の在庫と、指定数量の倍数の管理に</span>
    <h1>危険物の在庫と指定数量の倍数を、保管場所ごとに。</h1>
    <p class="lead">倉庫・屋内貯蔵所・タンク・作業場ごとに危険物の在庫を記録すると、「数量 ÷ 指定数量」の和（指定数量の倍数）を自動で計算します。許可・届出の区分を超えそうな場所が一覧の上に出て、入れる・使う・捨てるたびに倍数の推移が残ります。</p>
    <div class="pshare">
      <a class="btn xb" target="_blank" rel="noopener" href="https://x.com/intent/post?<?= e(http_build_query(array('text' => $share, 'url' => $url . '#ref=x-share-kkikenbutsu'))) ?>">𝕏 Xで共有</a>
      <button class="btn cp" type="button" data-copy="<?= e($share . "\n" . $url . '#ref=copy-kkikenbutsu') ?>">紹介文とURLをコピー</button>
      <span class="ok" hidden>コピーしました</span>
    </div>
    <div class="btns"><a class="btn" href="kkikenbutsu.php">デモを開く</a></div>
    <p class="hint">デモには、架空の塗装工場の見本（保管場所4か所・品物16件・入出庫の記録）が入っています。品物を足したり、入出庫を記録したりして試せます（あなた専用で、2日で消えます）。</p>
  </div>
  <img class="mascot" src="https://kurage.exbridge.jp/images/kurage-mascot-cutout.png" width="240" height="240" alt="Kurage のマスコット">
</div>

<section><h2>できること</h2><div class="grid3">
  <div class="card"><span class="tag">場所の台帳</span><h3>事業所 → 保管場所ごとに</h3><p>倉庫・屋内貯蔵所・タンク・作業場などを登録し、場所ごとに許可・届出の区分（製造所等・少量危険物・5分の1未満など）と許可の倍数を記録します。</p></div>
  <div class="card"><span class="tag">品物の台帳</span><h3>類・品名・引火点・容器・SDS</h3><p>製品名・メーカー・消防法の類と品名・水溶性かどうか・引火点・容器と1個あたりの量・在庫を記録し、SDS の PDF を添えます。</p></div>
  <div class="card"><span class="tag">倍数の計算</span><h3>指定数量の倍数を自動で</h3><p>危険物の規制に関する政令 別表第三の指定数量を同梱。場所ごとに「数量 ÷ 指定数量」を足し、kg で持っている第4類も比重で換算します。</p></div>
  <div class="card"><span class="tag">区分の目安</span><h3>超えそうな場所を上に</h3><p>倍数から、指定数量以上・少量危険物・5分の1未満の目安を出し、記録した区分を超えた場所・超えそうな場所を一覧の上に出します。</p></div>
  <div class="card"><span class="tag">入出庫</span><h3>倍数の推移が残る</h3><p>入れる・使う・捨てる・棚卸しで在庫が動き、そのときの場所の倍数が記録に残ります。場所ごとに倍数の推移をグラフで見られます。</p></div>
  <div class="card"><span class="tag">届出の下書き</span><h3>印刷と CSV</h3><p>場所ごとの危険物の一覧（類・品名・性質・数量・指定数量・倍数）を印刷・CSV で出せます。消防への届出の資料の下書きに使えます。</p></div>
</div></section>

<section><h2>指定数量の倍数の計算</h2>
<p>同じ場所に置く危険物は、それぞれの数量をその指定数量で割った商を足します。品名や指定数量が違う危険物が2つ以上あっても、商の和が1以上なら指定数量以上とみなされます（消防法第10条第2項）。</p>
<div class="calc">ガソリン 100L ÷ 200L ＋ 灯油 500L ÷ 1,000L ＝ 0.5 ＋ 0.5 ＝ <b>1.0 倍</b>（指定数量以上）<br>アセトン 180L ÷ 400L ＋ トルエン 80L ÷ 200L ＝ 0.45 ＋ 0.4 ＝ <b>0.85 倍</b>（少量危険物の範囲の目安）</div>
<div class="grid3" style="margin-top:14px">
  <div class="card rule"><h3>1倍以上</h3><p>製造所・貯蔵所・取扱所（製造所等）でなければ貯蔵・取扱いができない量です（消防法第10条第1項）。設置には許可が要ります（第11条）。</p></div>
  <div class="card rule"><h3>5分の1以上・1倍未満</h3><p>指定数量未満の危険物の基準は市町村の火災予防条例で決まります（第9条の4）。多くの市町村で「少量危険物」として届出の対象です。</p></div>
  <div class="card rule"><h3>5分の1未満</h3><p>多くの市町村で届出の対象にならない量です。条例は市町村で違うので、区分は目安として扱い、所轄の消防に確認してください。</p></div>
</div></section>

<section><h2>第4類危険物の一覧と指定数量（引火性液体）</h2>
<p>第4類の品名は、主に引火点で決まります。引火点は、液体の温度を上げていったとき、表面から出る蒸気に火を近づけると燃え出す最も低い温度です。引火点が低いほど、常温でも火がつきやすい液体です。</p>
<div class="scroll-x"><table><tr><th>品名</th><th>性質</th><th>品名の決まり方（消防法 別表第一 備考）</th><th>例</th><th>指定数量</th></tr>
<?php foreach ($t as $id => $r): if ($r['rui'] !== 4) continue; ?><tr><td><?= e($r['hinmei']) ?></td><td><?= e($r['seishitsu']) ?></td><td><?= e($def4[$id]) ?></td><td><?= e($ex4[$id]) ?></td><td class="n"><?= e(number_format($r['qty'])) ?> L</td></tr>
<?php endforeach; ?></table></div>
<p class="hint">第三石油類・第四石油類・動植物油類は1気圧・20℃で液状のものに限ります。塗料類などで総務省令が定めるものは除かれます。水溶性液体は、1気圧・20℃で同じ量の純水とゆるやかに混ぜ、流れがおさまったあとも均一な外観を保つものです（政令 別表第三 備考）。</p>
</section>

<section><h2>第1類〜第6類の指定数量</h2>
<div class="scroll-x"><table><tr><th>類</th><th>品名・性質</th><th>指定数量</th></tr>
<?php foreach ($t as $r): if ($r['rui'] === 4) continue; ?><tr><td>第<?= $r['rui'] ?>類 <?= e(kk_rui_names()[$r['rui']]) ?></td><td><?= e(trim($r['hinmei'] . ' ' . $r['seishitsu']) ?: '（すべて）') ?></td><td class="n"><?= e(number_format($r['qty'])) ?> kg</td></tr>
<?php endforeach; ?></table></div>
<p class="hint">出どころ：<a href="<?= e(KK_TABLE_URL) ?>" target="_blank" rel="noopener">危険物の規制に関する政令 別表第三（e-Gov 法令検索）</a>。2026年12月20日に取得し、条文と数値を突き合わせて確かめています。</p>
</section>

<section><h2>使い方</h2><div class="steps">
  <div class="card"><h3>保管場所を登録する</h3><p>事業所と、倉庫・屋内貯蔵所・作業場などの保管場所を登録し、許可・届出の区分を選びます。</p></div>
  <div class="card"><h3>品物と在庫を入れる</h3><p>SDS の文章を貼ると、類・品名・引火点の下書きが入ります。確かめて、容器と在庫を入れて保存します。</p></div>
  <div class="card"><h3>倍数を見て、記録する</h3><p>場所ごとの倍数と区分の目安を見て、入出庫を記録します。届出の資料の下書きを印刷・CSV で出します。</p></div>
</div></section>

<section><h2>できないこと</h2><div class="grid2">
  <div class="card rule"><h3>届出・許可の判断はしません</h3><p>区分の表示は倍数から出した目安です。少量危険物の範囲や届出の書式は市町村で違うので、所轄の消防に確認してください。</p></div>
  <div class="card rule"><h3>性質の試験はしません</h3><p>第1・3・5類などの性質（第一種〜第三種）は試験の結果で決まります。SDS の「適用法令」の欄に書かれた区分を写して使います。</p></div>
</div></section>

<section><h2>よくあるご質問</h2>
<?php foreach ($faq as $q): ?><details><summary><?= e($q[0]) ?></summary><p><?= e($q[1]) ?></p></details>
<?php endforeach; ?>
</section>

<section><div class="card" style="text-align:center"><h2 style="margin-bottom:6px">自社の事業所で使いたい方へ</h2>
<p>PHP が動く社内のサーバーやレンタルサーバーに置くだけで動くシステムです。ソースコードごとお渡しするので、月額はかかりません。今の在庫表（Excel など）の取り込みや、届出の様式に合わせた印刷、設置までご相談いただけます。</p>
<p class="btns" style="justify-content:center;margin-top:12px"><?php if ($kapp !== ''): ?><a class="btn" href="https://kappstore.exbridge.jp/app.php?id=<?= e($kapp) ?>#ref=kkikenbutsu-demo">導入版を見る</a><?php endif; ?><a class="btn ghost" href="https://exbridge.jp/contact.php?ref=kkikenbutsu-demo&amp;subject=<?= rawurlencode('「Kurage 危険物 指定数量台帳」の導入について') ?>#form">導入について相談する</a></p></div></section>
</main>
<footer><a href="https://proto.exbridge.jp/">デモ一覧</a>　｜　<a href="https://exbridge.jp/">株式会社エクスブリッジ</a>
<p style="margin:6px 0">これはデモです。デモの事業所と品物は架空の見本です。</p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script></footer>
<script>document.querySelectorAll("[data-copy]").forEach(function(b){b.onclick=function(){var t=b.dataset.copy,ok=b.parentNode.querySelector(".ok");function done(){if(ok){ok.hidden=false;setTimeout(function(){ok.hidden=true},2500)}}
if(navigator.clipboard&&navigator.clipboard.writeText){navigator.clipboard.writeText(t).then(done)}else{var a=document.createElement("textarea");a.value=t;document.body.appendChild(a);a.select();document.execCommand("copy");a.remove();done()}}});</script>
</body></html>
