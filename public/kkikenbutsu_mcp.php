<?php
/**
 * Kurage 危険物 指定数量台帳 — MCP サーバー（手元の PC に置くブリッジ・1ファイル・依存ライブラリなし）。
 *
 * サーバーに置いた kkikenbutsu.php の AI の窓口（?api=mcp）を、HTTPS 越しに Claude Code / Claude Desktop / Codex などの AI につなぐ。
 * AI は読むだけ：保管場所の一覧と指定数量の倍数・区分の目安、場所ごとの品物の内訳、品物の検索、入出庫の記録、指定数量の表。
 * 品物の登録・在庫の変更・場所の変更はできない（決めるのは人）。
 *
 * サーバー側の準備: kkikenbutsu_config.php に合言葉を入れる（未定義・空なら窓口は閉じている）
 *   define('KK_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
 *
 * 手元の PC での登録（Claude Code）:
 *   claude mcp add kkikenbutsu \
 *     -e KKIKENBUTSU_URL=https://example.co.jp/kikenbutsu/kkikenbutsu.php \
 *     -e KKIKENBUTSU_TOKEN=（サーバーに入れた合言葉） \
 *     -- php /path/to/kkikenbutsu_mcp.php
 *
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 * MIT License / (c) 株式会社エクスブリッジ
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$URL = getenv('KKIKENBUTSU_URL') ?: '';
$TOKEN = getenv('KKIKENBUTSU_TOKEN') ?: '';
$AGENT = getenv('KKIKENBUTSU_AGENT') ?: 'AI';

if ($URL === '' || $TOKEN === '') {
    fwrite(STDERR, "KKIKENBUTSU_URL と KKIKENBUTSU_TOKEN を環境変数で渡してください。\n例: claude mcp add kkikenbutsu -e KKIKENBUTSU_URL=https://example.co.jp/kikenbutsu/kkikenbutsu.php -e KKIKENBUTSU_TOKEN=xxxx -- php " . __FILE__ . "\n");
    exit(1);
}
if (stripos($URL, 'https://') !== 0 && stripos($URL, 'http://127.0.0.1') !== 0 && stripos($URL, 'http://localhost') !== 0) {
    fwrite(STDERR, "KKIKENBUTSU_URL は https:// で指定してください（合言葉が平文で流れるため）。\n");
    exit(1);
}

function kk_api(string $cmd, array $args): array
{
    $ch = curl_init($GLOBALS['URL'] . (strpos($GLOBALS['URL'], '?') === false ? '?' : '&') . 'api=mcp');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode(['cmd' => $cmd, 'args' => $args, 'agent' => $GLOBALS['AGENT']], JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-KKIKENBUTSU-Token: ' . $GLOBALS['TOKEN']],
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
    ]);
    $body = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($body === false) { return [false, 'サーバーにつながりません: ' . $err]; }
    $j = json_decode((string)$body, true);
    if (!is_array($j)) { return [false, 'API の応答が JSON ではありません（HTTP ' . $code . '）。KKIKENBUTSU_URL が kkikenbutsu.php を指しているか確かめてください。']; }
    if (empty($j['ok'])) { return [false, (string)($j['error'] ?? 'エラー（HTTP ' . $code . '）')]; }
    return [true, json_encode($j['result'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
}

$S = fn(array $props, array $req = []) => ['type' => 'object', 'properties' => $props ?: new stdClass(), 'required' => $req];
$str = fn(string $d) => ['type' => 'string', 'description' => $d];
$TOOLS = [
    ['name' => 'kk_places', 'description' => '保管場所の一覧。場所ごとの指定数量の倍数・許可や届出の区分・区分の目安・判定（over＝記録した区分を超えた、near＝超えそう、ok）。超えた・超えそうな場所が先。', 'inputSchema' => $S([])],
    ['name' => 'kk_place', 'description' => '保管場所1件の中身：倍数と判定、品物ごとの類・品名・区分・指定数量・引火点・在庫・倍数・注意。id で指定（kk_places で調べる）。', 'inputSchema' => $S(['id' => ['type' => 'integer', 'description' => '保管場所の ID']], ['id'])],
    ['name' => 'kk_items', 'description' => '品物を探す（製品名・メーカー・品名・CAS 番号の一部）。needs_check を true にすると、引火点が分からない・区分が未定など確かめが要る品だけ。', 'inputSchema' => $S(['q' => $str('探す言葉（例: トルエン、第一石油類、108-88-3）。省くと全部'), 'needs_check' => ['type' => 'boolean', 'description' => '確かめが要る品だけにする']])],
    ['name' => 'kk_moves', 'description' => '入出庫の記録（新しい順）。記録のあとの在庫と、その時点の場所の倍数つき。place_id・item_id で絞れる。', 'inputSchema' => $S(['place_id' => ['type' => 'integer'], 'item_id' => ['type' => 'integer'], 'limit' => ['type' => 'integer', 'description' => '件数（200まで。既定50）']])],
    ['name' => 'kk_table', 'description' => '指定数量の表（危険物の規制に関する政令 別表第三）と出どころ。', 'inputSchema' => $S([])],
];
$MAP = ['kk_places' => 'places', 'kk_place' => 'place', 'kk_items' => 'items', 'kk_moves' => 'moves', 'kk_table' => 'table'];

function reply($id, array $result): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }
function reply_err($id, int $code, string $msg): void { fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $msg]], JSON_UNESCAPED_UNICODE) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { reply_err(null, -32700, 'Parse error'); continue; }
    $id = $m['id'] ?? null;
    $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }   // 通知（notifications/initialized など）には返事をしない
    switch ($method) {
        case 'initialize':
            reply($id, ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'kkikenbutsu', 'version' => '1.0.0'],
                'instructions' => 'Kurage 危険物 指定数量台帳（消防法の危険物の在庫を保管場所ごとに記録し、指定数量の倍数を出す台帳）を読むだけの窓口です。区分を超えそうな保管場所を探す、引火点が分からない品を洗い出す、届出の資料の下書きを手伝う、といった使い方をします。区分（指定数量以上・少量危険物・5分の1未満）は倍数から出した目安で、少量危険物の範囲や届出の要否は市町村の火災予防条例で違うので、断定せず所轄の消防への確認を勧めてください。品物の登録・在庫の変更はできません。']);
            break;
        case 'ping': reply($id, []); break;
        case 'tools/list': reply($id, ['tools' => $TOOLS]); break;
        case 'tools/call':
            $name = (string)($m['params']['name'] ?? '');
            $args = (array)($m['params']['arguments'] ?? []);
            if (!isset($MAP[$name]) || (false)) {
                reply($id, ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]); break;
            }
            [$ok, $text] = kk_api($MAP[$name], $args);
            reply($id, ['content' => [['type' => 'text', 'text' => $text]], 'isError' => !$ok]);
            break;
        default: reply_err($id, -32601, 'Method not found: ' . $method);
    }
}
