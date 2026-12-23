<?php
/**
 * Kurage 危険物 指定数量台帳（kkikenbutsu）
 *
 * 消防法の危険物を保管・取り扱う事業所の、在庫の台帳と「指定数量の倍数」の計算。
 * 事業所 → 保管場所ごとに品物（類・品名・性質・引火点・容器・在庫・SDS）を記録し、
 * 場所ごとに「品物の数量 ÷ 指定数量」の和（倍数）を出して、許可・届出の区分の目安を示す。
 * 入れる・使う・捨てるの記録で在庫が動き、そのときの倍数の推移が残る。判定は目安で、決めるのは所轄の消防と人。
 *
 *   ?p=              保管場所の一覧（超えそうな場所が上）
 *   ?p=place&id=     保管場所（品物・倍数の内訳・推移）
 *   ?p=item&id=      品物（入出庫・記録）
 *   ?p=unknown       引火点が分からない品・品名と引火点が合わない品
 *   ?p=table         指定数量の表（政令 別表第三）
 *   ?p=calc          指定数量の倍数の計算（保存しない）
 *   ?p=print / csv   場所ごとの危険物の一覧と倍数
 *
 * 置くもの: kkikenbutsu.php / kkikenbutsu_table.php / kkikenbutsu_config.php（任意）/ kkikenbutsu-mascot.png
 * データ : kkikenbutsu_data/（SQLite と SDS の PDF。.htaccess で外から読めないようにする）
 * 必要  : PHP 8.1 以上・PDO SQLite・mbstring（AI を使うときは curl）
 *
 * MIT License / (c) 株式会社エクスブリッジ
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');
require __DIR__ . '/kkikenbutsu_table.php';
define('KK_HOME', PHP_SAPI === 'cli' && !getenv('KK_WEB_TEST') ? __DIR__ : dirname((string)($_SERVER['SCRIPT_FILENAME'] ?? __FILE__)));
if (is_file(KK_HOME . '/kkikenbutsu_config.php')) require KK_HOME . '/kkikenbutsu_config.php';
function kk_def(string $k, $v): void { if (!defined($k)) define($k, $v); }
kk_def('KK_ORG_NAME', 'サンプル工業株式会社');   // 画面と印刷に出す会社の名前
kk_def('KK_PASS', '');                            // 入る合言葉（空のままでは入れない。デモを除く）
kk_def('KK_DATA_DIR', KK_HOME . '/kkikenbutsu_data');
kk_def('KK_DEMO', false);                         // デモ（訪問者ごとに別のデータを作り、2日で消す）
kk_def('KK_MAX_MB', 20);                          // SDS の PDF の上限（MB）
kk_def('KK_AI_URL', '');                          // SDS の下書きに使う AI（OpenAI 互換の /v1/chat/completions）。空なら AI のボタンを出さない
kk_def('KK_AI_KEY', '');
kk_def('KK_AI_MODEL', '');
kk_def('KK_API_TOKEN', '');                       // AI（MCP）の窓口の合言葉（空なら窓口は閉じている）
kk_def('KK_BRAND_COLOR', '#c2410c');
kk_def('KK_SMALL_RATIO', 0.2);                    // 少量危険物の下限（多くの市町村の火災予防条例で指定数量の5分の1）。所轄の条例に合わせる
kk_def('KK_NEAR', 0.8);                           // 区分の上限のこの割合を超えたら「超えそう」に出す

/** 保管場所の許可・届出の区分。上限は、その区分のままでいられる倍数（未満）。 */
function kk_permits(): array
{
    return array(
        'seizo' => '製造所等（許可を受けた危険物施設）',
        'kari' => '仮貯蔵・仮取扱い（消防の承認・10日以内）',
        'shoryo' => '少量危険物の貯蔵取扱所（届出）',
        'miman' => '指定数量の' . kk_ratio_word(KK_SMALL_RATIO) . '未満（届出なし）',
        'mi' => '未確認',
    );
}
function kk_place_kinds(): array
{
    return array('屋内貯蔵所', '屋外貯蔵所', '屋内タンク貯蔵所', '屋外タンク貯蔵所', '地下タンク貯蔵所', '製造所', '一般取扱所', '倉庫', '作業場', '実験室', 'その他');
}

