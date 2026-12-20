<?php
/** デモ（https://proto.exbridge.jp/kkikenbutsu/）の設定。訪問者ごとに別の見本データを作り、2日で消す。AI の合言葉は配置のときに足す。 */
define('KK_ORG_NAME', 'くらげ塗装工業（デモ・架空）');
define('KK_DEMO', true);
define('KK_MAX_MB', 5);
// デモの AI は gemma4（当社サーバーの共通の中継 :18343 経由）。デモで DeepSeek は使わない。
define('KK_AI_URL', 'http://exbridge.ddns.net:18343/v1/chat/completions');
define('KK_AI_MODEL', 'gemma4:12b-it-qat');
