# 置き方

## 必要なもの

- PHP 8.1 以上（PDO SQLite・mbstring。AI を使うときは curl）
- Apache なら `.htaccess` がそのまま効く。ほかのサーバーでは `kkikenbutsu_data/` と `kkikenbutsu_config.php` を外から読めないようにする
- データベースサーバーは不要（SQLite のファイル1つ）

社内のサーバーでも、PHP が動くレンタルサーバーでも動く。

## 手順

1. `public/` の中身をサーバーの好きな場所（例 `/kikenbutsu/`）に置く
   - `kkikenbutsu.php`・`kkikenbutsu_table.php`・`kkikenbutsu-mascot.png`・`.htaccess`
2. `kkikenbutsu_config.php.example` を `kkikenbutsu_config.php` に名前を変えて同じ場所に置き、次を書く
   - `KK_ORG_NAME`：画面と印刷に出す会社の名前
   - `KK_PASS`：入る合言葉（長いものに）
   - `KK_SMALL_RATIO`：少量危険物の下限の倍数（初めは 0.2＝指定数量の5分の1）。所轄の市町村の火災予防条例に合わせる
3. ブラウザで `kkikenbutsu.php` を開き、合言葉で入る
4. 「＋ 事業所」→「＋ 保管場所」（許可・届出の区分を選ぶ）→ 保管場所の画面で「＋ 品物を足す」

## 使い方の流れ

- 品物の登録：SDS の本文を貼って「SDS の文から読み取る」（AI なし）か「AI に下書きさせる」を押すと、類・品名・性質・引火点が入る。SDS と照らして確かめてから保存する
- 在庫は品物の画面の「入出庫を記録する」で動かす（入れる・使う・捨てる・棚卸し）。そのときの在庫と、場所の倍数が記録に残る
- 品物の区分・単位・場所を直すと、そのときの倍数も記録に残る
- 「引火点が分からない品」に、引火点が無い・区分が未定・単位の換算ができない・引火点と品名が合わない品が出る
- 「印刷」「CSV」で、場所ごとの危険物の一覧と倍数を出す（届出の資料の下書き）

## データの置き場と控え

- `kkikenbutsu_data/kkikenbutsu.sqlite`：事業所・保管場所・品物・入出庫の記録
- `kkikenbutsu_data/sds/<品物の番号>.pdf`：SDS

控えは `kkikenbutsu_data/` をまるごと写す。

## heteml などのレンタルサーバー

PHP のバージョンを `.htaccess` で選ぶサーバーでは、`.htaccess` の先頭の行のコメントを外して、そのサーバーの書式で PHP 8 を指定する。
