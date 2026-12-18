<?php
require_once '../env.php';
require_once './settings.php';
require_once DIR_ROOT . '/php/myAutoLoad.php';
require_once DIR_ROOT . '/php/functions/authAPIforUse.php';
require_once DIR_ROOT . '/php/functions/authAccountforUse.php';
require_once DIR_ROOT . '/php/functions/coin.php';

// コイン残高・招待情報・履歴（表示用。増減はしない）
echo json_encode([
  'status' => 'ok',
  'balance' => coinBalance($secretId),
  'loginBonus' => COIN_LOGIN_BONUS,
  'invite' => coinInviteInfo($secretId),
  'history' => coinHistory($secretId),
]);
