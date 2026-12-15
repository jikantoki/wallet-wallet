<?php
require_once '../env.php'; //環境変数読み込み
require_once './settings.php'; //ルートディレクトリ読み込み
require_once DIR_ROOT . '/php/myAutoLoad.php'; //自動読み込み
require_once DIR_ROOT . '/php/functions/authAPIforUse.php'; //APIが有効かどうか自動判定
require_once DIR_ROOT . '/php/functions/authAccountforUse.php'; //ログイン状態が有効かどうか判定

// 認証済みの自分のトークンだけを失効させる
// （旧実装はハッシュ保存されたトークンを平文一致で消そうとしており、実際には消えていなかった）
$secretId = idToSecretId($_SERVER['HTTP_ID']);
$deleted = $secretId ? revokeAccessToken($secretId, $_SERVER['HTTP_TOKEN']) : false;

echo json_encode([
  'status' => $deleted ? 'ok' : 'ng',
  'reason' => $deleted ? 'Deleted!' : 'unknown token',
  'id' => $_SERVER['HTTP_ID']
]);
