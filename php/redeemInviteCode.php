<?php
require_once '../env.php';
require_once './settings.php';
require_once DIR_ROOT . '/php/myAutoLoad.php';
require_once DIR_ROOT . '/php/functions/authAPIforUse.php';
require_once DIR_ROOT . '/php/functions/authAccountforUse.php';
require_once DIR_ROOT . '/php/functions/coin.php';

// 招待コードを使う（総当たり対策にアカウント・IP単位でレート制限）
enforceRateLimit('coin:invite:' . $secretId, 10, 60 * 60);
enforceRateLimit('coin:invite:ip:' . clientIp(), 30, 60 * 60);
$code = $_SERVER['HTTP_INVITECODE'] ?? ($_POST['inviteCode'] ?? '');
try {
  echo json_encode(['status' => 'ok'] + coinRedeemInvite($secretId, $code));
} catch (RuntimeException $e) {
  echo json_encode(['status' => 'ng', 'reason' => $e->getMessage(), 'errCode' => 4001]);
}
