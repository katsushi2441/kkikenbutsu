<?php
/**
 * 計算の試験（画面を使わない）: 倍数・単位の換算・区分の目安・第4類の品名の目安・入出庫・SDS の読み取りを、手計算の答えと突き合わせる。
 *   php tests/calc_cli.php
 * データは outputs/test_calc/ に作って、終わったら消す。
 */
declare(strict_types=1);
$dir = dirname(__DIR__) . '/outputs/test_calc';
if (is_dir($dir)) exec('rm -rf ' . escapeshellarg($dir));
define('KK_DATA_DIR', $dir);
require dirname(__DIR__) . '/public/kkikenbutsu.php';

$ok = 0; $ng = 0;
function eq(string $what, $got, $want): void
{
    global $ok, $ng;
    $same = is_float($want) || is_float($got) ? ($got !== null && abs((float)$got - (float)$want) < 1e-9) : $got === $want;
    if ($same) { $ok++; echo "  OK  $what\n"; } else { $ng++; echo "  NG  $what: " . var_export($got, true) . '（答え ' . var_export($want, true) . "）\n"; }
}
function it(array $a): array { return $a + array('id' => 0, 'name' => 'x', 'maker' => '', 'rui' => null, 'hinmei' => '', 'kubun' => '', 'flash' => null, 'boil' => null, 'sg' => null, 'container' => '', 'per_qty' => null, 'unit' => 'L', 'stock' => 0, 'cas' => ''); }

echo "1. 倍数（消防法第10条第2項：数量 ÷ 指定数量 の和）\n";
$c = kk_calc_items(array(it(array('kubun' => '4-1n', 'stock' => 100)), it(array('kubun' => '4-2n', 'stock' => 500))));
eq('ガソリン100L（第一石油類 非水溶性 200L）＋灯油500L（第二石油類 非水溶性 1,000L）＝0.5＋0.5＝1.0', $c['ratio'], 1.0);
eq('　→ 区分の目安は「指定数量以上」', kk_band($c['ratio'])['k'], 'over1');
$c = kk_calc_items(array(it(array('kubun' => '4-1w', 'stock' => 180)), it(array('kubun' => '4-1n', 'stock' => 80)), it(array('kubun' => '4-alc', 'stock' => 100))));
eq('アセトン180L÷400＋トルエン80L÷200＋IPA100L÷400＝0.45＋0.4＋0.25＝1.1', $c['ratio'], 1.1);
$c = kk_calc_items(array(it(array('kubun' => '4-3w', 'stock' => 400)), it(array('kubun' => '4-4', 'stock' => 600)), it(array('kubun' => '4-dosyoku', 'stock' => 1000)), it(array('kubun' => '4-tokushu', 'stock' => 5))));
eq('エチレングリコール400L÷4,000＋ギヤー油600L÷6,000＋なたね油1,000L÷10,000＋ジエチルエーテル5L÷50＝0.1×4＝0.4', $c['ratio'], 0.4);
$c = kk_calc_items(array(it(array('kubun' => '2-io', 'unit' => 'kg', 'stock' => 30)), it(array('kubun' => '1-1', 'unit' => 'kg', 'stock' => 5)), it(array('kubun' => '3-K', 'unit' => 'kg', 'stock' => 1)), it(array('kubun' => '5-2', 'unit' => 'kg', 'stock' => 20))));
eq('硫黄30kg÷100＋第一種酸化性固体5kg÷50＋カリウム1kg÷10＋第二種自己反応性物質20kg÷100＝0.3＋0.1＋0.1＋0.2＝0.7', $c['ratio'], 0.7);

echo "2. 単位の換算（比重）\n";
$c = kk_calc_items(array(it(array('kubun' => '4-1n', 'unit' => 'kg', 'sg' => 0.87, 'stock' => 87))));
eq('トルエン87kg・比重0.87 → 100L → 100÷200＝0.5', $c['ratio'], 0.5);
$c = kk_calc_items(array(it(array('kubun' => '6', 'unit' => 'L', 'sg' => 1.2, 'stock' => 100))));
eq('過酸化水素水100L・比重1.2 → 120kg → 120÷300＝0.4', $c['ratio'], 0.4);
$c = kk_calc_items(array(it(array('kubun' => '4-1n', 'unit' => 'kg', 'stock' => 50)), it(array('kubun' => '', 'stock' => 20)), it(array('kubun' => '4-2n', 'stock' => 100))));
eq('比重の無い kg の第4類は倍数に入れない（換算できない品 1件）', count($c['unconv']), 1);
eq('区分が未定の品は倍数に入れない（1件）', count($c['nokubun']), 1);
eq('　→ 残りの灯油100L÷1,000＝0.1だけ', $c['ratio'], 0.1);

