<?php
require_once DIR_ROOT . '/php/functions/functions.php';
require_once DIR_ROOT . '/php/functions/database.php';

/**
 * アカウントにログインできているか確認する
 * トークンは発行から ACCESS_TOKEN_TTL（180日）で失効する。
 * 新規トークンは sha256 ハッシュ、旧トークンは bcrypt ハッシュで保存されている。
 *
 * @return bool トークンが有効ならtrue
 */
function authAccount($secretId, $token)
{
  if (!$secretId || !$token) {
    return false;
  }
  $tokens = SQLfindAll('user_accesstoken_list', 'secretId', $secretId);
  $now = time();
  foreach ($tokens as $ac) {
    if ((int) $ac['createdAt'] < $now - ACCESS_TOKEN_TTL) {
      // 期限切れは掃除する
      SQLdelete('user_accesstoken_list', 'tokenId', $ac['tokenId']);
      continue;
    }
    $stored = (string) $ac['token'];
    if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2')) {
      if (password_verify($token, $stored)) {
        return true;
      }
    } elseif (hash_equals($stored, hash('sha256', $token))) {
      return true;
    }
  }
  return false;
}

/** 指定トークンだけを失効させる（ログアウト用） */
function revokeAccessToken($secretId, $token)
{
  $tokens = SQLfindAll('user_accesstoken_list', 'secretId', $secretId);
  foreach ($tokens as $ac) {
    $stored = (string) $ac['token'];
    $match = (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$argon2'))
      ? password_verify($token, $stored)
      : hash_equals($stored, hash('sha256', $token));
    if ($match) {
      SQLdelete('user_accesstoken_list', 'tokenId', $ac['tokenId']);
      return true;
    }
  }
  return false;
}
