<?php
require_once '../env.php';
require_once './settings.php';
require_once DIR_ROOT . '/php/myAutoLoad.php';
require_once DIR_ROOT . '/php/functions/authAPIforUse.php';
require_once DIR_ROOT . '/php/functions/authAccountforUse.php';
require_once DIR_ROOT . '/php/functions/coin.php';

// ログインボーナス（日本時間・毎日初回500コイン。二重付与はDB側で防止）
enforceRateLimit('coin:loginbonus:' . $secretId, 30, 60 * 60);
echo json_encode(['status' => 'ok'] + coinClaimLoginBonus($secretId));