echo "3. 区分の目安と、記録した許可・届出の区分との比べ\n";
eq('ちょうど0.2倍（第一石油類 40L）は少量危険物', kk_band(kk_calc_items(array(it(array('kubun' => '4-1n', 'stock' => 40))))['ratio'])['k'], 'small');
eq('39.9L（0.1995倍）は5分の1未満', kk_band(kk_calc_items(array(it(array('kubun' => '4-1n', 'stock' => 39.9))))['ratio'])['k'], 'under');
eq('0.1995倍の表示は 0.199（四捨五入で 0.200 と見せない）', kk_r(0.1995), '0.199');
eq('1.0倍の表示は 1.000', kk_r(1.0), '1.000');
eq('0.3倍を3つ足した 0.9 の表示は 0.900（浮動小数の誤差で 0.899 にしない）', kk_r(kk_calc_items(array(it(array('kubun' => '2-io', 'unit' => 'kg', 'stock' => 30)), it(array('kubun' => '2-io', 'unit' => 'kg', 'stock' => 30)), it(array('kubun' => '2-io', 'unit' => 'kg', 'stock' => 30))))['ratio']), '0.900');
$pl = fn($permit, $pr = null) => array('permit' => $permit, 'permit_ratio' => $pr);
eq('少量危険物の届出の場所で1.0倍 → 区分を超えた', kk_judge($pl('shoryo'), 1.0)['level'], 'over');
eq('少量危険物の届出の場所で0.85倍 → 超えそう（上限1倍の8割以上）', kk_judge($pl('shoryo'), 0.85)['level'], 'near');
eq('少量危険物の届出の場所で0.5倍 → 範囲内', kk_judge($pl('shoryo'), 0.5)['level'], 'ok');
eq('5分の1未満の場所で0.2倍 → 区分を超えた', kk_judge($pl('miman'), 0.2)['level'], 'over');
eq('5分の1未満の場所で0.17倍 → 超えそう（0.16以上）', kk_judge($pl('miman'), 0.17)['level'], 'near');
eq('製造所等（許可10倍）で10倍ちょうど → 超えていない（超えそう）', kk_judge($pl('seizo', 10), 10.0)['level'], 'near');
eq('製造所等（許可10倍）で10.5倍 → 区分を超えた', kk_judge($pl('seizo', 10), 10.5)['level'], 'over');
eq('製造所等（倍数の記録なし）で30倍 → 上限を見ない', kk_judge($pl('seizo'), 30.0)['level'], 'ok');
eq('区分が未確認の場所で1.2倍 → 区分を超えた（許可の記録なし）', kk_judge($pl('mi'), 1.2)['level'], 'over');

echo "4. 第4類の品名の目安（消防法 別表第一 備考）\n";
eq('引火点−45℃・沸点35℃ → 特殊引火物', kk_guess_class4(-45, 35)[0], '特殊引火物');
eq('引火点−20℃・沸点の記録なし → 第一石油類（沸点40℃以下なら特殊引火物と添える）', kk_guess_class4(-20)[0], '第一石油類');
eq('発火点90℃ → 特殊引火物', kk_guess_class4(30, null, 90)[0], '特殊引火物');
eq('引火点20.9℃ → 第一石油類', kk_guess_class4(20.9)[0], '第一石油類');
eq('引火点21℃ → 第二石油類', kk_guess_class4(21)[0], '第二石油類');
eq('引火点70℃ → 第三石油類', kk_guess_class4(70)[0], '第三石油類');
eq('引火点200℃ → 第四石油類', kk_guess_class4(200)[0], '第四石油類');
eq('引火点250℃ → 石油類に当たらない', kk_guess_class4(250)[0], '');
eq('品名「第二石油類」で引火点4℃ → 食い違いの注意が出る', (bool)array_filter(kk_item_warn(it(array('rui' => 4, 'hinmei' => '第二石油類', 'kubun' => '4-2n', 'flash' => 4))), fn($w) => str_contains($w, '第一石油類')), true);
eq('第4類で引火点が無い → 「引火点が分かりません」', in_array('引火点が分かりません', kk_item_warn(it(array('rui' => 4, 'hinmei' => '第一石油類', 'kubun' => '4-1n'))), true), true);
eq('アルコール類は引火点が無くても注意を出さない', kk_item_warn(it(array('rui' => 4, 'hinmei' => 'アルコール類', 'kubun' => '4-alc'))), array());

