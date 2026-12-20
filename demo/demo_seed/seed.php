<?php
/**
 * デモの見本（訪問者ごとの置き場を作るときに1回だけ入れる）。
 * 架空の事業所「くらげ塗装工業 本社工場」。製品名・メーカーは一般名と「見本」で、実在の会社・商品ではない。
 * 引火点などの値は見本の値。実際の品物は SDS で確かめる。
 */
function kk_demo_seed_run(PDO $db): void
{
    $t = fn(int $days, string $hm = '09:00') => date('Y-m-d H:i:s', strtotime('-' . $days . ' days ' . $hm));
    $db->prepare('INSERT INTO sites (name, address, note, created_at) VALUES (?,?,?,?)')->execute(array('くらげ塗装工業 本社工場（架空）', '○○県○○市くらげ町1-2-3', '所轄：○○消防署 予防課（見本）／防火管理者：総務課（見本）', kk_now()));
    $site = (int)$db->lastInsertId();
    $place = function (string $name, string $kind, string $permit, string $no = '', ?float $pr = null, string $note = '') use ($db, $site): int {
        $db->prepare('INSERT INTO places (site_id, name, kind, permit, permit_no, permit_ratio, note, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)')->execute(array($site, $name, $kind, $permit, $no, $pr, $note, kk_now(), kk_now()));
        return (int)$db->lastInsertId();
    };
    $item = function (int $pl, string $name, string $kubun, ?float $flash, string $container, ?float $per, string $unit, float $q0, int $day, array $more = array()) use ($db): int {
        $row = kk_table()[$kubun] ?? null;
        $db->prepare('INSERT INTO items (place_id, name, maker, rui, hinmei, kubun, flash, boil, sg, container, per_qty, unit, stock, cas, note, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,?,?,?,?)')
           ->execute(array($pl, $name, $more['maker'] ?? '見本化学（架空）', $row['rui'] ?? ($more['rui'] ?? null), $more['hinmei'] ?? ($row['hinmei'] ?? ''), $row ? $kubun : '', $flash, $more['boil'] ?? null, $more['sg'] ?? null, $container, $per, $unit, $more['cas'] ?? '', $more['note'] ?? '', kk_now(), kk_now()));
        $id = (int)$db->lastInsertId();
        kk_move($id, 'init', $q0, '登録したときの在庫', date('Y-m-d H:i:s', strtotime('-' . $day . ' days 08:30')));
        return $id;
    };

    // 1. 危険物倉庫（屋内貯蔵所・許可 10倍）
    $p1 = $place('危険物倉庫', '屋内貯蔵所', 'seizo', '第12号（見本）', 10, '床面積 60㎡（見本）');
    $a = $item($p1, 'トルエン', '4-1n', 4, '18L 缶', 18, 'L', 18 * 16, 30, array('cas' => '108-88-3'));
    $b = $item($p1, '酢酸エチル', '4-1n', -4, '16L 缶', 16, 'L', 16 * 10, 30, array('cas' => '141-78-6'));
    $c = $item($p1, 'イソプロピルアルコール', '4-alc', 12, '18L 缶', 18, 'L', 18 * 20, 30, array('cas' => '67-63-0'));
    $d = $item($p1, 'キシレン', '4-2n', 27, '18L 缶', 18, 'L', 18 * 30, 30, array('cas' => '1330-20-7'));
    $e = $item($p1, '灯油', '4-2n', 40, '200L ドラム', 200, 'L', 200 * 4, 30);
    $item($p1, 'マシン油（見本）', '4-4', 220, '200L ドラム', 200, 'L', 200 * 5, 30);
    kk_move($a, 'in', 18 * 8, '納品（18L×8缶）', $t(21)); kk_move($a, 'use', 18 * 4, '塗装場へ払い出し', $t(14)); kk_move($c, 'use', 18 * 6, '洗浄に使用', $t(9));
    kk_move($d, 'in', 18 * 10, '納品', $t(6)); kk_move($e, 'use', 200, '暖房用に払い出し', $t(3));

    // 2. 塗装場（少量危険物の届出）… 超えそう
    $p2 = $place('塗装場', '作業場', 'shoryo', '第45号（見本）', null, '換気設備あり。作業が終わったら缶を危険物倉庫に戻す（見本）');
    $f = $item($p2, 'ラッカーシンナー（見本）', '4-1n', -9, '16L 缶', 16, 'L', 16 * 4, 25);
    $g = $item($p2, 'アセトン', '4-1w', -20, '18L 缶', 18, 'L', 18 * 2, 25, array('cas' => '67-64-1', 'boil' => 56));
    $h = $item($p2, 'エポキシ樹脂塗料（見本）', '4-2n', 30, '16kg 缶', 16, 'kg', 16 * 6, 25, array('sg' => 1.3, 'note' => '缶の表示が kg なので、比重で L に直して数える'));
    kk_move($f, 'in', 16 * 2, '納品', $t(18)); kk_move($h, 'in', 16 * 4, '納品', $t(12)); kk_move($f, 'in', 16 * 2, '納品', $t(5)); kk_move($f, 'use', 16 * 1, '塗装ラインで使用', $t(2)); kk_move($f, 'in', 16 * 1, '納品', $t(1));

    // 3. 第2倉庫（5分の1未満のつもり）… 超えた
    $p3 = $place('第2倉庫', '倉庫', 'miman', '', null, '少量危険物の届出はしていない（見本）');
    $i = $item($p3, '灯油（ポリ缶）', '4-2n', 40, '18L ポリ缶', 18, 'L', 18 * 6, 20);
    $item($p3, '作動油（見本）', '4-4', 230, '20L 缶', 20, 'L', 20 * 10, 20);
    $item($p3, 'エチレングリコール', '4-3w', 111, '18L 缶', 18, 'L', 18 * 4, 20, array('cas' => '107-21-1'));
    kk_move($i, 'in', 18 * 4, '冬の暖房用に納品', $t(4));

    // 4. 品質管理室（実験室・5分の1未満）
    $p4 = $place('品質管理室', '実験室', 'miman');
    $item($p4, 'ヘキサン', '4-1n', -22, '3L 瓶', 3, 'L', 6, 15, array('cas' => '110-54-3', 'boil' => 69));
    $item($p4, 'メタノール', '4-alc', 11, '3L 瓶', 3, 'L', 6, 15, array('cas' => '67-56-1'));
    $item($p4, '硫黄（粉末）', '2-io', null, '1kg 袋', 1, 'kg', 2, 15, array('cas' => '7704-34-9'));
    $item($p4, '防錆剤（見本・SDS 取り寄せ中）', '', null, '420mL スプレー缶', 0.42, 'L', 0.42 * 12, 10, array('rui' => 4, 'hinmei' => '', 'note' => 'SDS が手元に無い。引火点が分からないので区分が未定（見本）'));
}