/* ================= 共通 ================= */
function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function kk_self(): string { return strtok((string)($_SERVER['REQUEST_URI'] ?? '/kkikenbutsu.php'), '?'); }
function kk_u(string $p = '', array $q = array()): string { $q = ($p !== '' ? array('p' => $p) : array()) + $q; return kk_self() . ($q ? '?' . http_build_query($q) : ''); }
function kk_https(): bool { return isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'; }
function kk_now(): string { return date('Y-m-d H:i:s'); }
/** 数量の表示（小数は3桁まで・末尾の0を消す）。 */
function kk_q($v): string { if ($v === null || $v === '') return ''; $s = number_format((float)$v, 3, '.', ','); return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s; }
/** 倍数の表示。判定と食い違わないよう、四捨五入せず3桁で切り捨てる（0.1999 を 0.200 と見せない）。 */
function kk_r(float $x): string { return sprintf('%.3f', floor($x * 1000 + 1e-7) / 1000); }
function kk_num(string $s): ?float
{
    $s = trim(mb_convert_kana($s, 'as', 'UTF-8')); $s = str_replace(array(',', '−', '－', 'ー', '‐'), array('', '-', '-', '-', '-'), $s);
    return $s === '' || !is_numeric($s) ? null : (float)$s;
}

function kk_sandbox(): string
{
    static $id = null;
    if ($id !== null) return $id;
    $id = '';
    if (!KK_DEMO) return $id;
    $c = (string)($_COOKIE['kk_d'] ?? '');
    if (preg_match('/^[a-f0-9]{16}$/', $c) && is_dir(KK_DATA_DIR . '/demo/' . $c)) $id = $c;
    elseif (preg_match('/bot|crawl|spider|slurp|preview|fetch|curl|python|http|monitor/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? 'bot'))) return $id = '0000000000000000';
    else $id = bin2hex(random_bytes(8));
    if ($id !== $c && PHP_SAPI !== 'cli') setcookie('kk_d', $id, array('expires' => time() + 86400 * 2, 'path' => dirname(kk_self()) . '/', 'secure' => kk_https(), 'httponly' => true, 'samesite' => 'Lax'));
    return $id;
}
function kk_dir(): string
{
    $d = KK_DATA_DIR . (KK_DEMO ? '/demo/' . kk_sandbox() : '');
    if (!is_dir($d)) {
        mkdir($d, 0700, true);
        if (!is_file(KK_DATA_DIR . '/.htaccess')) file_put_contents(KK_DATA_DIR . '/.htaccess', "Require all denied\n");
        if (KK_DEMO) kk_demo_sweep();
    }
    return $d;
}
function kk_rmtree(string $d): void
{
    foreach (glob($d . '/{,.}[!.,!..]*', GLOB_BRACE) ?: array() as $f) is_dir($f) ? kk_rmtree($f) : @unlink($f);
    @rmdir($d);
}
function kk_demo_sweep(): void
{
    foreach (glob(KK_DATA_DIR . '/demo/*', GLOB_ONLYDIR) ?: array() as $d) if (filemtime($d) < time() - 86400 * 2) kk_rmtree($d);
}
function kk_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $path = kk_dir() . '/kkikenbutsu.sqlite'; $new = !is_file($path);
    $db = new PDO('sqlite:' . $path, null, null, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
    $db->exec('PRAGMA journal_mode=' . (KK_DEMO ? 'DELETE' : 'WAL') . '; PRAGMA busy_timeout=5000; PRAGMA foreign_keys=ON;');
    $db->exec('CREATE TABLE IF NOT EXISTS sites (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, address TEXT, note TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS places (id INTEGER PRIMARY KEY AUTOINCREMENT, site_id INTEGER NOT NULL REFERENCES sites(id) ON DELETE CASCADE, name TEXT NOT NULL, kind TEXT, permit TEXT NOT NULL, permit_no TEXT, permit_ratio REAL, note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS items (id INTEGER PRIMARY KEY AUTOINCREMENT, place_id INTEGER NOT NULL REFERENCES places(id) ON DELETE CASCADE, name TEXT NOT NULL, maker TEXT, rui INTEGER, hinmei TEXT, kubun TEXT, flash REAL, boil REAL, sg REAL, container TEXT, per_qty REAL, unit TEXT NOT NULL, stock REAL NOT NULL DEFAULT 0, cas TEXT, sds_name TEXT, note TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS moves (id INTEGER PRIMARY KEY AUTOINCREMENT, item_id INTEGER NOT NULL REFERENCES items(id) ON DELETE CASCADE, place_id INTEGER NOT NULL, at TEXT NOT NULL, kind TEXT NOT NULL, qty REAL NOT NULL, stock_after REAL NOT NULL, ratio_after REAL NOT NULL, memo TEXT, created_at TEXT NOT NULL)');
    $db->exec('CREATE INDEX IF NOT EXISTS items_place ON items(place_id); CREATE INDEX IF NOT EXISTS moves_item ON moves(item_id); CREATE INDEX IF NOT EXISTS moves_place ON moves(place_id, at)');
    if ($new && KK_DEMO) kk_demo_seed($db);
    if (KK_DEMO) @touch(kk_dir());
    return $db;
}
function kk_one(string $sql, array $a = array()): ?array { $s = kk_db()->prepare($sql); $s->execute($a); return $s->fetch() ?: null; }
function kk_all(string $sql, array $a = array()): array { $s = kk_db()->prepare($sql); $s->execute($a); return $s->fetchAll(); }
function kk_site(int $id): ?array { return kk_one('SELECT * FROM sites WHERE id = ?', array($id)); }
function kk_place(int $id): ?array { return kk_one('SELECT p.*, s.name site_name FROM places p JOIN sites s ON s.id = p.site_id WHERE p.id = ?', array($id)); }
function kk_item(int $id): ?array { return kk_one('SELECT * FROM items WHERE id = ?', array($id)); }

/* ================= 計算 ================= */
/**
 * 品物の在庫を、その区分の指定数量の単位に直す。単位が違う（第4類を kg で持っている等）ときは比重で換算する。
 * 比重が無くて換算できないときは null。
 */
function kk_conv(array $it, array $row): ?float
{
    $q = (float)$it['stock']; $u = (string)$it['unit'];
    if ($u === $row['unit']) return $q;
    $sg = $it['sg'] !== null ? (float)$it['sg'] : 0.0;
    if ($sg <= 0) return null;
    return $row['unit'] === 'L' ? $q / $sg : $q * $sg;   // kg → L は ÷比重、L → kg は ×比重
}
/**
 * 場所の倍数（消防法第10条第2項：それぞれの数量を指定数量で除した商の和）。
 * 戻り値: ratio（和）, lines（品物ごとの内訳）, unconv（単位を換算できない品）, nokubun（区分が決まっていない品）
 */
function kk_calc_items(array $items): array
{
    $t = kk_table(); $sum = 0.0; $lines = array(); $unconv = array(); $nokubun = array();
    foreach ($items as $it) {
        $row = $t[(string)$it['kubun']] ?? null;
        if (!$row) { $nokubun[] = $it; $lines[] = $it + array('row' => null, 'conv' => null, 'r' => null); continue; }
        $c = kk_conv($it, $row);
        if ($c === null) { $unconv[] = $it; $lines[] = $it + array('row' => $row, 'conv' => null, 'r' => null); continue; }
        $r = $c / $row['qty']; $sum += $r;
        $lines[] = $it + array('row' => $row, 'conv' => $c, 'r' => $r);
    }
    return array('ratio' => round($sum, 9), 'lines' => $lines, 'unconv' => $unconv, 'nokubun' => $nokubun);
}
function kk_place_calc(int $place_id): array
{
    return kk_calc_items(kk_all('SELECT * FROM items WHERE place_id = ? ORDER BY rui IS NULL, rui, kubun, name', array($place_id)));
}
/** 倍数だけから出す区分の目安。 */
function kk_band(float $r): array
{
    if ($r >= 1) return array('k' => 'over1', 't' => '指定数量以上', 'd' => '製造所等（危険物施設）でなければ貯蔵・取扱いできない量（消防法第10条第1項）。製造所等の許可が要る（第11条）。');
    if ($r >= KK_SMALL_RATIO) return array('k' => 'small', 't' => '少量危険物', 'd' => '指定数量の' . kk_ratio_word(KK_SMALL_RATIO) . '以上・指定数量未満。市町村の火災予防条例で、貯蔵・取扱いの届出と技術上の基準の対象になる量（消防法第9条の4）。');
    return array('k' => 'under', 't' => '指定数量の' . kk_ratio_word(KK_SMALL_RATIO) . '未満', 'd' => '多くの市町村の条例で、少量危険物の届出の対象にならない量。');
}
function kk_ratio_word(float $x): string { return abs($x - 0.2) < 1e-9 ? '5分の1' : kk_q($x) . '倍'; }
/** その場所の区分のままでいられる倍数の上限（これ以上は区分を超える）。null は上限を見ない。 */
function kk_limit(array $pl): ?float
{
    switch ($pl['permit']) {
        case 'miman': return (float)KK_SMALL_RATIO;
        case 'shoryo': return 1.0;
        case 'seizo': case 'kari': return $pl['permit_ratio'] !== null && (float)$pl['permit_ratio'] > 0 ? (float)$pl['permit_ratio'] : null;
    }
    return null;
}
/** 場所の判定（目安）: level = over（区分を超えた）・near（超えそう）・ok */
function kk_judge(array $pl, float $r): array
{
    $b = kk_band($r); $lim = kk_limit($pl); $permit = kk_permits()[$pl['permit']] ?? $pl['permit'];
    $over = $lim !== null && ($pl['permit'] === 'seizo' || $pl['permit'] === 'kari' ? $r > $lim + 1e-9 : $r >= $lim - 1e-9);
    if ($over) return $b + array('level' => 'over', 'msg' => '記録した区分（' . $permit . '）の上限（' . kk_q($lim) . ' 倍' . ($pl['permit'] === 'seizo' || $pl['permit'] === 'kari' ? 'まで' : '未満') . '）を超えています。');
    if (in_array($pl['permit'], array('mi', 'miman', 'shoryo'), true) && $r >= 1) return $b + array('level' => 'over', 'msg' => '指定数量以上ですが、製造所等の許可の記録がありません。');
    if ($lim !== null && $r >= $lim * KK_NEAR) return $b + array('level' => 'near', 'msg' => '記録した区分（' . $permit . '）の上限 ' . kk_q($lim) . ' 倍の ' . round($r / $lim * 100) . '% です。');
    if ($pl['permit'] === 'mi') return $b + array('level' => $r >= KK_SMALL_RATIO ? 'near' : 'ok', 'msg' => '許可・届出の区分が未確認です。');
    return $b + array('level' => 'ok', 'msg' => '記録した区分（' . $permit . '）の範囲です。');
}
/** 品物の注意（区分が未定・引火点と品名の食い違い・単位の換算ができない）。 */
function kk_item_warn(array $it): array
{
    $w = array(); $row = kk_table()[(string)$it['kubun']] ?? null;
    if (!$row) $w[] = '指定数量の区分が決まっていません（倍数に入っていません）';
    elseif ($it['unit'] !== $row['unit'] && ($it['sg'] === null || (float)$it['sg'] <= 0)) $w[] = '単位が指定数量（' . $row['unit'] . '）と違い、比重が無いので換算できません（倍数に入っていません）';
    $needs_flash = (int)$it['rui'] === 4 || (string)$it['kubun'] === '2-inkasei' || !$row;
    if ($needs_flash && $it['flash'] === null && !in_array((string)$it['hinmei'], array('アルコール類', '動植物油類'), true)) $w[] = '引火点が分かりません';
    if ((int)$it['rui'] === 4 && $it['flash'] !== null && in_array((string)$it['hinmei'], array('特殊引火物', '第一石油類', '第二石油類', '第三石油類', '第四石油類'), true)) {
        [$g] = kk_guess_class4((float)$it['flash'], $it['boil'] !== null ? (float)$it['boil'] : null);
        $tokushu_ok = $it['hinmei'] === '特殊引火物' && $g === '第一石油類' && (float)$it['flash'] <= -20;   // 沸点か発火点で特殊引火物になりうる
        if ($g !== '' && $g !== $it['hinmei'] && !$tokushu_ok) $w[] = '引火点 ' . kk_q($it['flash']) . '℃ からの目安は「' . $g . '」で、記録した品名「' . $it['hinmei'] . '」と違います';
        if ($g === '' && (float)$it['flash'] >= 250) $w[] = '引火点が250℃以上で、記録した品名「' . $it['hinmei'] . '」に当たらない目安です';
    }
    return $w;
}

/* ================= 入出庫 ================= */
function kk_move_kinds(): array { return array('in' => '入れる', 'use' => '使う', 'waste' => '捨てる', 'count' => '棚卸し（数え直した量にする）'); }
/**
 * 在庫を動かして記録する。$qty は品物の単位の量（正の数）。count は「数え直した量」をそのまま入れる。
 * 記録には、動かしたあとの在庫と、その場所の倍数が残る。戻り値: 記録の ID
 */
function kk_move(int $item_id, string $kind, float $qty, string $memo = '', ?string $at = null): int
{
    $db = kk_db(); $db->beginTransaction();
    try {
        $it = kk_item($item_id); if (!$it) throw new RuntimeException('品物が見つかりません。');
        if ($qty < 0 || !is_finite($qty)) throw new RuntimeException('量は0以上の数で入れてください。');
        $cur = (float)$it['stock'];
        switch ($kind) {
            case 'in': $new = $cur + $qty; $d = $qty; break;
            case 'use': case 'waste': $new = $cur - $qty; $d = -$qty; break;
            case 'count': $new = $qty; $d = $qty - $cur; break;
            case 'init': $new = $qty; $d = $qty; break;
            default: throw new RuntimeException('入出庫の種類が違います。');
        }
        if ($kind !== 'count' && $kind !== 'init' && $qty <= 0) throw new RuntimeException('量を入れてください。');
        if ($new < -1e-9) throw new RuntimeException('在庫（' . kk_q($cur) . ' ' . $it['unit'] . '）より多くは減らせません。');
        $new = max(0.0, round($new, 6));
        $db->prepare('UPDATE items SET stock = ?, updated_at = ? WHERE id = ?')->execute(array($new, kk_now(), $item_id));
        $r = kk_place_calc((int)$it['place_id'])['ratio'];
        $db->prepare('INSERT INTO moves (item_id, place_id, at, kind, qty, stock_after, ratio_after, memo, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
           ->execute(array($item_id, $it['place_id'], $at ?: kk_now(), $kind, round($d, 6), $new, $r, $memo, kk_now()));
        $id = (int)$db->lastInsertId(); $db->commit(); return $id;
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
}
function kk_kind_name(string $k): string { return (kk_move_kinds() + array('init' => '登録', 'moveout' => '別の場所へ移した', 'movein' => '別の場所から移した', 'edit' => '区分・単位を直した'))[$k] ?? $k; }
/** 場所の倍数の記録だけを足す（品物の区分を直した・場所を移した・消したとき）。 */
function kk_mark(int $item_id, int $place_id, string $kind, string $memo): void
{
    $it = kk_item($item_id);
    kk_db()->prepare('INSERT INTO moves (item_id, place_id, at, kind, qty, stock_after, ratio_after, memo, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute(array($item_id, $place_id, kk_now(), $kind, 0, $it ? (float)$it['stock'] : 0, kk_place_calc($place_id)['ratio'], $memo, kk_now()));
}

/* ================= SDS から下書き ================= */
/** SDS の本文から、消防法の項目と引火点を決まった書き方で読む（AI なし）。 */
function kk_sds_rules(string $text): array
{
    $t = mb_convert_kana($text, 'asKV', 'UTF-8');
    $t = str_replace(array('−', '－', '―', '‐', '‒', '–', '—', '゜C', '°C', '° C', 'ºC', '℃'), array('-', '-', '-', '-', '-', '-', '-', '℃', '℃', '℃', '℃', '℃'), $t);
    $out = array('rui' => null, 'hinmei' => '', 'kubun' => '', 'flash' => null, 'boil' => null, 'ignite' => null, 'water' => '', 'evidence' => array(), 'notes' => array());
    $num = '(-?\s*\d+(?:\.\d+)?)';
    foreach (array('flash' => '(?:引火点|Flash\s*point)', 'boil' => '(?:沸点|初留点|Boiling\s*point)', 'ignite' => '(?:発火点|自然発火温度|自然発火点|Auto-?ignition\s*temperature)') as $k => $re) {
        if (preg_match('/' . $re . '[^0-9\-\n]{0,40}?' . $num . '\s*(?:～|~|-\s*\d+(?:\.\d+)?\s*)?℃/iu', $t, $m)) {
            $out[$k] = (float)str_replace(' ', '', $m[1]); $out['evidence'][] = trim(mb_substr($m[0], 0, 80));
        }
    }
    // 消防法の行（適用法令）
    $law = '';
    foreach (preg_split('/\R/u', $t) as $i => $line) {
        if (mb_strpos($line, '消防法') !== false) { $law .= ' ' . $line; $law .= ' ' . (preg_split('/\R/u', $t)[$i + 1] ?? ''); }
    }
    if ($law !== '') {
        $l = strtr($law, array('第1石油類' => '第一石油類', '第2石油類' => '第二石油類', '第3石油類' => '第三石油類', '第4石油類' => '第四石油類', '第1種' => '第一種', '第2種' => '第二種', '第3種' => '第三種', '第Ⅰ' => '第1', '第Ⅱ' => '第2', '第Ⅲ' => '第3', '第Ⅳ' => '第4', '第Ⅴ' => '第5', '第Ⅵ' => '第6'));
        $l = preg_replace_callback('/第([一二三四五六])類/u', fn($m) => '第' . (mb_strpos('一二三四五六', $m[1]) + 1) . '類', $l);
        $out['evidence'][] = trim(mb_substr(preg_replace('/\s+/u', ' ', $law), 0, 160));
        if (preg_match('/非危険物|該当しない|非該当|適用外/u', $l) && !preg_match('/第[1-6]類/u', $l)) $out['notes'][] = 'SDS の消防法の欄に「非該当」などの記載があります';
        if (preg_match('/第([1-6])類/u', $l, $m)) $out['rui'] = (int)$m[1];
        if ($out['rui']) {
            foreach (array_keys(kk_hinmei_list()[$out['rui']]) as $hn) if (mb_strpos($l, $hn) !== false && mb_strlen($hn) > mb_strlen($out['hinmei'])) $out['hinmei'] = $hn;
        }
        if (mb_strpos($l, '非水溶性') !== false) $out['water'] = '非水溶性液体'; elseif (mb_strpos($l, '水溶性') !== false) $out['water'] = '水溶性液体';
        foreach (kk_table() as $row) {
            if ($row['seishitsu'] !== '' && !in_array($row['seishitsu'], array('非水溶性液体', '水溶性液体'), true) && mb_strpos($l, $row['seishitsu']) !== false) { $out['rui'] = $row['rui']; $out['kubun'] = $row['id']; }
        }
    }
    if ($out['rui'] === 4 && $out['hinmei'] === '') {
        [$g, $why] = kk_guess_class4($out['flash'], $out['boil'], $out['ignite']);
        if ($g !== '') { $out['hinmei'] = $g; $out['notes'][] = '品名は引火点からの目安です（' . $why . '）'; }
    }
    if ($out['kubun'] === '' && $out['rui'] && $out['hinmei'] !== '') $out['kubun'] = kk_pick_kubun($out['rui'], $out['hinmei'], $out['water']);
    if ($out['flash'] === null) $out['notes'][] = '引火点が見つかりませんでした（SDS の「物理的及び化学的性質」の欄を確かめてください）';
    return $out;
}
/** 類・品名（と水溶性）から、指定数量の表の行を選ぶ。1つに決まらないときは空。 */
function kk_pick_kubun(int $rui, string $hinmei, string $water = ''): string
{
    $ids = kk_hinmei_list()[$rui][$hinmei] ?? array();
    if (count($ids) === 1) return $ids[0];
    foreach ($ids as $id) if ($water !== '' && kk_table()[$id]['seishitsu'] === $water) return $id;
    return '';
}
/** AI に SDS の本文を読ませて、消防法の項目の下書きを作る（JSON で返させ、表にある値だけを通す）。 */
function kk_ai_sds(string $text): array
{
    if (KK_AI_URL === '') throw new RuntimeException('AI の設定（KK_AI_URL）がありません。');
    $text = mb_substr($text, 0, 12000);
    $kubun = array(); foreach (kk_table() as $r) $kubun[] = $r['id'] . ' = ' . kk_kubun_name($r, true);
    $sys = "あなたは化学品の安全データシート（SDS）を読み、消防法の危険物の項目を台帳に写す手伝いをします。渡された SDS の本文だけを根拠にします。\n"
         . "決まり:\n- SDS に書いてあることだけを使う。書いていない値は null にする。推測で埋めない。\n"
         . "- 引火点・沸点・発火点は ℃ の数値。範囲のときは低いほう。\n"
         . "- kubun は次の一覧の記号から1つ選ぶ。SDS の「適用法令」の消防法の欄に類・品名・性質があればそれに従う。無ければ null。\n" . implode("\n", $kubun) . "\n"
         . "- evidence には根拠にした SDS の文を短く写す（3つまで）。\n"
         . '- 出力は次の形の JSON だけ: {"product":"製品名","maker":"会社名","rui":4,"hinmei":"第一石油類","kubun":"4-1n","flash_c":4,"boil_c":110,"ignite_c":480,"water":"非水溶性液体","cas":"108-88-3","evidence":["…"]}';
    $body = array('model' => KK_AI_MODEL, 'temperature' => 0, 'max_tokens' => 700, 'messages' => array(array('role' => 'system', 'content' => $sys), array('role' => 'user', 'content' => "SDS の本文:\n" . $text)));
    if (str_starts_with((string)KK_AI_MODEL, 'gemma4')) $body['think'] = false;   // 考える途中の文で答えが切れないように
    $ch = curl_init(KK_AI_URL);
    curl_setopt_array($ch, array(CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => array_values(array_filter(array('Content-Type: application/json', KK_AI_KEY !== '' ? 'Authorization: Bearer ' . KK_AI_KEY : '')))));
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch); curl_close($ch);
    if ($res === false) throw new RuntimeException('AI につながりません：' . $err);
    $txt = trim((string)(json_decode((string)$res, true)['choices'][0]['message']['content'] ?? ''));
    if ($code >= 400 || $txt === '') throw new RuntimeException('AI から下書きが返りませんでした（HTTP ' . $code . '）。');
    if (!preg_match('/\{.*\}/su', $txt, $m) || !is_array($j = json_decode($m[0], true))) throw new RuntimeException('AI の答えを読めませんでした。もう一度押すか、手で入れてください。');
    $f = fn($v) => is_numeric($v) ? (float)$v : null;
    $out = array('name' => mb_substr((string)($j['product'] ?? ''), 0, 120), 'maker' => mb_substr((string)($j['maker'] ?? ''), 0, 120), 'cas' => mb_substr((string)($j['cas'] ?? ''), 0, 60),
        'flash' => $f($j['flash_c'] ?? null), 'boil' => $f($j['boil_c'] ?? null), 'ignite' => $f($j['ignite_c'] ?? null), 'rui' => null, 'hinmei' => '', 'kubun' => '', 'water' => '',
        'evidence' => array_slice(array_map(fn($s) => mb_substr((string)$s, 0, 120), (array)($j['evidence'] ?? array())), 0, 3), 'notes' => array());
    $k = (string)($j['kubun'] ?? '');
    if (isset(kk_table()[$k])) { $out['kubun'] = $k; $out['rui'] = kk_table()[$k]['rui']; }
    $hn = (string)($j['hinmei'] ?? '');
    if ($out['rui'] && isset(kk_hinmei_list()[$out['rui']][$hn]) && ($out['kubun'] === '' || in_array($out['kubun'], kk_hinmei_list()[$out['rui']][$hn], true))) $out['hinmei'] = $hn;
    elseif ($out['rui'] === 4 && $out['kubun'] !== '') $out['hinmei'] = kk_table()[$out['kubun']]['hinmei'];
    return $out;
}

/* ================= 画面の共通部品 ================= */
function kk_head(string $title): void
{
    header('Content-Type: text/html; charset=utf-8'); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
    $c = h(KK_BRAND_COLOR);
    echo '<!doctype html><html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<meta name="robots" content="noindex"><meta name="color-scheme" content="light only"><meta name="theme-color" content="' . $c . '"><title>' . h($title) . '</title><style>'
       . ':root{--b:' . $c . ';--bd:#8a2e08;--ink:#1d1a17;--mut:#6b625b;--line:#e6ddd5;--paper:#faf6f2;--ng:#c62828;--ok:#0a7a4e;--soft:#fdeee4;--warn:#9a6200}'
       . '*{box-sizing:border-box}html,body{overflow-x:hidden;max-width:100%}'
       . 'body{margin:0;background:var(--paper);color:var(--ink);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI","Hiragino Sans","Noto Sans JP",Meiryo,sans-serif;line-height:1.7;-webkit-text-size-adjust:100%}'
       . 'img{max-width:100%}.wrap{max-width:1080px;margin:0 auto;padding:14px}a{color:var(--bd)}'
       . 'header.top{background:#fff;border-bottom:3px solid var(--b)}header.top .wrap{display:flex;align-items:center;gap:10px;padding:9px 14px;flex-wrap:wrap}'
       . 'a.brand{display:flex;align-items:center;gap:8px;color:var(--ink);text-decoration:none;font-weight:900;font-size:17px;min-width:0}a.brand img{width:32px;height:36px;object-fit:contain;flex:0 0 auto}a.brand small{display:block;font-size:11px;font-weight:400;color:var(--mut);line-height:1.2}'
       . 'nav.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto;align-items:center}nav.tabs a{font-size:13px;padding:5px 11px;border:1px solid var(--line);border-radius:99px;text-decoration:none;color:var(--mut);background:#fff;white-space:nowrap}nav.tabs a.on{border-color:var(--b);color:var(--bd);font-weight:800}'
       . '.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:16px;margin:12px 0;min-width:0}'
       . 'h1{font-size:21px;margin:2px 0 8px;line-height:1.4;word-break:break-word}h2{font-size:16.5px;margin:0 0 8px}h3{font-size:15px;margin:12px 0 6px}p{margin:0 0 8px}.mut{color:var(--mut);font-size:13.5px}'
       . '.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;background:var(--b);color:#fff;border:0;border-radius:12px;padding:11px 18px;font-size:15px;font-weight:800;cursor:pointer;text-decoration:none;font-family:inherit;-webkit-appearance:none}'
       . '.btn.ghost{background:#fff;color:var(--bd);border:2px solid var(--b)}.btn.gray{background:#fff;color:var(--mut);border:2px solid #cfc4ba}.btn.sm{font-size:13px;padding:6px 12px;border-radius:9px}.btn[disabled]{opacity:.5}'
       . '.tag{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:800;white-space:nowrap;border:1px solid var(--line);background:#fff;color:var(--mut)}'
       . '.lv{display:inline-block;border-radius:7px;padding:1px 9px;font-size:12.5px;font-weight:900;white-space:nowrap}.lv.over{background:#fdeaea;color:#a11d1d;border:1px solid #eab6b6}.lv.near{background:#fff4d6;color:#7a5200;border:1px solid #ecd08a}.lv.ok{background:#e7f6ee;color:#0a5c3b;border:1px solid #a9d9bf}'
       . '.band{display:inline-block;border-radius:99px;padding:1px 10px;font-size:12px;font-weight:800;white-space:nowrap}.band.over1{background:#a11d1d;color:#fff}.band.small{background:#f5c04a;color:#3b2a00}.band.under{background:#e9e4df;color:#4b433c}'
       . 'input[type=text],input[type=password],input[type=date],input[type=datetime-local],input[type=search],input[type=number],select,textarea{width:100%;font-size:16px;font-family:inherit;border:2px solid var(--line);border-radius:11px;padding:9px 12px;background:#fff;color:var(--ink)}textarea{min-height:90px;line-height:1.7}'
       . 'label.f{display:block;font-size:13.5px;font-weight:800;margin:10px 0 4px}'
       . '.grid2{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:12px}.grid2>*{min-width:0}.grid3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}.grid3>*{min-width:0}.grid4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px}.grid4>*{min-width:0}'
       . '.scroll-x{overflow-x:auto;-webkit-overflow-scrolling:touch;max-width:100%}table{border-collapse:collapse;width:100%;font-size:13.5px}th,td{border-bottom:1px solid var(--line);padding:7px 9px;text-align:left;vertical-align:top;word-break:break-word}th{background:#f7f1ec;white-space:nowrap;font-size:12.5px}td.n,th.n{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}tr.sum td{font-weight:900;background:#fbf7f3}'
       . 'dl.meta{display:grid;grid-template-columns:max-content minmax(0,1fr);gap:3px 14px;margin:0;font-size:13.5px}dl.meta dt{color:var(--mut)}dl.meta dd{margin:0;word-break:break-word}'
       . '.pl{display:grid;grid-template-columns:minmax(0,1fr) 230px;gap:14px;align-items:center;padding:12px 4px;border-bottom:1px solid var(--line);text-decoration:none;color:var(--ink)}.pl:last-child{border-bottom:0}.pl b{font-size:15.5px;word-break:break-word}.pl:hover{background:#fdf9f6}'
       . '.ratio{font-size:26px;font-weight:900;font-variant-numeric:tabular-nums;line-height:1.1}.ratio small{font-size:13px;color:var(--mut);font-weight:700}'
       . '.bar{position:relative;height:10px;background:#efe8e2;border-radius:99px;overflow:hidden;margin-top:6px}.bar i{position:absolute;left:0;top:0;bottom:0;border-radius:99px;background:var(--ok)}.bar.near i{background:#e0a100}.bar.over i{background:var(--ng)}.bar s{position:absolute;top:-2px;bottom:-2px;width:2px;background:#4b433c}'
       . '.stat{background:#fff;border:1px solid var(--line);border-radius:14px;padding:12px 14px}.stat b{display:block;font-size:24px;line-height:1.2}.stat span{font-size:12.5px;color:var(--mut)}a.stat{text-decoration:none;color:var(--ink)}'
       . '.note{background:#fff8e6;border:1px solid #e9c46a;color:#5e4500;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}'
       . '.demo{background:#fff8e6;border:1px solid #e3b440;color:#6b4d00;border-radius:10px;padding:8px 12px;font-size:13px;margin:10px 0}.err{background:#fdeaea;border:1px solid #eab6b6;color:#8a2f2f;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}.ok-msg{background:#e7f6ee;border:1px solid #9ed3b6;color:#0a5c3b;border-radius:10px;padding:8px 12px;font-size:14px;margin:10px 0}'
       . '.warn{color:#a11d1d;font-size:12.5px;font-weight:700}.chart svg{width:100%;height:auto;display:block}'
       . '[hidden]{display:none!important}footer{text-align:center;font-size:12px;color:var(--mut);padding:14px 0 calc(26px + env(safe-area-inset-bottom))}footer a{color:var(--mut)}'
       . '@media(max-width:700px){.grid2,.grid3{grid-template-columns:minmax(0,1fr)}.grid4{grid-template-columns:repeat(2,minmax(0,1fr))}.pl{grid-template-columns:minmax(0,1fr)}nav.tabs{margin-left:0;width:100%}}'
       . '@media print{header.top,.noprint,footer,.demo{display:none!important}body{background:#fff;font-size:11pt}.card{border:0;padding:0;margin:0 0 10px}.wrap{max-width:none;padding:0}.blk{break-inside:avoid}th{background:#eee!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}'
       . '</style></head><body>';
}
function kk_top(string $on = ''): void
{
    $tabs = array('' => '保管場所', 'unknown' => '引火点が分からない品', 'moves' => '入出庫の記録', 'calc' => '倍数の計算', 'table' => '指定数量の表');
    echo '<header class="top"><div class="wrap"><a class="brand" href="' . h(kk_u()) . '"><img src="kkikenbutsu-mascot.png" width="32" height="36" alt="Kurage"><span>Kurage 危険物 指定数量台帳<small>' . h(KK_ORG_NAME) . '</small></span></a><nav class="tabs">';
    foreach ($tabs as $p => $t) echo '<a class="' . ($p === $on ? 'on' : '') . '" href="' . h(kk_u($p)) . '">' . h($t) . '</a>';
    echo '</nav></div></header><div class="wrap">';
    if (KK_DEMO) echo '<div class="demo">これはデモです。入っているのは架空の事業所の見本のデータで、あなた専用です（ほかの人には見えません）。2日たつと消えます。品物を足したり、入出庫を記録したりして試せます。</div>';
}
function kk_foot(): void
{
    echo '<p class="mut noprint" style="margin-top:16px">区分の判定は、倍数から出した<b>目安</b>です。少量危険物の範囲や届出の決まりは市町村の火災予防条例で違います。届出・許可の要否は、所轄の消防に確認してください。指定数量は危険物の規制に関する政令 別表第三（<a href="' . h(kk_u('table')) . '">表と出どころ</a>）。</p>';
    echo '</div><footer>Kurage 危険物 指定数量台帳';
    if (KK_DEMO) echo '<p style="margin:6px 0">これはデモです。<a href="./#ref=kkikenbutsu-demo-foot">製品の説明を見る</a></p><script src="https://kurage.exbridge.jp/partner-bar.js" defer></script>';
    echo '</footer></body></html>';
}
function kk_csrf(): string { if (empty($_SESSION['kk_csrf'])) $_SESSION['kk_csrf'] = bin2hex(random_bytes(16)); return '<input type="hidden" name="csrf" value="' . h($_SESSION['kk_csrf']) . '">'; }
function kk_csrf_ok(): bool { return isset($_SESSION['kk_csrf'], $_POST['csrf']) && hash_equals((string)$_SESSION['kk_csrf'], (string)$_POST['csrf']); }
// ログインの印は、置いたフォルダと合言葉から作る（同じホストに複数置いても混ざらない・合言葉を変えると入り直し）
function kk_fp(): string { return hash('sha256', __DIR__ . "\0" . (string)KK_PASS); }
function kk_in(): bool { return KK_DEMO || (isset($_SESSION['kk_in']) && hash_equals(kk_fp(), (string)$_SESSION['kk_in'])); }
function kk_404(): void { http_response_code(404); kk_head('見つかりません｜Kurage 危険物 指定数量台帳'); kk_top(''); echo '<div class="card"><h1>見つかりません</h1><a class="btn" href="' . h(kk_u()) . '">保管場所の一覧へ</a></div>'; kk_foot(); }
function kk_lv(string $lv): string { return '<span class="lv ' . h($lv) . '">' . array('over' => '区分を超えた', 'near' => '超えそう', 'ok' => '範囲内')[$lv] . '</span>'; }
function kk_band_tag(array $b): string { return '<span class="band ' . h($b['k']) . '">' . h($b['t']) . '</span>'; }
/** 倍数の棒（1倍または区分の上限までを幅にする）。 */
function kk_bar(float $r, ?float $lim, string $lv): string
{
    $scale = max(1.0, $lim ?? 1.0, $r * 1.1);
    $o = '<div class="bar ' . h($lv) . '"><i style="width:' . round(min(100, $r / $scale * 100), 1) . '%"></i>';
    foreach (array_unique(array_filter(array((float)KK_SMALL_RATIO, 1.0, $lim))) as $m) if ($m <= $scale) $o .= '<s style="left:' . round($m / $scale * 100, 1) . '%" title="' . h(kk_q($m)) . '倍"></s>';
    return $o . '</div>';
}
/** 場所の倍数の推移（階段の線）。SVG を返す。 */
function kk_svg_ratio(array $pts, ?float $lim): string
{
    if (count($pts) < 1) return '';
    $w = 760; $hh = 210; $pl = 44; $pr = 10; $pt = 10; $pb = 26; $pw = $w - $pl - $pr; $ph = $hh - $pt - $pb;
    $t0 = strtotime($pts[0][0]); $t1 = max(strtotime(end($pts)[0]), time()); if ($t1 <= $t0) $t1 = $t0 + 86400;
    $ymax = max(1.2, ($lim ?? 0) * 1.15, max(array_column($pts, 1)) * 1.15);
    $sx = fn($t) => $pl + ($t - $t0) / ($t1 - $t0) * $pw; $sy = fn($v) => $pt + $ph - $v / $ymax * $ph;
    $o = '<svg viewBox="0 0 ' . $w . ' ' . $hh . '" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="倍数の推移">';
    foreach (array_unique(array_filter(array((float)KK_SMALL_RATIO, 1.0, $lim))) as $m) {
        $col = $m == $lim ? '#a11d1d' : '#9a8f86';
        $o .= '<line x1="' . $pl . '" x2="' . ($pl + $pw) . '" y1="' . round($sy($m), 1) . '" y2="' . round($sy($m), 1) . '" stroke="' . $col . '" stroke-dasharray="4 3"/><text x="' . ($pl - 4) . '" y="' . round($sy($m) + 4, 1) . '" font-size="10" text-anchor="end" fill="' . $col . '">' . h(kk_q($m)) . '</text>';
    }
    $o .= '<line x1="' . $pl . '" x2="' . ($pl + $pw) . '" y1="' . ($pt + $ph) . '" y2="' . ($pt + $ph) . '" stroke="#9a8f86"/><text x="' . ($pl - 4) . '" y="' . ($pt + $ph + 4) . '" font-size="10" text-anchor="end" fill="#6b625b">0</text>';
    $d = ''; $prev = null;
    foreach ($pts as $p) { $x = round($sx(strtotime($p[0])), 1); $y = round($sy((float)$p[1]), 1); $d .= $prev === null ? "M$x,$y" : " H$x V$y"; $prev = $y; }
    $d .= ' H' . round($sx($t1), 1);
    $o .= '<path d="' . $d . '" fill="none" stroke="' . h(KK_BRAND_COLOR) . '" stroke-width="2"/>';
    $o .= '<text x="' . $pl . '" y="' . ($hh - 6) . '" font-size="10" fill="#6b625b">' . h(date('Y-m-d', $t0)) . '</text><text x="' . ($pl + $pw) . '" y="' . ($hh - 6) . '" font-size="10" text-anchor="end" fill="#6b625b">' . h(date('Y-m-d', $t1)) . '</text>';
    return $o . '</svg>';
}
function kk_places_judged(): array
{
    $out = array();
    foreach (kk_all('SELECT p.*, s.name site_name, (SELECT COUNT(*) FROM items i WHERE i.place_id = p.id) n FROM places p JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.id') as $pl) {
        $c = kk_place_calc((int)$pl['id']); $j = kk_judge($pl, $c['ratio']);
        $out[] = $pl + array('calc' => $c, 'judge' => $j);
    }
    $rank = array('over' => 0, 'near' => 1, 'ok' => 2);
    usort($out, fn($a, $b) => array($rank[$a['judge']['level']], -$a['calc']['ratio']) <=> array($rank[$b['judge']['level']], -$b['calc']['ratio']));
    return $out;
}

/* ================= 入口 ================= */
if (PHP_SAPI !== 'cli' || getenv('KK_WEB_TEST')) {
    session_name('kkikenbutsu_' . substr(hash('sha256', __DIR__), 0, 12)); session_start();
    $p = (string)($_GET['p'] ?? '');
    if (($_GET['api'] ?? '') === 'mcp') { kk_api_mcp(); exit; }
    if ($p === 'login' || !kk_in()) { kk_page_login(); exit; }
    switch ($p) {
        case 'site': kk_page_site((int)($_GET['id'] ?? 0)); break;
        case 'place_edit': kk_page_place_edit((int)($_GET['id'] ?? 0)); break;
        case 'place': kk_page_place(); break;
        case 'item_edit': kk_page_item_edit((int)($_GET['id'] ?? 0)); break;
        case 'item': kk_page_item(); break;
        case 'sds': kk_page_sds(); break;
        case 'unknown': kk_page_unknown(); break;
        case 'moves': kk_page_moves(); break;
        case 'calc': kk_page_calc(); break;
        case 'table': kk_page_table(); break;
        case 'print': kk_page_print(); break;
        case 'csv': kk_page_csv(); break;
        case 'logout': $_SESSION = array(); header('Location: ' . kk_u()); break;
        default: kk_page_home();
    }
}

/* ================= 画面 ================= */
function kk_page_login(): void
{
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (KK_PASS !== '' && hash_equals((string)KK_PASS, (string)($_POST['pass'] ?? ''))) { session_regenerate_id(true); $_SESSION['kk_in'] = kk_fp(); header('Location: ' . kk_u()); return; }
        $err = KK_PASS === '' ? '合言葉（KK_PASS）が設定されていません。kkikenbutsu_config.php に書いてください。' : '合言葉が違います。';
        usleep(600000);
    }
    kk_head('ログイン｜Kurage 危険物 指定数量台帳'); kk_top('login');
    echo '<div class="card" style="max-width:420px;margin:30px auto"><h1>ログイン</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '')
       . '<form method="post"><label class="f">合言葉</label><input type="password" name="pass" autocomplete="current-password" autofocus><p style="margin-top:12px"><button class="btn">入る</button></p></form></div>';
    kk_foot();
}

function kk_page_home(): void
{
    $sites = kk_all('SELECT * FROM sites ORDER BY id'); $pls = kk_places_judged();
    $n_items = (int)kk_db()->query('SELECT COUNT(*) FROM items')->fetchColumn();
    $n_unknown = 0; foreach (kk_all('SELECT * FROM items') as $it) if (kk_item_warn($it)) $n_unknown++;
    $cnt = array('over' => 0, 'near' => 0, 'ok' => 0); foreach ($pls as $p) $cnt[$p['judge']['level']]++;
    kk_head('保管場所｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<div class="grid4" style="margin-top:12px"><div class="stat"><b style="color:#a11d1d">' . $cnt['over'] . '</b><span>区分を超えた場所</span></div><div class="stat"><b style="color:#7a5200">' . $cnt['near'] . '</b><span>超えそうな場所</span></div>'
       . '<div class="stat"><b>' . count($pls) . '</b><span>保管場所・品物 ' . $n_items . '件</span></div><a class="stat" href="' . h(kk_u('unknown')) . '"><b>' . $n_unknown . '</b><span>確かめが要る品（引火点・区分）</span></a></div>';
    echo '<div class="card"><div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap"><h1 style="margin:0">保管場所と指定数量の倍数</h1><span style="flex:1"></span>';
    if ($sites) echo '<a class="btn sm" href="' . h(kk_u('place_edit')) . '">＋ 保管場所</a>';
    echo '<a class="btn ghost sm" href="' . h(kk_u('site')) . '">＋ 事業所</a>' . ($pls ? '<a class="btn gray sm" href="' . h(kk_u('print')) . '" target="_blank">全部を印刷</a><a class="btn gray sm" href="' . h(kk_u('csv')) . '">CSV</a>' : '') . '</div>';
    echo '<p class="mut" style="margin-top:6px">場所ごとに「在庫 ÷ 指定数量」を足した倍数です（消防法第10条第2項）。記録した許可・届出の区分を超えた場所、超えそうな場所が上に出ます。</p>';
    if (!$sites) echo '<p>まず「＋ 事業所」で事業所を登録し、次に保管場所（倉庫・屋内貯蔵所・作業場など）を足してください。</p>';
    elseif (!$pls) echo '<p>「＋ 保管場所」から、倉庫・屋内貯蔵所・タンク・作業場などを足してください。</p>';
    foreach ($pls as $p) {
        $c = $p['calc']; $j = $p['judge']; $lim = kk_limit($p);
        echo '<a class="pl" href="' . h(kk_u('place', array('id' => $p['id']))) . '"><div><b>' . h($p['name']) . '</b> ' . kk_lv($j['level']) . '<br><span class="mut">' . h($p['site_name']) . ($p['kind'] ? '・' . h($p['kind']) : '') . '・' . h(kk_permits()[$p['permit']] ?? '') . ($p['permit_ratio'] !== null && in_array($p['permit'], array('seizo', 'kari'), true) ? '（' . h(kk_q($p['permit_ratio'])) . '倍まで）' : '') . '・品物 ' . (int)$p['n'] . '件</span>'
           . '<br><span class="mut">' . h($j['msg']) . (count($c['unconv']) + count($c['nokubun']) ? '<span class="warn">　倍数に入っていない品 ' . (count($c['unconv']) + count($c['nokubun'])) . '件</span>' : '') . '</span></div>'
           . '<div><div class="ratio">' . kk_r($c['ratio']) . '<small> 倍</small></div>' . kk_band_tag($j) . kk_bar($c['ratio'], $lim, $j['level']) . '</div></a>';
    }
    echo '</div>';
    if ($sites) {
        echo '<div class="card"><h2>事業所</h2>';
        foreach ($sites as $s) echo '<p><b>' . h($s['name']) . '</b>　<span class="mut">' . h($s['address']) . '</span>　<a class="btn gray sm" href="' . h(kk_u('site', array('id' => $s['id']))) . '">直す</a> <a class="btn gray sm" href="' . h(kk_u('print', array('site' => $s['id']))) . '" target="_blank">この事業所を印刷</a></p>';
        echo '</div>';
    }
    kk_foot();
}

function kk_page_site(int $id): void
{
    $s = $id ? kk_site($id) : null; if ($id && !$s) { kk_404(); return; }
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $v = array('name' => trim((string)($_POST['name'] ?? '')), 'address' => trim((string)($_POST['address'] ?? '')), 'note' => trim((string)($_POST['note'] ?? '')));
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $s) {
            if ((int)kk_one('SELECT COUNT(*) c FROM places WHERE site_id = ?', array($id))['c'] > 0) $err = '保管場所が残っている事業所は消せません。先に保管場所を消してください。';
            else { kk_db()->prepare('DELETE FROM sites WHERE id = ?')->execute(array($id)); header('Location: ' . kk_u()); return; }
        } elseif ($v['name'] === '') $err = '事業所の名前を入れてください。';
        else {
            if ($s) kk_db()->prepare('UPDATE sites SET name=?, address=?, note=? WHERE id=?')->execute(array($v['name'], $v['address'], $v['note'], $id));
            else kk_db()->prepare('INSERT INTO sites (name, address, note, created_at) VALUES (?,?,?,?)')->execute(array($v['name'], $v['address'], $v['note'], kk_now()));
            header('Location: ' . kk_u()); return;
        }
        $s = array_merge($s ?: array(), $v);
    }
    $s = $s ?: array('name' => '', 'address' => '', 'note' => '');
    kk_head(($id ? '事業所を直す' : '事業所を登録') . '｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<div class="card" style="max-width:720px"><h1>' . ($id ? '事業所を直す' : '事業所を登録') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kk_csrf()
       . '<label class="f">事業所の名前</label><input type="text" name="name" value="' . h($s['name']) . '" required placeholder="例：本社工場">'
       . '<label class="f">所在地</label><input type="text" name="address" value="' . h($s['address']) . '" placeholder="例：○○県○○市○○町1-2-3">'
       . '<label class="f">メモ（所轄の消防署・防火管理者・危険物保安監督者など）</label><textarea name="note">' . h($s['note']) . '</textarea>'
       . '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h(kk_u()) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この事業所を消します。よろしいですか？\')">事業所を消す</button>';
    echo '</p></form></div>';
    kk_foot();
}

function kk_page_place_edit(int $id): void
{
    $pl = $id ? kk_place($id) : null; if ($id && !$pl) { kk_404(); return; }
    $sites = kk_all('SELECT * FROM sites ORDER BY id'); if (!$sites) { header('Location: ' . kk_u('site')); return; }
    $err = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $v = array('site_id' => (int)($_POST['site_id'] ?? 0), 'name' => trim((string)($_POST['name'] ?? '')), 'kind' => trim((string)($_POST['kind'] ?? '')), 'permit' => (string)($_POST['permit'] ?? 'mi'),
                   'permit_no' => trim((string)($_POST['permit_no'] ?? '')), 'permit_ratio' => kk_num((string)($_POST['permit_ratio'] ?? '')), 'note' => trim((string)($_POST['note'] ?? '')));
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度保存してください。';
        elseif (!empty($_POST['delete']) && $pl) { kk_db()->prepare('DELETE FROM places WHERE id = ?')->execute(array($id)); kk_db()->prepare('DELETE FROM moves WHERE place_id = ?')->execute(array($id)); header('Location: ' . kk_u()); return; }
        elseif ($v['name'] === '') $err = '保管場所の名前を入れてください。';
        elseif (!kk_site($v['site_id'])) $err = '事業所を選んでください。';
        elseif ($v['permit_ratio'] !== null && $v['permit_ratio'] <= 0) $err = '許可・承認の倍数は0より大きい数で入れてください。';
        else {
            if (!isset(kk_permits()[$v['permit']])) $v['permit'] = 'mi';
            $a = array($v['site_id'], $v['name'], $v['kind'], $v['permit'], $v['permit_no'], $v['permit_ratio'], $v['note'], kk_now());
            if ($pl) kk_db()->prepare('UPDATE places SET site_id=?, name=?, kind=?, permit=?, permit_no=?, permit_ratio=?, note=?, updated_at=? WHERE id=?')->execute(array_merge($a, array($id)));
            else { kk_db()->prepare('INSERT INTO places (site_id, name, kind, permit, permit_no, permit_ratio, note, updated_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute(array_merge($a, array(kk_now()))); $id = (int)kk_db()->lastInsertId(); }
            header('Location: ' . kk_u('place', array('id' => $id))); return;
        }
        $pl = array_merge($pl ?: array(), $v);
    }
    $pl = $pl ?: array('site_id' => (int)$sites[0]['id'], 'name' => '', 'kind' => '', 'permit' => 'mi', 'permit_no' => '', 'permit_ratio' => null, 'note' => '');
    kk_head(($id ? '保管場所を直す' : '保管場所を足す') . '｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<div class="card" style="max-width:760px"><h1>' . ($id ? '保管場所を直す' : '保管場所を足す') . '</h1>' . ($err ? '<div class="err">' . h($err) . '</div>' : '') . '<form method="post">' . kk_csrf();
    echo '<div class="grid2"><div><label class="f">事業所</label><select name="site_id">'; foreach ($sites as $s) echo '<option value="' . (int)$s['id'] . '"' . ((int)$s['id'] === (int)$pl['site_id'] ? ' selected' : '') . '>' . h($s['name']) . '</option>'; echo '</select></div>';
    echo '<div><label class="f">場所の種類</label><select name="kind"><option value="">（選ぶ）</option>'; foreach (kk_place_kinds() as $k) echo '<option' . ($k === $pl['kind'] ? ' selected' : '') . '>' . h($k) . '</option>'; echo '</select></div></div>';
    echo '<label class="f">保管場所の名前</label><input type="text" name="name" value="' . h($pl['name']) . '" required placeholder="例：第2倉庫・塗装場・屋外タンク No.1">';
    echo '<label class="f">許可・届出の区分</label><select name="permit">'; foreach (kk_permits() as $k => $t) echo '<option value="' . h($k) . '"' . ($k === $pl['permit'] ? ' selected' : '') . '>' . h($t) . '</option>'; echo '</select>';
    echo '<p class="mut" style="margin-top:4px">区分を超えたかどうかを見るのに使います。製造所等は許可で定めた倍数、少量危険物は指定数量未満（1倍未満）、5分の1未満は ' . h(kk_q(KK_SMALL_RATIO)) . ' 倍未満が上限です。</p>';
    echo '<div class="grid2"><div><label class="f">許可・届出の番号</label><input type="text" name="permit_no" value="' . h($pl['permit_no']) . '" placeholder="例：第123号"></div><div><label class="f">許可・承認の倍数（製造所等・仮貯蔵のとき）</label><input type="text" inputmode="decimal" name="permit_ratio" value="' . h($pl['permit_ratio'] !== null ? kk_q($pl['permit_ratio']) : '') . '" placeholder="例：10"></div></div>';
    echo '<label class="f">メモ（床面積・消火設備・保安監督者など）</label><textarea name="note">' . h($pl['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn">保存</button><a class="btn gray" href="' . h($id ? kk_u('place', array('id' => $id)) : kk_u()) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この保管場所と、中の品物・入出庫の記録をすべて消します。よろしいですか？\')">保管場所を消す</button>';
    echo '</p></form></div>';
    kk_foot();
}

/** 品物の表（場所の画面・印刷で使う）。 */
function kk_items_table(array $c, bool $links = true): string
{
    $o = '<div class="scroll-x"><table><tr><th>製品名</th><th>類・品名・性質</th><th class="n">引火点</th><th>容器</th><th class="n">在庫</th><th class="n">指定数量</th><th class="n">倍数</th></tr>';
    foreach ($c['lines'] as $l) {
        $row = $l['row']; $w = kk_item_warn($l);
        $o .= '<tr><td>' . ($links ? '<a href="' . h(kk_u('item', array('id' => $l['id']))) . '"><b>' . h($l['name']) . '</b></a>' : '<b>' . h($l['name']) . '</b>') . ($l['maker'] ? '<br><span class="mut">' . h($l['maker']) . '</span>' : '')
            . ($w && $links ? '<br><span class="warn">' . h(implode('／', $w)) . '</span>' : '') . '</td>'
            . '<td>' . ($row ? h(kk_kubun_name($row)) : '<span class="warn">区分が未定</span>') . ($l['hinmei'] !== '' && $l['hinmei'] !== null && (!$row || $l['hinmei'] !== $row['hinmei']) ? '<br><span class="mut">品名 ' . h($l['hinmei']) . '</span>' : '') . '</td>'
            . '<td class="n">' . ($l['flash'] !== null ? h(kk_q($l['flash'])) . '℃' : '<span class="mut">不明</span>') . '</td>'
            . '<td>' . h($l['container']) . ($l['per_qty'] ? '<br><span class="mut">1個 ' . h(kk_q($l['per_qty'])) . ' ' . h($l['unit']) . ($l['per_qty'] > 0 ? '・' . h(kk_q(floor((float)$l['stock'] / (float)$l['per_qty'] * 1000) / 1000)) . '個分' : '') . '</span>' : '') . '</td>'
            . '<td class="n">' . h(kk_q($l['stock'])) . ' ' . h($l['unit']) . ($row && $l['unit'] !== $row['unit'] && $l['conv'] !== null ? '<br><span class="mut">＝' . h(kk_q($l['conv'])) . ' ' . h($row['unit']) . '（比重 ' . h(kk_q($l['sg'])) . '）</span>' : '') . '</td>'
            . '<td class="n">' . ($row ? h(number_format($row['qty'])) . ' ' . h($row['unit']) : '') . '</td>'
            . '<td class="n">' . ($l['r'] !== null ? '<b>' . kk_r($l['r']) . '</b>' : '<span class="warn">入らない</span>') . '</td></tr>';
    }
    return $o . '<tr class="sum"><td colspan="6">倍数の合計（それぞれの在庫 ÷ 指定数量 の和）</td><td class="n">' . kk_r($c['ratio']) . '</td></tr></table></div>';
}

function kk_page_place(): void
{
    $id = (int)($_GET['id'] ?? 0); $pl = kk_place($id); if (!$pl) { kk_404(); return; }
    $c = kk_place_calc($id); $j = kk_judge($pl, $c['ratio']); $lim = kk_limit($pl);
    $pts = array_map(fn($m) => array($m['at'], (float)$m['ratio_after']), kk_all('SELECT at, ratio_after FROM moves WHERE place_id = ? ORDER BY at, id', array($id)));
    kk_head($pl['name'] . '｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<div class="card"><div style="display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap"><div style="flex:1;min-width:0"><p class="mut" style="margin:0">' . h($pl['site_name']) . ($pl['kind'] ? '・' . h($pl['kind']) : '') . '</p><h1>' . h($pl['name']) . '</h1>'
       . '<p class="mut">' . h(kk_permits()[$pl['permit']] ?? '') . ($pl['permit_no'] ? '・' . h($pl['permit_no']) : '') . ($pl['permit_ratio'] !== null && in_array($pl['permit'], array('seizo', 'kari'), true) ? '・許可の倍数 ' . h(kk_q($pl['permit_ratio'])) . ' 倍' : '') . '</p></div>'
       . '<div style="min-width:220px"><div class="ratio">' . kk_r($c['ratio']) . '<small> 倍</small></div>' . kk_band_tag($j) . ' ' . kk_lv($j['level']) . kk_bar($c['ratio'], $lim, $j['level']) . '</div></div>'
       . '<p style="margin-top:10px"><b>' . h($j['msg']) . '</b><br><span class="mut">目安：' . h($j['t']) . '。' . h($j['d']) . '</span></p>';
    if ($c['unconv'] || $c['nokubun']) echo '<div class="err">倍数に入っていない品が ' . (count($c['unconv']) + count($c['nokubun'])) . '件あります（区分が未定・単位の換算ができない）。実際の倍数はこれより大きいかもしれません。</div>';
    if ($pl['note']) echo '<p class="mut" style="white-space:pre-wrap">' . h($pl['note']) . '</p>';
    echo '<p class="noprint" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px"><a class="btn sm" href="' . h(kk_u('item_edit', array('place' => $id))) . '">＋ 品物を足す</a><a class="btn gray sm" href="' . h(kk_u('print', array('place' => $id))) . '" target="_blank">印刷</a><a class="btn gray sm" href="' . h(kk_u('csv', array('place' => $id))) . '">CSV</a><a class="btn gray sm" href="' . h(kk_u('place_edit', array('id' => $id))) . '">場所を直す</a></p></div>';
    echo '<div class="card"><h2>品物と倍数の内訳（' . count($c['lines']) . '件）</h2>';
    if (!$c['lines']) echo '<p class="mut">まだ品物がありません。「＋ 品物を足す」から登録してください。</p>'; else echo kk_items_table($c);
    echo '</div>';
    if ($pts) {
        echo '<div class="card"><h2>倍数の推移</h2><div class="chart">' . kk_svg_ratio($pts, $lim) . '</div><p class="mut">入出庫を記録するたびに、その時点の倍数が残ります。点線は ' . h(kk_q(KK_SMALL_RATIO)) . ' 倍・1倍' . ($lim !== null && $lim != 1 && $lim != KK_SMALL_RATIO ? '・この場所の上限 ' . h(kk_q($lim)) . ' 倍（赤）' : ($lim !== null ? '（この場所の上限は赤）' : '')) . '。</p>';
        $ms = kk_all('SELECT m.*, i.name, i.unit FROM moves m JOIN items i ON i.id = m.item_id WHERE m.place_id = ? ORDER BY m.at DESC, m.id DESC LIMIT 12', array($id));
        echo '<div class="scroll-x"><table><tr><th>日時</th><th>品物</th><th>入出庫</th><th class="n">量</th><th class="n">そのあとの倍数</th></tr>';
        foreach ($ms as $m) echo '<tr><td>' . h(substr($m['at'], 0, 16)) . '</td><td><a href="' . h(kk_u('item', array('id' => $m['item_id']))) . '">' . h($m['name']) . '</a></td><td>' . h(kk_kind_name($m['kind'])) . '</td><td class="n">' . ((float)$m['qty'] > 0 ? '+' : '') . h(kk_q($m['qty'])) . ' ' . h($m['unit']) . '</td><td class="n">' . kk_r((float)$m['ratio_after']) . '</td></tr>';
        echo '</table></div><p style="margin-top:8px"><a href="' . h(kk_u('moves', array('place' => $id))) . '">この場所の記録をすべて見る</a></p></div>';
    }
    kk_foot();
}

/** 品物の入力欄の値を、POST から読む（確かめは呼ぶ側）。 */
function kk_item_from_post(): array
{
    $hv = (string)($_POST['hinmei'] ?? ''); $rui = null; $hn = '';
    if (preg_match('/^([1-6])\|(.+)$/u', $hv, $m)) { $rui = (int)$m[1]; $hn = $m[2]; }
    $kubun = (string)($_POST['kubun'] ?? ''); if (isset(kk_table()[$kubun])) $rui = kk_table()[$kubun]['rui']; else $kubun = '';
    return array('place_id' => (int)($_POST['place_id'] ?? 0), 'name' => trim((string)($_POST['name'] ?? '')), 'maker' => trim((string)($_POST['maker'] ?? '')), 'rui' => $rui, 'hinmei' => $hn, 'kubun' => $kubun,
        'flash' => kk_num((string)($_POST['flash'] ?? '')), 'boil' => kk_num((string)($_POST['boil'] ?? '')), 'sg' => kk_num((string)($_POST['sg'] ?? '')), 'container' => trim((string)($_POST['container'] ?? '')),
        'per_qty' => kk_num((string)($_POST['per_qty'] ?? '')), 'unit' => in_array($_POST['unit'] ?? '', array('L', 'kg'), true) ? (string)$_POST['unit'] : 'L', 'cas' => trim((string)($_POST['cas'] ?? '')), 'note' => trim((string)($_POST['note'] ?? '')),
        'n0' => kk_num((string)($_POST['n0'] ?? '')), 'q0' => kk_num((string)($_POST['q0'] ?? '')));
}
function kk_item_check(array $v): string
{
    if ($v['name'] === '') return '製品名を入れてください。';
    if (!kk_place($v['place_id'])) return '保管場所を選んでください。';
    if ($v['hinmei'] !== '' && $v['kubun'] !== '' && !in_array($v['kubun'], kk_hinmei_list()[$v['rui']][$v['hinmei']] ?? array(), true)) return '品名「' . $v['hinmei'] . '」と、指定数量の区分（' . kk_kubun_name(kk_table()[$v['kubun']]) . '）が合いません。';
    foreach (array('sg' => '比重', 'per_qty' => '1個あたりの量', 'n0' => '個数', 'q0' => '在庫の量') as $k => $t) if ($v[$k] !== null && $v[$k] < 0) return $t . 'は0以上の数で入れてください。';
    if ($v['sg'] !== null && $v['sg'] == 0) return '比重は0より大きい数で入れてください（分からなければ空に）。';
    return '';
}
function kk_sds_save(int $item_id, ?array $f): string
{
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
    if ($f['error'] !== UPLOAD_ERR_OK || $f['size'] > KK_MAX_MB * 1048576) return 'SDS の PDF が大きすぎるか、送れませんでした（' . KK_MAX_MB . 'MB まで）。';
    if ((string)file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') return 'SDS は PDF のファイルを選んでください。';
    $d = kk_dir() . '/sds'; if (!is_dir($d)) mkdir($d, 0700, true);
    if (!move_uploaded_file($f['tmp_name'], $d . '/' . $item_id . '.pdf') && !copy($f['tmp_name'], $d . '/' . $item_id . '.pdf')) return 'SDS を保存できませんでした。';
    kk_db()->prepare('UPDATE items SET sds_name = ? WHERE id = ?')->execute(array(mb_substr(basename((string)$f['name']), 0, 200), $item_id));
    return '';
}

function kk_page_item_edit(int $id): void
{
    $it = $id ? kk_item($id) : null; if ($id && !$it) { kk_404(); return; }
    $places = kk_all('SELECT p.id, p.name, s.name site_name FROM places p JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.id');
    if (!$places) { header('Location: ' . kk_u('place_edit')); return; }
    $err = ''; $msg = ''; $draft = null; $sds_text = '';
    $v = $it ?: array('place_id' => (int)($_GET['place'] ?? $places[0]['id']), 'name' => '', 'maker' => '', 'rui' => null, 'hinmei' => '', 'kubun' => '', 'flash' => null, 'boil' => null, 'sg' => null, 'container' => '', 'per_qty' => null, 'unit' => 'L', 'cas' => '', 'note' => '', 'n0' => null, 'q0' => null, 'stock' => 0, 'sds_name' => null);
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $act = (string)($_POST['act'] ?? 'save'); $sds_text = (string)($_POST['sds_text'] ?? '');
        $v = array_merge($v, kk_item_from_post());
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        elseif ($act === 'rules' || $act === 'ai') {
            try {
                if (trim($sds_text) === '') throw new RuntimeException('SDS の本文を貼ってください。');
                if ($act === 'ai') {
                    $hits = array_values(array_filter($_SESSION['kk_ai'] ?? array(), fn($t) => $t > time() - 3600));
                    if (KK_DEMO && count($hits) >= 5) throw new RuntimeException('デモでは、AI の下書きは1時間に5回までです。');
                    $hits[] = time(); $_SESSION['kk_ai'] = $hits;
                    $draft = kk_ai_sds($sds_text);
                    $rule = kk_sds_rules($sds_text);   // AI が空にした欄は、決まった書き方で読めた値で埋める
                    foreach (array('rui', 'hinmei', 'kubun', 'flash', 'boil') as $k) if (($draft[$k] === null || $draft[$k] === '') && $rule[$k] !== null && $rule[$k] !== '') $draft[$k] = $rule[$k];
                } else $draft = kk_sds_rules($sds_text);
                foreach (array('name', 'maker', 'cas') as $k) if (!empty($draft[$k]) && $v[$k] === '') $v[$k] = $draft[$k];
                foreach (array('rui', 'hinmei', 'kubun', 'flash', 'boil') as $k) if ($draft[$k] !== null && $draft[$k] !== '') $v[$k] = $draft[$k];
                if ($v['kubun'] !== '' && isset(kk_table()[$v['kubun']])) $v['unit'] = kk_table()[$v['kubun']]['unit'];
                $msg = ($act === 'ai' ? 'AI' : 'SDS の文') . 'から下書きを入れました。SDS と照らして確かめてから「保存」を押してください（押すまで保存されません）。';
            } catch (Throwable $e) { $err = $e->getMessage(); }
        } else {
            if (!empty($_POST['delete']) && $it) {   // 品物の入出庫の記録も一緒に消える
                kk_db()->prepare('DELETE FROM items WHERE id = ?')->execute(array($id)); @unlink(kk_dir() . '/sds/' . $id . '.pdf');
                header('Location: ' . kk_u('place', array('id' => $it['place_id']))); return;
            }
            $err = kk_item_check($v);
            if ($err === '') {
                $db = kk_db();
                $a = array($v['place_id'], $v['name'], $v['maker'], $v['rui'], $v['hinmei'], $v['kubun'], $v['flash'], $v['boil'], $v['sg'], $v['container'], $v['per_qty'], $v['unit'], $v['cas'], $v['note'], kk_now());
                if ($it) {
                    $db->prepare('UPDATE items SET place_id=?, name=?, maker=?, rui=?, hinmei=?, kubun=?, flash=?, boil=?, sg=?, container=?, per_qty=?, unit=?, cas=?, note=?, updated_at=? WHERE id=?')->execute(array_merge($a, array($id)));
                    if ((int)$it['place_id'] !== $v['place_id']) {
                        $to = kk_place($v['place_id']);
                        kk_mark($id, (int)$it['place_id'], 'moveout', '→ ' . $to['name']); kk_mark($id, $v['place_id'], 'movein', '← ' . kk_place((int)$it['place_id'])['name']);
                    } elseif ($it['kubun'] !== $v['kubun'] || $it['unit'] !== $v['unit'] || (string)$it['sg'] !== (string)$v['sg']) kk_mark($id, $v['place_id'], 'edit', '');
                } else {
                    $db->prepare('INSERT INTO items (place_id, name, maker, rui, hinmei, kubun, flash, boil, sg, container, per_qty, unit, cas, note, updated_at, stock, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)')->execute(array_merge($a, array(kk_now())));
                    $id = (int)$db->lastInsertId();
                    $q0 = $v['q0'] ?? ($v['n0'] !== null && $v['per_qty'] ? $v['n0'] * $v['per_qty'] : 0.0);
                    kk_move($id, 'init', (float)$q0, '登録したときの在庫');
                }
                $e2 = kk_sds_save($id, $_FILES['sds'] ?? null);
                if (!empty($_POST['sds_del']) && $it) { @unlink(kk_dir() . '/sds/' . $id . '.pdf'); $db->prepare('UPDATE items SET sds_name = NULL WHERE id = ?')->execute(array($id)); }
                header('Location: ' . kk_u('item', array('id' => $id) + ($e2 !== '' ? array('e' => $e2) : array()))); return;
            }
        }
    }
    kk_head(($id ? '品物を直す' : '品物を足す') . '｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<div class="card" style="max-width:860px"><h1>' . ($id ? '品物を直す' : '品物を足す') . '</h1>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    if ($draft) {
        echo '<div class="note"><b>読み取った下書き</b>：' . h(trim(($draft['rui'] ? '第' . $draft['rui'] . '類 ' : '') . $draft['hinmei'] . ' ' . ($draft['kubun'] !== '' ? '（' . kk_kubun_name(kk_table()[$draft['kubun']], true) . '）' : ''))) . ($draft['flash'] !== null ? '・引火点 ' . h(kk_q($draft['flash'])) . '℃' : '') . ($draft['boil'] !== null ? '・沸点 ' . h(kk_q($draft['boil'])) . '℃' : '');
        if ($draft['evidence']) echo '<br>根拠にした文：' . h(implode('　／　', $draft['evidence']));
        if ($draft['notes']) echo '<br>' . h(implode('。', $draft['notes'])) . '。';
        echo '</div>';
    }
    echo '<form method="post" enctype="multipart/form-data">' . kk_csrf();
    echo '<details class="noprint"' . ($draft || $sds_text !== '' || !$id ? ' open' : '') . ' style="background:#fdf9f6;border:1px solid var(--line);border-radius:12px;padding:10px 14px;margin-bottom:8px"><summary><b>SDS の本文を貼って下書きを作る</b></summary>'
       . '<p class="mut" style="margin-top:6px">SDS（安全データシート）の文字を全部コピーして貼り、ボタンを押すと、消防法の類・品名・性質と引火点を読み取って下の欄に入れます。入れた値は下書きです。SDS と照らして確かめてから保存してください。</p>'
       . '<textarea name="sds_text" style="min-height:120px" placeholder="例：15. 適用法令　消防法：第4類引火性液体、第一石油類非水溶性液体 …　9. 物理的及び化学的性質　引火点：4℃ …">' . h($sds_text) . '</textarea>'
       . '<p style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn ghost sm" name="act" value="rules" formnovalidate>SDS の文から読み取る</button>' . (KK_AI_URL !== '' ? '<button class="btn ghost sm" name="act" value="ai" formnovalidate onclick="this.textContent=\'AI が読んでいます…（30秒ほど）\'">AI に下書きさせる</button>' : '') . '</p></details>';
    echo '<div class="grid2"><div><label class="f">製品名</label><input type="text" name="name" value="' . h($v['name']) . '" required placeholder="例：ラッカーシンナー"></div><div><label class="f">メーカー</label><input type="text" name="maker" value="' . h($v['maker']) . '"></div></div>';
    echo '<div class="grid2"><div><label class="f">保管場所</label><select name="place_id">'; foreach ($places as $p) echo '<option value="' . (int)$p['id'] . '"' . ((int)$p['id'] === (int)$v['place_id'] ? ' selected' : '') . '>' . h($p['site_name'] . '／' . $p['name']) . '</option>'; echo '</select></div>';
    echo '<div><label class="f">CAS 番号（主成分）</label><input type="text" name="cas" value="' . h($v['cas']) . '" placeholder="例：108-88-3"></div></div>';
    $hv = $v['rui'] && $v['hinmei'] !== '' ? $v['rui'] . '|' . $v['hinmei'] : '';
    echo '<div class="grid2"><div><label class="f">類・品名（消防法 別表第一）</label><select name="hinmei" id="hn"><option value="">（分からない・選ばない）</option>';
    foreach (kk_hinmei_list() as $r => $list) { echo '<optgroup label="第' . $r . '類 ' . h(kk_rui_names()[$r]) . '">'; foreach ($list as $n => $ids) echo '<option value="' . h($r . '|' . $n) . '" data-ids="' . h(implode(',', $ids)) . '"' . ($hv === $r . '|' . $n ? ' selected' : '') . '>' . h('第' . $r . '類 ' . $n) . '</option>'; echo '</optgroup>'; }
    echo '</select></div><div><label class="f">指定数量の区分（性質・水溶性）</label><select name="kubun" id="kb"><option value="">（未定）</option>';
    foreach (kk_table() as $row) echo '<option value="' . h($row['id']) . '" data-unit="' . h($row['unit']) . '"' . ($v['kubun'] === $row['id'] ? ' selected' : '') . '>' . h(kk_kubun_name($row, true)) . '</option>';
    echo '</select></div></div><p class="mut" style="margin-top:4px">第4類は品名（第一石油類など）と水溶性・非水溶性で、第1・3・5類と第2類の金属粉などは性質（第一種〜）で指定数量が決まります。性質は試験の結果で決まるので、SDS の「適用法令」の欄で確かめてください。区分が未定の品は倍数に入りません。</p>';
    echo '<div class="grid3"><div><label class="f">引火点（℃）</label><input type="text" inputmode="decimal" name="flash" id="fl" value="' . h($v['flash'] !== null ? kk_q($v['flash']) : '') . '" placeholder="分からなければ空"></div><div><label class="f">沸点（℃・特殊引火物の判定に）</label><input type="text" inputmode="decimal" name="boil" value="' . h($v['boil'] !== null ? kk_q($v['boil']) : '') . '"></div>'
       . '<div><label class="f">比重（単位を換算するとき）</label><input type="text" inputmode="decimal" name="sg" value="' . h($v['sg'] !== null ? kk_q($v['sg']) : '') . '" placeholder="例：0.87"></div></div><p class="mut" id="g4" style="margin-top:4px"></p>';
    echo '<div class="grid3"><div><label class="f">容器</label><input type="text" name="container" value="' . h($v['container']) . '" placeholder="例：18L 缶・200L ドラム"></div><div><label class="f">1個あたりの量</label><input type="text" inputmode="decimal" name="per_qty" id="pq" value="' . h($v['per_qty'] !== null ? kk_q($v['per_qty']) : '') . '"></div>'
       . '<div><label class="f">単位</label><select name="unit" id="un"><option' . ($v['unit'] === 'L' ? ' selected' : '') . '>L</option><option' . ($v['unit'] === 'kg' ? ' selected' : '') . '>kg</option></select></div></div>';
    if (!$id) echo '<div class="grid2"><div><label class="f">いまの在庫：個数</label><input type="text" inputmode="decimal" name="n0" value="' . h($v['n0'] !== null ? kk_q($v['n0']) : '') . '" placeholder="個数 × 1個あたりの量"></div><div><label class="f">または 在庫の量（L・kg）</label><input type="text" inputmode="decimal" name="q0" value="' . h($v['q0'] !== null ? kk_q($v['q0']) : '') . '"></div></div>';
    else echo '<p class="mut" style="margin-top:8px">在庫：<b>' . h(kk_q($it['stock'])) . ' ' . h($it['unit']) . '</b>（在庫は品物の画面の「入出庫」で動かします。記録が残ります）</p>';
    echo '<label class="f">SDS（PDF・' . KK_MAX_MB . 'MB まで）</label><input type="file" name="sds" accept="application/pdf,.pdf">' . ($id && $it['sds_name'] ? '<p class="mut">いまの SDS：' . h($it['sds_name']) . '　<label><input type="checkbox" name="sds_del" value="1"> 外す</label></p>' : '');
    echo '<label class="f">メモ</label><textarea name="note" style="min-height:60px">' . h($v['note']) . '</textarea>';
    echo '<p style="margin-top:14px;display:flex;gap:8px;flex-wrap:wrap"><button class="btn" name="act" value="save">保存</button><a class="btn gray" href="' . h($id ? kk_u('item', array('id' => $id)) : kk_u('place', array('id' => $v['place_id']))) . '">戻る</a>';
    if ($id) echo '<span style="flex:1"></span><button class="btn gray sm" name="delete" value="1" onclick="return confirm(\'この品物と入出庫の記録を消します。よろしいですか？\')">品物を消す</button>';
    echo '</p></form></div>';
    echo '<script>(function(){var hn=document.getElementById("hn"),kb=document.getElementById("kb"),un=document.getElementById("un"),fl=document.getElementById("fl"),g=document.getElementById("g4");'
       . 'function filt(){var o=hn.options[hn.selectedIndex],ids=o&&o.dataset.ids?o.dataset.ids.split(","):null;Array.prototype.forEach.call(kb.options,function(x){if(!x.value)return;x.hidden=!!ids&&ids.indexOf(x.value)<0});'
       . 'if(ids&&ids.indexOf(kb.value)<0){kb.value=ids.length===1?ids[0]:""}if(ids&&ids.length===1)kb.value=ids[0];unit()}'
       . 'function unit(){var o=kb.options[kb.selectedIndex];if(o&&o.dataset.unit&&!un.dataset.touched)un.value=o.dataset.unit;guess()}'
       . 'function guess(){var v=parseFloat((fl.value||"").replace(/[^0-9.\-]/g,"")),h=hn.value.indexOf("4|")===0||kb.value.indexOf("4-")===0;if(isNaN(v)||!h){g.textContent="";return}'
       . 'var t=v<21?"第一石油類（21℃未満）"+(v<=-20?"。沸点が40℃以下なら特殊引火物":""):v<70?"第二石油類（21℃以上70℃未満）":v<200?"第三石油類（70℃以上200℃未満）":v<250?"第四石油類（200℃以上250℃未満）":"第4類の石油類に当たらない（250℃以上）";'
       . 'g.textContent="引火点からの品名の目安："+t+"。アルコール類・動植物油類は組成・由来で決まります（消防法 別表第一 備考）。"}'
       . 'hn.addEventListener("change",filt);kb.addEventListener("change",unit);un.addEventListener("change",function(){un.dataset.touched=1});fl.addEventListener("input",guess);'
       . 'var o=hn.options[hn.selectedIndex],ids=o&&o.dataset.ids?o.dataset.ids.split(","):null;Array.prototype.forEach.call(kb.options,function(x){if(x.value&&ids)x.hidden=ids.indexOf(x.value)<0});' . ($id ? 'un.dataset.touched=1;' : '') . 'guess()})();</script>';
    kk_foot();
}

function kk_page_item(): void
{
    $id = (int)($_GET['id'] ?? 0); $it = kk_item($id); if (!$it) { kk_404(); return; }
    $msg = ''; $err = (string)($_GET['e'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!kk_csrf_ok()) $err = '画面を開き直してから、もう一度やってください。';
        else {
            try {
                $kind = (string)($_POST['kind'] ?? ''); $n = kk_num((string)($_POST['n'] ?? '')); $q = kk_num((string)($_POST['q'] ?? ''));
                if ($q === null && $n !== null) { if (!$it['per_qty']) throw new RuntimeException('1個あたりの量が登録されていないので、個数では入れられません。量で入れてください。'); $q = $n * (float)$it['per_qty']; }
                if ($q === null) throw new RuntimeException('個数か量を入れてください。');
                $at = trim((string)($_POST['at'] ?? '')); $at = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $at) ? str_replace('T', ' ', $at) . ':00' : null;
                if (!isset(kk_move_kinds()[$kind])) throw new RuntimeException('入出庫の種類を選んでください。');
                kk_move($id, $kind, $q, trim((string)($_POST['memo'] ?? '')), $at);
                header('Location: ' . kk_u('item', array('id' => $id, 'ok' => 1))); return;
            } catch (Throwable $e) { $err = $e->getMessage(); }
        }
    }
    if (!empty($_GET['ok'])) $msg = '記録しました。';
    $pl = kk_place((int)$it['place_id']); $row = kk_table()[(string)$it['kubun']] ?? null; $c = kk_place_calc((int)$it['place_id']); $mine = null;
    foreach ($c['lines'] as $l) if ((int)$l['id'] === $id) $mine = $l;
    $j = kk_judge($pl, $c['ratio']); $w = kk_item_warn($it);
    kk_head($it['name'] . '｜Kurage 危険物 指定数量台帳'); kk_top('');
    echo '<p class="mut" style="margin:4px 0"><a href="' . h(kk_u('place', array('id' => $pl['id']))) . '">← ' . h($pl['site_name'] . '／' . $pl['name']) . '</a></p>';
    if ($msg) echo '<div class="ok-msg">' . h($msg) . '</div>'; if ($err) echo '<div class="err">' . h($err) . '</div>';
    echo '<div class="card"><div style="display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap"><div style="flex:1;min-width:0"><h1>' . h($it['name']) . '</h1><p class="mut">' . h($it['maker']) . '</p>';
    if ($w) echo '<p class="warn">' . h(implode('／', $w)) . '</p>';
    echo '</div><div><div class="ratio">' . h(kk_q($it['stock'])) . '<small> ' . h($it['unit']) . '</small></div><span class="mut">この品の倍数 ' . ($mine && $mine['r'] !== null ? kk_r($mine['r']) : '—') . '・場所の合計 ' . kk_r($c['ratio']) . ' ' . kk_lv($j['level']) . '</span></div></div>';
    echo '<dl class="meta" style="margin-top:8px"><dt>類・品名</dt><dd>' . h($it['rui'] ? '第' . $it['rui'] . '類 ' . kk_rui_names()[(int)$it['rui']] . ($it['hinmei'] ? '・' . $it['hinmei'] : '') : '（未定）') . '</dd>'
       . '<dt>指定数量の区分</dt><dd>' . ($row ? h(kk_kubun_name($row, true)) : '（未定）') . '</dd>'
       . '<dt>引火点</dt><dd>' . ($it['flash'] !== null ? h(kk_q($it['flash'])) . ' ℃' : '分からない') . ($it['boil'] !== null ? '　沸点 ' . h(kk_q($it['boil'])) . ' ℃' : '') . '</dd>'
       . '<dt>容器</dt><dd>' . h($it['container']) . ($it['per_qty'] ? '（1個 ' . h(kk_q($it['per_qty'])) . ' ' . h($it['unit']) . '）' : '') . '</dd>'
       . ($it['sg'] !== null ? '<dt>比重</dt><dd>' . h(kk_q($it['sg'])) . '</dd>' : '') . ($it['cas'] ? '<dt>CAS</dt><dd>' . h($it['cas']) . '</dd>' : '')
       . '<dt>SDS</dt><dd>' . ($it['sds_name'] && is_file(kk_dir() . '/sds/' . $id . '.pdf') ? '<a href="' . h(kk_u('sds', array('id' => $id))) . '" target="_blank">' . h($it['sds_name']) . '</a>' : '（未登録）') . '</dd>'
       . ($it['note'] ? '<dt>メモ</dt><dd style="white-space:pre-wrap">' . h($it['note']) . '</dd>' : '') . '</dl>';
    echo '<p class="noprint" style="margin-top:10px"><a class="btn gray sm" href="' . h(kk_u('item_edit', array('id' => $id))) . '">品物の情報を直す</a></p></div>';
    echo '<div class="card noprint"><h2>入出庫を記録する</h2><form method="post">' . kk_csrf() . '<div class="grid4"><div><label class="f">種類</label><select name="kind">';
    foreach (kk_move_kinds() as $k => $t) echo '<option value="' . h($k) . '">' . h($t) . '</option>';
    echo '</select></div><div><label class="f">個数' . ($it['per_qty'] ? '（1個 ' . h(kk_q($it['per_qty'])) . ' ' . h($it['unit']) . '）' : '') . '</label><input type="text" inputmode="decimal" name="n"' . ($it['per_qty'] ? '' : ' disabled placeholder="1個あたりの量が未登録"') . '></div>'
       . '<div><label class="f">または 量（' . h($it['unit']) . '）</label><input type="text" inputmode="decimal" name="q"></div><div><label class="f">日時（空ならいま）</label><input type="datetime-local" name="at"></div></div>'
       . '<label class="f">メモ</label><input type="text" name="memo" placeholder="例：納品・塗装ラインで使用・廃液として処理"><p style="margin-top:10px"><button class="btn">記録する</button></p></form>'
       . '<p class="mut">「棚卸し」は、数え直した量をそのまま入れると、その量に合わせます（差が記録に残ります）。</p></div>';
    $ms = kk_all('SELECT m.*, p.name pname FROM moves m LEFT JOIN places p ON p.id = m.place_id WHERE m.item_id = ? ORDER BY m.at DESC, m.id DESC', array($id));
    echo '<div class="card"><h2>記録（' . count($ms) . '件）</h2><div class="scroll-x"><table><tr><th>日時</th><th>入出庫</th><th class="n">量</th><th class="n">そのあとの在庫</th><th class="n">場所の倍数</th><th>メモ</th></tr>';
    foreach ($ms as $m) echo '<tr><td>' . h(substr($m['at'], 0, 16)) . '</td><td>' . h(kk_kind_name($m['kind'])) . '</td><td class="n">' . ((float)$m['qty'] > 0 ? '+' : '') . h(kk_q($m['qty'])) . '</td><td class="n">' . h(kk_q($m['stock_after'])) . ' ' . h($it['unit']) . '</td><td class="n">' . kk_r((float)$m['ratio_after']) . '<br><span class="mut">' . h($m['pname']) . '</span></td><td>' . h($m['memo']) . '</td></tr>';
    echo '</table></div></div>';
    kk_foot();
}

function kk_page_sds(): void
{
    $it = kk_item((int)($_GET['id'] ?? 0)); $f = $it ? kk_dir() . '/sds/' . (int)$it['id'] . '.pdf' : '';
    if (!$it || !is_file($f)) { http_response_code(404); return; }
    header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string)$it['sds_name'])); header('Cache-Control: private, no-store');
    readfile($f);
}

function kk_page_unknown(): void
{
    $rows = kk_all('SELECT i.*, p.name pname, s.name sname FROM items i JOIN places p ON p.id = i.place_id JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.id, i.name');
    $flash = array(); $other = array();
    foreach ($rows as $r) { $w = kk_item_warn($r); if (!$w) continue; $has = (bool)array_filter($w, fn($x) => str_starts_with($x, '引火点が分かりません')); $r['w'] = $w; if ($has) $flash[] = $r; else $other[] = $r; }
    kk_head('引火点が分からない品｜Kurage 危険物 指定数量台帳'); kk_top('unknown');
    echo '<div class="card"><h1>引火点が分からない品（' . count($flash) . '件）</h1><p>第4類（引火性液体）の品名は、引火点で決まります（消防法 別表第一 備考：特殊引火物・第一石油類 21℃未満・第二石油類 21℃以上70℃未満・第三石油類 70℃以上200℃未満・第四石油類 200℃以上250℃未満）。'
       . '品名が決まらないと指定数量が決まらず、倍数を正しく出せません。第2類の引火性固体も、引火点（40℃未満）で決まります。SDS の「物理的及び化学的性質」の欄で引火点を確かめ、SDS が無ければメーカーに取り寄せてください。</p>';
    if (!$flash) echo '<p class="mut">ありません。</p>';
    else { echo '<div class="scroll-x"><table><tr><th>製品名</th><th>保管場所</th><th>類・品名</th><th class="n">在庫</th><th>SDS</th></tr>'; foreach ($flash as $r) echo '<tr><td><a href="' . h(kk_u('item_edit', array('id' => $r['id']))) . '"><b>' . h($r['name']) . '</b></a><br><span class="mut">' . h($r['maker']) . '</span></td><td>' . h($r['sname'] . '／' . $r['pname']) . '</td><td>' . h($r['rui'] ? '第' . $r['rui'] . '類 ' . $r['hinmei'] : '（未定）') . '</td><td class="n">' . h(kk_q($r['stock'])) . ' ' . h($r['unit']) . '</td><td>' . ($r['sds_name'] ? 'あり' : '<span class="warn">なし</span>') . '</td></tr>'; echo '</table></div>'; }
    echo '</div><div class="card"><h2>ほかに確かめが要る品（' . count($other) . '件）</h2><p class="mut">区分が未定・単位の換算ができない・引火点と品名が合わない品です。</p>';
    if (!$other) echo '<p class="mut">ありません。</p>';
    else { echo '<div class="scroll-x"><table><tr><th>製品名</th><th>保管場所</th><th>確かめること</th></tr>'; foreach ($other as $r) echo '<tr><td><a href="' . h(kk_u('item_edit', array('id' => $r['id']))) . '"><b>' . h($r['name']) . '</b></a></td><td>' . h($r['sname'] . '／' . $r['pname']) . '</td><td class="warn">' . h(implode('／', $r['w'])) . '</td></tr>'; echo '</table></div>'; }
    echo '</div>';
    kk_foot();
}

function kk_page_moves(): void
{
    $pid = (int)($_GET['place'] ?? 0); $pl = $pid ? kk_place($pid) : null;
    $ms = kk_all('SELECT m.*, i.name, i.unit, p.name pname FROM moves m JOIN items i ON i.id = m.item_id LEFT JOIN places p ON p.id = m.place_id' . ($pl ? ' WHERE m.place_id = ?' : '') . ' ORDER BY m.at DESC, m.id DESC LIMIT 500', $pl ? array($pid) : array());
    kk_head('入出庫の記録｜Kurage 危険物 指定数量台帳'); kk_top('moves');
    echo '<div class="card"><h1>入出庫の記録' . ($pl ? '：' . h($pl['name']) : '') . '</h1><p class="mut">新しい順に500件まで。「場所の倍数」は、その記録のあとの保管場所の倍数です。</p>';
    $places = kk_all('SELECT id, name FROM places ORDER BY id');
    echo '<p class="mut"><a href="' . h(kk_u('moves')) . '"' . (!$pl ? ' style="font-weight:800"' : '') . '>すべて</a>'; foreach ($places as $p) echo '　<a href="' . h(kk_u('moves', array('place' => $p['id']))) . '"' . ($pid === (int)$p['id'] ? ' style="font-weight:800"' : '') . '>' . h($p['name']) . '</a>'; echo '</p>';
    echo '<div class="scroll-x"><table><tr><th>日時</th><th>保管場所</th><th>品物</th><th>入出庫</th><th class="n">量</th><th class="n">在庫</th><th class="n">場所の倍数</th><th>メモ</th></tr>';
    foreach ($ms as $m) echo '<tr><td>' . h(substr($m['at'], 0, 16)) . '</td><td>' . h($m['pname']) . '</td><td><a href="' . h(kk_u('item', array('id' => $m['item_id']))) . '">' . h($m['name']) . '</a></td><td>' . h(kk_kind_name($m['kind'])) . '</td><td class="n">' . ((float)$m['qty'] > 0 ? '+' : '') . h(kk_q($m['qty'])) . ' ' . h($m['unit']) . '</td><td class="n">' . h(kk_q($m['stock_after'])) . '</td><td class="n">' . kk_r((float)$m['ratio_after']) . '</td><td>' . h($m['memo']) . '</td></tr>';
    echo '</table></div>' . (!$ms ? '<p class="mut">まだ記録がありません。</p>' : '') . '</div>';
    kk_foot();
}

function kk_page_calc(): void
{
    kk_head('指定数量の倍数の計算｜Kurage 危険物 指定数量台帳'); kk_top('calc');
    $opts = ''; foreach (kk_table() as $r) $opts .= '<option value="' . h($r['id']) . '">' . h(kk_kubun_name($r, true)) . '</option>';
    echo '<div class="card"><h1>指定数量の倍数の計算</h1><p>同じ場所に置く危険物の「数量 ÷ 指定数量」を足した値が倍数です。品名や指定数量が違う危険物が2つ以上あるときも、商の和が1以上なら指定数量以上とみなされます（消防法第10条第2項）。ここでの計算は保存しません。</p>'
       . '<div class="scroll-x"><table id="ct"><tr><th>区分（類・品名・性質）</th><th class="n">数量</th><th>単位</th><th class="n">比重</th><th class="n">倍数</th><th></th></tr></table></div>'
       . '<p style="margin-top:8px"><button class="btn ghost sm" type="button" id="add">＋ 行を足す</button></p>'
       . '<div style="margin-top:10px"><div class="ratio" id="tot">0.000<small> 倍</small></div><p id="tb"></p></div>'
       . '<p class="mut">例：ガソリン（第一石油類・非水溶性 200L）を 100L、灯油（第二石油類・非水溶性 1,000L）を 500L 置くと、100÷200＋500÷1,000＝0.5＋0.5＝1.0 倍で、指定数量以上になります。</p></div>';
    echo '<template id="rt"><tr><td><select class="k">' . $opts . '</select></td><td><input type="text" inputmode="decimal" class="q" style="width:7em"></td><td><select class="u"><option>L</option><option>kg</option></select></td><td><input type="text" inputmode="decimal" class="s" style="width:5em" placeholder="単位が違うとき"></td><td class="n r"></td><td><button type="button" class="btn gray sm x">消す</button></td></tr></template>';
    $tab = array(); foreach (kk_table() as $r) $tab[$r['id']] = array($r['qty'], $r['unit']);
    echo '<script>var T=' . json_encode($tab) . ',SM=' . json_encode((float)KK_SMALL_RATIO) . ';(function(){var ct=document.getElementById("ct"),tp=document.getElementById("rt");'
       . 'function f(x){return (Math.floor(x*1000+1e-7)/1000).toFixed(3)}function n(v){v=(v||"").replace(/[，,]/g,"").replace(/[０-９．]/g,function(c){return String.fromCharCode(c.charCodeAt(0)-65248)});return v===""?NaN:parseFloat(v)}'
       . 'function calc(){var s=0,bad=0;ct.querySelectorAll("tr.row").forEach(function(tr){var k=T[tr.querySelector(".k").value],q=n(tr.querySelector(".q").value),u=tr.querySelector(".u").value,sg=n(tr.querySelector(".s").value),c=q,r="";'
       . 'if(!isNaN(q)){if(u!==k[1]){c=isNaN(sg)||sg<=0?NaN:(k[1]==="L"?q/sg:q*sg)}if(isNaN(c)){r="比重が要る";bad++}else{var x=c/k[0];s+=x;r=f(x)}}tr.querySelector(".r").textContent=r});'
       . 'document.getElementById("tot").innerHTML=f(s)+"<small> 倍</small>";document.getElementById("tb").textContent=(s>=1?"指定数量以上：製造所等の許可が要る量です（目安）。":s>=SM?"少量危険物：多くの市町村の火災予防条例で届出の対象になる量です（目安。所轄の消防に確認）。":"指定数量の' . kk_ratio_word(KK_SMALL_RATIO) . '未満です（目安）。")+(bad?"　単位が違う行は比重を入れてください。":"")}'
       . 'function add(k,q){var tr=tp.content.firstElementChild.cloneNode(true);tr.className="row";if(k)tr.querySelector(".k").value=k;if(q)tr.querySelector(".q").value=q;tr.querySelector(".u").value=T[tr.querySelector(".k").value][1];'
       . 'tr.querySelector(".k").addEventListener("change",function(){tr.querySelector(".u").value=T[this.value][1];calc()});tr.querySelectorAll("input,select").forEach(function(e){e.addEventListener("input",calc)});tr.querySelector(".x").onclick=function(){tr.remove();calc()};ct.appendChild(tr);calc()}'
       . 'document.getElementById("add").onclick=function(){add()};add("4-1n","100");add("4-2n","500")})();</script>';
    kk_foot();
}

function kk_page_table(): void
{
    kk_head('指定数量の表｜Kurage 危険物 指定数量台帳'); kk_top('table');
    echo '<div class="card"><h1>指定数量の表（危険物の規制に関する政令 別表第三）</h1><p class="mut">出どころ：<a href="' . h(KK_TABLE_URL) . '" target="_blank" rel="noopener">' . h(KK_TABLE_SOURCE) . '</a>。数値は e-Gov の条文と突き合わせて確かめています。法令が改正されたら、この表も直す必要があります。</p>';
    echo '<div class="scroll-x"><table><tr><th>類</th><th>品名</th><th>性質</th><th class="n">指定数量</th></tr>';
    foreach (kk_table() as $r) echo '<tr><td>第' . $r['rui'] . '類 ' . h(kk_rui_names()[$r['rui']]) . '</td><td>' . h($r['hinmei']) . '</td><td>' . h($r['seishitsu']) . '</td><td class="n">' . h(number_format($r['qty'])) . ' ' . h($r['unit'] === 'L' ? 'リットル' : 'キログラム') . '</td></tr>';
    echo '</table></div></div>';
    echo '<div class="card"><h2>第4類の品名の決まり方（消防法 別表第一 備考）</h2><ul><li>特殊引火物：ジエチルエーテル、二硫化炭素その他1気圧で発火点が100℃以下のもの、または引火点が−20℃以下で沸点が40℃以下のもの</li><li>第一石油類：アセトン、ガソリンその他1気圧で引火点が21℃未満のもの</li><li>アルコール類：1分子の炭素の数が1〜3個の飽和一価アルコール（変性アルコールを含む。組成等で総務省令が定めるものを除く）</li><li>第二石油類：灯油、軽油その他引火点が21℃以上70℃未満のもの（塗料類などで総務省令が定めるものを除く）</li><li>第三石油類：重油、クレオソート油その他引火点が70℃以上200℃未満のもの（同）</li><li>第四石油類：ギヤー油、シリンダー油その他引火点が200℃以上250℃未満のもの（同）</li><li>動植物油類：動物の脂肉等または植物の種子・果肉から抽出したもので、引火点が250℃未満のもの</li></ul>'
       . '<p class="mut">水溶性液体：1気圧・20℃で同じ量の純水とゆるやかに混ぜ、流れがおさまったあとも均一な外観を保つもの（政令 別表第三 備考第十号）。それ以外は非水溶性液体。出どころ：<a href="' . h(KK_LAW_URL) . '" target="_blank" rel="noopener">消防法（e-Gov 法令検索）</a></p></div>';
    echo '<div class="card"><h2>品名の一覧（消防法 別表第一・政令第一条）</h2>';
    foreach (kk_hinmei_list() as $r => $list) echo '<h3>第' . $r . '類 ' . h(kk_rui_names()[$r]) . '</h3><p>' . h(implode('、', array_keys($list))) . '</p>';
    echo '</div>';
    kk_foot();
}

/** 印刷・CSV の対象の場所（place=ID か site=ID。無ければ全部）。 */
function kk_target_places(): array
{
    if (!empty($_GET['place'])) return kk_all('SELECT p.*, s.name site_name, s.address FROM places p JOIN sites s ON s.id = p.site_id WHERE p.id = ?', array((int)$_GET['place']));
    if (!empty($_GET['site'])) return kk_all('SELECT p.*, s.name site_name, s.address FROM places p JOIN sites s ON s.id = p.site_id WHERE s.id = ? ORDER BY p.id', array((int)$_GET['site']));
    return kk_all('SELECT p.*, s.name site_name, s.address FROM places p JOIN sites s ON s.id = p.site_id ORDER BY s.id, p.id');
}
function kk_page_print(): void
{
    $pls = kk_target_places(); if (!$pls) { kk_404(); return; }
    kk_head('危険物の一覧と倍数｜Kurage 危険物 指定数量台帳');
    echo '<div class="wrap" style="max-width:980px"><p class="noprint" style="margin:10px 0"><button class="btn" onclick="print()">印刷する</button> <a class="btn gray" href="' . h(kk_u()) . '">戻る</a></p>';
    foreach ($pls as $i => $pl) {
        $c = kk_place_calc((int)$pl['id']); $j = kk_judge($pl, $c['ratio']);
        echo '<div class="card blk"' . ($i ? ' style="break-before:page"' : '') . '><p style="text-align:right;margin:0" class="mut">' . h(KK_ORG_NAME) . '　' . date('Y年n月j日') . ' 現在</p><h1 style="text-align:center;font-size:21px;margin:6px 0 12px">危険物の貯蔵・取扱いの一覧と指定数量の倍数</h1>';
        echo '<table><tr><th style="width:9em">事業所</th><td>' . h($pl['site_name']) . ($pl['address'] ? '（' . h($pl['address']) . '）' : '') . '</td></tr><tr><th>保管場所</th><td>' . h($pl['name']) . ($pl['kind'] ? '（' . h($pl['kind']) . '）' : '') . '</td></tr>'
           . '<tr><th>許可・届出の区分</th><td>' . h(kk_permits()[$pl['permit']] ?? '') . ($pl['permit_no'] ? '　' . h($pl['permit_no']) : '') . ($pl['permit_ratio'] !== null && in_array($pl['permit'], array('seizo', 'kari'), true) ? '　許可の倍数 ' . h(kk_q($pl['permit_ratio'])) . ' 倍' : '') . '</td></tr>'
           . '<tr><th>倍数の合計</th><td><b>' . kk_r($c['ratio']) . ' 倍</b>　（目安：' . h($j['t']) . '）</td></tr></table>';
        echo '<div style="margin-top:10px">' . kk_items_table($c, false) . '</div>';
        if ($c['unconv'] || $c['nokubun']) echo '<p class="warn">区分が未定・単位の換算ができない品（' . (count($c['unconv']) + count($c['nokubun'])) . '件）は倍数に入っていません。</p>';
        echo '<p class="mut" style="margin-top:8px">倍数は、品物ごとの数量を危険物の規制に関する政令 別表第三の指定数量で除した商の和（消防法第10条第2項）。区分は目安で、届出・許可の要否と書式は所轄の消防に確認してください。この一覧は届出の資料の下書きです。</p></div>';
    }
    echo '</div><script>document.title=' . json_encode('危険物の一覧_' . date('Ymd'), JSON_UNESCAPED_UNICODE) . '</script></body></html>';
}
function kk_page_csv(): void
{
    $pls = kk_target_places();
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode('危険物の一覧_' . date('Ymd') . '.csv'));
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
    fputcsv($o, array('事業所', '保管場所', '場所の種類', '許可・届出の区分', '許可・届出の番号', '製品名', 'メーカー', '類', '品名', '性質', '引火点（℃）', '容器', '1個あたりの量', '在庫', '単位', '比重', '指定数量', '指定数量の単位', '倍数', '場所の倍数の合計', '区分の目安', 'CAS', '確かめること'));
    foreach ($pls as $pl) {
        $c = kk_place_calc((int)$pl['id']); $j = kk_judge($pl, $c['ratio']);
        foreach ($c['lines'] as $l) {
            $row = $l['row'];
            fputcsv($o, array($pl['site_name'], $pl['name'], $pl['kind'], kk_permits()[$pl['permit']] ?? '', $pl['permit_no'], $l['name'], $l['maker'], $l['rui'] ? '第' . $l['rui'] . '類' : '', $l['hinmei'] ?: ($row['hinmei'] ?? ''), $row['seishitsu'] ?? '',
                $l['flash'], $l['container'], $l['per_qty'], $l['stock'], $l['unit'], $l['sg'], $row['qty'] ?? '', $row['unit'] ?? '', $l['r'] !== null ? kk_r($l['r']) : '', kk_r($c['ratio']), $j['t'], $l['cas'], implode('／', kk_item_warn($l))));
        }
        if (!$c['lines']) fputcsv($o, array($pl['site_name'], $pl['name'], $pl['kind'], kk_permits()[$pl['permit']] ?? '', $pl['permit_no'], '', '', '', '', '', '', '', '', '', '', '', '', '', '', kk_r(0), $j['t'], '', ''));
    }
    fclose($o);
}

/* ================= AI（MCP）の窓口：読むだけ ================= */
function kk_place_digest(array $p): array
{
    $c = $p['calc'] ?? kk_place_calc((int)$p['id']); $j = $p['judge'] ?? kk_judge($p, $c['ratio']);
    return array('id' => (int)$p['id'], 'site' => $p['site_name'], 'name' => $p['name'], 'kind' => (string)$p['kind'], 'permit' => kk_permits()[$p['permit']] ?? $p['permit'], 'permit_no' => (string)$p['permit_no'],
        'permit_ratio' => $p['permit_ratio'] !== null ? (float)$p['permit_ratio'] : null, 'ratio' => (float)kk_r($c['ratio']), 'band_guide' => $j['t'], 'level' => $j['level'], 'message' => $j['msg'],
        'items_not_in_ratio' => count($c['unconv']) + count($c['nokubun']));
}
function kk_item_digest(array $l): array
{
    $row = $l['row'] ?? (kk_table()[(string)$l['kubun']] ?? null);
    return array_filter(array('id' => (int)$l['id'], 'name' => $l['name'], 'maker' => $l['maker'], 'class' => $l['rui'] ? '第' . $l['rui'] . '類' : null, 'hinmei' => $l['hinmei'] ?: ($row['hinmei'] ?? null),
        'kubun' => $row ? kk_kubun_name($row) : '（未定）', 'designated_quantity' => $row ? $row['qty'] . ' ' . $row['unit'] : null, 'flash_point_c' => $l['flash'] !== null ? (float)$l['flash'] : '不明',
        'stock' => (float)$l['stock'] . ' ' . $l['unit'], 'container' => $l['container'] ?: null, 'ratio' => isset($l['r']) && $l['r'] !== null ? (float)kk_r($l['r']) : null, 'cas' => $l['cas'] ?: null,
        'warnings' => kk_item_warn($l) ?: null), fn($v) => $v !== null && $v !== '');
}
function kk_api_mcp(): void
{
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    $out = function (int $c, array $a): void { http_response_code($c); echo json_encode($a, JSON_UNESCAPED_UNICODE); };
    $tok = (string)KK_API_TOKEN;
    if ($tok === '' || KK_DEMO) { $out(404, array('ok' => false, 'error' => 'AI の窓口は閉じています（KK_API_TOKEN が空）')); return; }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { $out(405, array('ok' => false, 'error' => 'POST で呼んでください')); return; }
    $ff = kk_dir() . '/mcp_fail.json'; $now = time(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $fails = is_file($ff) ? (json_decode((string)file_get_contents($ff), true) ?: array()) : array();
    $mine = array_values(array_filter($fails[$ip] ?? array(), fn($t) => $t > $now - 600));
    if (count($mine) >= 10) { $out(429, array('ok' => false, 'error' => '合言葉の間違いが続いたため、しばらく止めています')); return; }
    $sent = (string)($_SERVER['HTTP_X_KKIKENBUTSU_TOKEN'] ?? '');
    if ($sent === '' || !hash_equals($tok, $sent)) { $mine[] = $now; $fails[$ip] = $mine; @file_put_contents($ff, json_encode($fails), LOCK_EX); $out(401, array('ok' => false, 'error' => '合言葉（トークン）が違います')); return; }
    $in = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($in)) { $out(400, array('ok' => false, 'error' => '本文は JSON で送ってください')); return; }
    $cmd = (string)($in['cmd'] ?? ''); $a = is_array($in['args'] ?? null) ? $in['args'] : array();
    $note = '区分は倍数から出した目安。少量危険物の範囲や届出は市町村の火災予防条例で違うので、所轄の消防に確認する。';
    if ($cmd === 'places') {
        $res = array('places' => array_map('kk_place_digest', kk_places_judged()), 'note' => $note);
    } elseif ($cmd === 'place') {
        $p = kk_place((int)($a['id'] ?? 0)); if (!$p) { $out(404, array('ok' => false, 'error' => '保管場所が見つかりません')); return; }
        $c = kk_place_calc((int)$p['id']); $res = kk_place_digest($p + array('calc' => $c)) + array('items' => array_map('kk_item_digest', $c['lines']), 'note' => $note);
    } elseif ($cmd === 'items') {
        $q = '%' . trim((string)($a['q'] ?? '')) . '%'; $res = array();
        foreach (kk_all('SELECT i.*, p.name pname FROM items i JOIN places p ON p.id = i.place_id WHERE i.name LIKE ? OR i.maker LIKE ? OR i.hinmei LIKE ? OR i.cas LIKE ? ORDER BY i.name LIMIT 200', array($q, $q, $q, $q)) as $r) {
            if (!empty($a['needs_check']) && !kk_item_warn($r)) continue;
            $res[] = array('place' => $r['pname']) + kk_item_digest($r);
        }
    } elseif ($cmd === 'moves') {
        $lim = max(1, min(200, (int)($a['limit'] ?? 50))); $w = array(); $args = array();
        if (!empty($a['place_id'])) { $w[] = 'm.place_id = ?'; $args[] = (int)$a['place_id']; }
        if (!empty($a['item_id'])) { $w[] = 'm.item_id = ?'; $args[] = (int)$a['item_id']; }
        $res = array_map(fn($m) => array('at' => $m['at'], 'place' => $m['pname'], 'item' => $m['name'], 'kind' => kk_kind_name($m['kind']), 'qty' => (float)$m['qty'] . ' ' . $m['unit'], 'stock_after' => (float)$m['stock_after'], 'place_ratio_after' => (float)kk_r((float)$m['ratio_after']), 'memo' => (string)$m['memo']),
            kk_all('SELECT m.*, i.name, i.unit, p.name pname FROM moves m JOIN items i ON i.id = m.item_id LEFT JOIN places p ON p.id = m.place_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY m.at DESC, m.id DESC LIMIT ' . $lim, $args));
    } elseif ($cmd === 'table') {
        $res = array('source' => KK_TABLE_SOURCE, 'url' => KK_TABLE_URL, 'rows' => array_map(fn($r) => array('class' => '第' . $r['rui'] . '類', 'hinmei' => $r['hinmei'], 'property' => $r['seishitsu'], 'designated_quantity' => $r['qty'], 'unit' => $r['unit']), array_values(kk_table())));
    } else { $out(400, array('ok' => false, 'error' => '知らない cmd です: ' . $cmd)); return; }
    $out(200, array('ok' => true, 'result' => $res));
}

/* ================= デモの見本 ================= */
function kk_demo_seed(PDO $db): void
{
    $f = KK_HOME . '/demo_seed/seed.php';
    if (is_file($f)) { require $f; kk_demo_seed_run($db); }
}