echo "5. 入出庫（在庫と、そのときの倍数が残る）\n";
$db = kk_db();
$db->exec("INSERT INTO sites (name, created_at) VALUES ('試験の工場', '2026-12-01 00:00:00')");
$db->exec("INSERT INTO places (site_id, name, permit, created_at, updated_at) VALUES (1, '塗装場', 'shoryo', '2026-12-01', '2026-12-01')");
$db->exec("INSERT INTO items (place_id, name, rui, hinmei, kubun, flash, unit, per_qty, stock, created_at, updated_at) VALUES (1, 'トルエン', 4, '第一石油類', '4-1n', 4, 'L', 18, 0, '2026-12-01', '2026-12-01')");
$db->exec("INSERT INTO items (place_id, name, rui, hinmei, kubun, flash, unit, stock, created_at, updated_at) VALUES (1, '灯油', 4, '第二石油類', '4-2n', 40, 'L', 0, '2026-12-01', '2026-12-01')");
kk_move(1, 'init', 36, '', '2026-12-01 09:00:00');
kk_move(2, 'init', 200, '', '2026-12-01 09:00:00');
eq('トルエン36L÷200＋灯油200L÷1,000＝0.18＋0.2＝0.38', kk_place_calc(1)['ratio'], 0.38);
kk_move(1, 'in', 18 * 5, '18L缶を5缶', '2026-12-02 10:00:00');
eq('トルエンを18L×5缶入れる → 126L', (float)kk_item(1)['stock'], 126.0);
eq('　→ 場所の倍数 126÷200＋0.2＝0.83', kk_place_calc(1)['ratio'], 0.83);
eq('　→ 記録に倍数 0.83 が残る', (float)kk_one('SELECT ratio_after FROM moves ORDER BY id DESC LIMIT 1')['ratio_after'], 0.83);
eq('　→ 少量危険物の場所なので「超えそう」', kk_judge(kk_place(1), kk_place_calc(1)['ratio'])['level'], 'near');
kk_move(1, 'use', 26, '', '2026-12-03 10:00:00');
kk_move(2, 'waste', 50, '', '2026-12-03 11:00:00');
eq('トルエンを26L使い、灯油を50L捨てる → 100÷200＋150÷1,000＝0.65', kk_place_calc(1)['ratio'], 0.65);
$e = ''; try { kk_move(2, 'use', 151); } catch (Throwable $x) { $e = $x->getMessage(); }
eq('在庫より多くは減らせない', str_contains($e, 'より多くは減らせません'), true);
kk_move(1, 'count', 90, '数え直し', '2026-12-04 10:00:00');
eq('棚卸しで90Lに合わせる → 差 −10 が記録に残る', (float)kk_one('SELECT qty FROM moves ORDER BY id DESC LIMIT 1')['qty'], -10.0);
eq('記録の数（登録2・入れる1・使う1・捨てる1・棚卸し1）＝6', (int)$db->query('SELECT COUNT(*) FROM moves')->fetchColumn(), 6);
eq('倍数の推移（場所1）＝0.18 → 0.38 → 0.83 → 0.70 → 0.65 → 0.60', array_map(fn($r) => round((float)$r['ratio_after'], 6), kk_all('SELECT ratio_after FROM moves WHERE place_id = 1 ORDER BY at, id')), array(0.18, 0.38, 0.83, 0.7, 0.65, 0.6));

echo "6. SDS の文から読み取る（AI なし）\n";
$r = kk_sds_rules("9. 物理的及び化学的性質\n引火点：4℃（密閉式）\n沸点：110.6℃\n15. 適用法令\n消防法：第4類引火性液体、第一石油類非水溶性液体（危険等級Ⅱ）");
eq('第4類・第一石油類・非水溶性 → 4-1n', $r['kubun'], '4-1n'); eq('引火点 4℃', $r['flash'], 4.0); eq('沸点 110.6℃', $r['boil'], 110.6);
$r = kk_sds_rules("引火点　１２ °C\n消防法　危険物第４類 アルコール類 危険等級Ⅱ");
eq('全角の「第４類 アルコール類」・「１２ °C」 → 4-alc・12℃', array($r['kubun'], $r['flash']), array('4-alc', 12.0));
$r = kk_sds_rules("引火点: 39 °C\n消防法: 第四類 第2石油類 水溶性液体");
eq('「第四類 第2石油類 水溶性液体」 → 4-2w', $r['kubun'], '4-2w');
$r = kk_sds_rules("消防法　第5類自己反応性物質　有機過酸化物　第一種自己反応性物質");
eq('「第5類 有機過酸化物 第一種自己反応性物質」 → 5-1・品名 有機過酸化物', array($r['kubun'], $r['hinmei']), array('5-1', '有機過酸化物'));
$r = kk_sds_rules("Flash point: -18 °C (closed cup)\n消防法：第4類引火性液体");
eq('品名の記載が無い第4類 → 引火点−18℃から第一石油類の目安（区分は水溶性が分からないので未定）', array($r['hinmei'], $r['kubun']), array('第一石油類', ''));
$r = kk_sds_rules("消防法：非危険物");
eq('「消防法：非危険物」 → 類なし・注意を出す', array($r['rui'], (bool)array_filter($r['notes'], fn($n) => str_contains($n, '非該当'))), array(null, true));

exec('rm -rf ' . escapeshellarg($dir));
echo "\n結果: OK $ok / NG $ng\n";
exit($ng ? 1 : 0);
