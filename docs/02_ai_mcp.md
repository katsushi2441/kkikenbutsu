# AI のつなぎ方

AI には2つの使い方がある。どちらも設定しなければ動かない（閉じている）。AI が無くても、台帳・倍数の計算・入出庫・印刷・CSV・SDS の文からの読み取りはすべて動く。

## 1. SDS からの下書き（品物の画面のボタン）

品物を足す・直す画面で SDS の本文を貼り、「AI に下書きさせる」を押すと、消防法の類・品名・性質（指定数量の区分）・引火点・沸点・製品名・メーカー・CAS 番号を読み取って入力欄に入れる。
入力欄に入るだけで、「保存」を押すまで保存されない。AI が空にした欄は、決まった書き方（「消防法：第4類引火性液体、第一石油類非水溶性液体」など）から読めた値で埋める。

`kkikenbutsu_config.php` に、OpenAI 互換の chat/completions の URL・鍵・モデルを書く。

```php
// 社内の Ollama（SDS を社外に出さない）
define('KK_AI_URL', 'http://192.168.0.10:11434/v1/chat/completions');
define('KK_AI_KEY', '');
define('KK_AI_MODEL', 'gemma3:12b');
```

AI に送るのは、貼った SDS の本文（先頭 12,000 字まで）と指定数量の表の記号だけ。台帳のほかのデータは送らない。

AI への指示（`kk_ai_sds()`）の決まり:
- SDS に書いてあることだけを使う。書いていない値は空にする
- 区分は指定数量の表（政令 別表第三）の記号から選ぶ。表に無い値は捨てる
- 根拠にした SDS の文を3つまで写す（画面に出す）

## 2. Claude などから読む（MCP）

Claude Code・Claude Desktop などの AI から、保管場所ごとの倍数と区分の目安、品物の内訳、入出庫の記録を読める。読むだけで、品物の登録・在庫の変更はできない。

サーバー側: `kkikenbutsu_config.php` に合言葉を書く。

```php
define('KK_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
```

手元の PC: `kkikenbutsu_mcp.php` を置いて登録する（PHP 8 と curl が要る）。

```
claude mcp add kkikenbutsu \
  -e KKIKENBUTSU_URL=https://example.co.jp/kikenbutsu/kkikenbutsu.php \
  -e KKIKENBUTSU_TOKEN=（サーバーに入れた合言葉） \
  -- php /path/to/kkikenbutsu_mcp.php
```

道具:

| 名前 | 中身 |
|---|---|
| `kk_places` | 保管場所の一覧（倍数・区分・判定。超えた・超えそうな場所が先） |
| `kk_place` | 保管場所1件の品物の内訳（区分・指定数量・引火点・在庫・倍数・注意） |
| `kk_items` | 品物を探す（`needs_check` で確かめが要る品だけ） |
| `kk_moves` | 入出庫の記録（そのあとの在庫と場所の倍数つき） |
| `kk_table` | 指定数量の表と出どころ |

合言葉の間違いが10分に10回を超えた接続元は、しばらく止める。URL は https で指定する。AI には、区分は目安で所轄の消防への確認が要ることを伝える指示を入れてある。
