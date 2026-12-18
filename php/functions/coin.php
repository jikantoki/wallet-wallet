<?php
/**
 * コイン・ログインボーナス・招待コード共通ライブラリ（2026-12-18 追加）
 *
 * 全リポジトリ共通のベース。金額は下の定数だけ変えれば各アプリに合わせられる。
 * - 残高は coin_wallet、増減は coin_ledger（冪等キー付き）が正。クライアント申告では増やせない
 * - ログボは日本時間の日付単位で1日1回（login_bonus_claims の主キーで二重付与防止）
 * - 招待コードは8文字・全アカウント発行。新規側は使用時に即時付与、
 *   招待側は「招待された側が使用日とは別の日にログボを受け取った」時点で付与する
 *   （アプリ固有の条件にしたい場合は coinPayInviterBonusIfEligible() を任意の場所から呼ぶ）
 * - 使えるのは1アカウント1回、自分のコード不可、登録から1ヶ月以内
 *
 * 必要なテーブルは database-migration-2026-12-18-coin.sql / database.sql 参照。
 * database.php の sqlAllowedTables() に coin_wallet / coin_ledger /
 * login_bonus_claims / invite_redemptions を追加すること。
 */

/** ログインボーナス（毎日初回） */
if (!defined('COIN_LOGIN_BONUS')) define('COIN_LOGIN_BONUS', 500);
/** 招待コード使用時、新規側への即時特典 */
if (!defined('COIN_INVITE_INVITEE_BONUS')) define('COIN_INVITE_INVITEE_BONUS', 1000);
/** 招待した側への特典（条件達成時） */
if (!defined('COIN_INVITE_INVITER_BONUS')) define('COIN_INVITE_INVITER_BONUS', 1000);
/** 招待コードの文字（紛らわしい 0/O・1/I/L を除く31文字） */
if (!defined('COIN_INVITE_ALPHABET')) define('COIN_INVITE_ALPHABET', 'ABCDEFGHJKMNPQRSTUVWXYZ23456789');
if (!defined('COIN_INVITE_CODE_LENGTH')) define('COIN_INVITE_CODE_LENGTH', 8);

/** 日本時間の今日（Y-m-d） */
function coinTodayJst($now = null)
{
  return gmdate('Y-m-d', ($now ?? time()) + 9 * 3600);
}

/** ウォレット行を確保して残高を返す */
function coinBalance($secretId)
{
  $pdo = SQLConnect();
  $pdo->prepare('insert ignore into coin_wallet (secretId, balance, updatedAt) values (?, 0, ?)')
    ->execute([$secretId, time()]);
  $stmt = $pdo->prepare('select balance from coin_wallet where secretId = ?');
  $stmt->execute([$secretId]);
  return (int) $stmt->fetchColumn();
}

/**
 * コインを増減する（サーバー側専用）。
 * $idempotencyKey を渡すと、同じキーでは二度と増減しない。
 * 残高不足で減らせない場合は例外。戻り値: ['balance'=>int, 'applied'=>bool]
 */
function coinApplyDelta($secretId, $delta, $reason, $idempotencyKey = null)
{
  $pdo = SQLConnect();
  $ownTx = !$pdo->inTransaction();
  if ($ownTx) $pdo->beginTransaction();
  try {
    $pdo->prepare('insert ignore into coin_wallet (secretId, balance, updatedAt) values (?, 0, ?)')
      ->execute([$secretId, time()]);
    if ($idempotencyKey !== null) {
      $stmt = $pdo->prepare('select balanceAfter from coin_ledger where idempotencyKey = ?');
      $stmt->execute([$idempotencyKey]);
      $done = $stmt->fetchColumn();
      if ($done !== false) {
        if ($ownTx) $pdo->commit();
        return ['balance' => coinBalance($secretId), 'applied' => false];
      }
    }
    $stmt = $pdo->prepare('select balance from coin_wallet where secretId = ? for update');
    $stmt->execute([$secretId]);
    $balance = (int) $stmt->fetchColumn() + (int) $delta;
    if ($balance < 0) throw new RuntimeException('insufficient coins');
    $pdo->prepare('update coin_wallet set balance = ?, updatedAt = ? where secretId = ?')
      ->execute([$balance, time(), $secretId]);
    $pdo->prepare(
      'insert into coin_ledger (secretId, delta, balanceAfter, reason, idempotencyKey, createdAt)
       values (?, ?, ?, ?, ?, ?)'
    )->execute([$secretId, (int) $delta, $balance, $reason, $idempotencyKey, time()]);
    if ($ownTx) $pdo->commit();
    return ['balance' => $balance, 'applied' => true];
  } catch (Throwable $e) {
    if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
    // 冪等キーの同時実行競合は「付与済み」として扱う
    if ($idempotencyKey !== null && $e instanceof PDOException && (string) $e->getCode() === '23000') {
      return ['balance' => coinBalance($secretId), 'applied' => false];
    }
    throw $e;
  }
}

/** 取引履歴（新しい順） */
function coinHistory($secretId, $limit = 50)
{
  $stmt = SQLConnect()->prepare(
    'select delta, balanceAfter, reason, createdAt from coin_ledger
     where secretId = ? order by id desc limit ' . max(1, min(200, (int) $limit))
  );
  $stmt->execute([$secretId]);
  return array_map(function ($r) {
    return [
      'delta' => (int) $r['delta'],
      'balanceAfter' => (int) $r['balanceAfter'],
      'reason' => $r['reason'],
      'createdAt' => (int) $r['createdAt'],
    ];
  }, $stmt->fetchAll());
}

/**
 * ログインボーナスを受け取る（日本時間で1日1回・500コイン）。
 * 戻り値: ['claimed'=>bool（今回付与したか）, 'bonus'=>int, 'balance'=>int, 'date'=>string]
 */
function coinClaimLoginBonus($secretId)
{
  $today = coinTodayJst();
  $pdo = SQLConnect();
  $stmt = $pdo->prepare(
    'insert ignore into login_bonus_claims (secretId, bonusDate, bonusCoins, claimedAt) values (?, ?, ?, ?)'
  );
  $stmt->execute([$secretId, $today, COIN_LOGIN_BONUS, time()]);
  $claimed = $stmt->rowCount() > 0;
  if ($claimed) {
    $res = coinApplyDelta($secretId, COIN_LOGIN_BONUS, 'login_bonus', 'login-bonus:' . $secretId . ':' . $today);
    // 招待された側が「使用日とは別の日」に来たら、招待した側の特典を払う
    coinPayInviterBonusIfEligible($secretId);
    return ['claimed' => true, 'bonus' => COIN_LOGIN_BONUS, 'balance' => $res['balance'], 'date' => $today];
  }
  return ['claimed' => false, 'bonus' => 0, 'balance' => coinBalance($secretId), 'date' => $today];
}

/** 自分の招待コード（無ければ発行。既存アカウントの後付けもここで拾う） */
function coinEnsureInviteCode($secretId)
{
  $pdo = SQLConnect();
  $stmt = $pdo->prepare('select inviteCode from user_list where secretId = ?');
  $stmt->execute([$secretId]);
  $code = $stmt->fetchColumn();
  if (is_string($code) && $code !== '') return $code;
  for ($try = 0; $try < 20; $try++) {
    $code = '';
    for ($i = 0; $i < COIN_INVITE_CODE_LENGTH; $i++) {
      $code .= COIN_INVITE_ALPHABET[random_int(0, strlen(COIN_INVITE_ALPHABET) - 1)];
    }
    try {
      $upd = $pdo->prepare(
        "update user_list set inviteCode = ? where secretId = ? and (inviteCode is null or inviteCode = '')"
      );
      $upd->execute([$code, $secretId]);
      if ($upd->rowCount() > 0) return $code;
      // 同時に発行された場合は先に書かれた方を正にする
      $stmt->execute([$secretId]);
      $existing = $stmt->fetchColumn();
      if (is_string($existing) && $existing !== '') return $existing;
    } catch (PDOException $e) {
      if ((string) $e->getCode() !== '23000') throw $e; // コード重複なら作り直す
    }
  }
  throw new RuntimeException('招待コードを発行できませんでした');
}

/** 入力を正規化する（空白・ハイフンを除き大文字化）。形式が合わなければ空文字 */
function coinNormalizeInviteCode($code)
{
  $code = strtoupper(str_replace([' ', '-', '　'], '', trim((string) $code)));
  return preg_match('/^[A-Z2-9]{8}$/', $code) ? $code : '';
}

/** 登録から1ヶ月後の時刻（月末日は翌月の末日に丸める） */
function coinInviteRedeemDeadline($createdAt)
{
  $jst = $createdAt + 9 * 3600;
  $year = (int) gmdate('Y', $jst);
  $month = (int) gmdate('n', $jst) + 1;
  $day = (int) gmdate('j', $jst);
  if ($month > 12) { $month = 1; $year++; }
  $day = min($day, (int) gmdate('t', gmmktime(0, 0, 0, $month, 1, $year)));
  return gmmktime(0, 0, 0, $month, $day, $year) + ($jst % 86400) - 9 * 3600;
}

/** 自分の招待まわりの情報（メール・内部IDは出さない） */
function coinInviteInfo($secretId)
{
  $pdo = SQLConnect();
  $code = coinEnsureInviteCode($secretId);
  $stmt = $pdo->prepare('select createdAt from user_list where secretId = ?');
  $stmt->execute([$secretId]);
  $deadline = coinInviteRedeemDeadline((int) $stmt->fetchColumn());
  $stmt = $pdo->prepare(
    'select r.inviteCode, r.redeemedAt, r.inviteeBonusCoins, u.userId as inviterUserId
     from invite_redemptions r join user_list u on u.secretId = r.inviterSecretId
     where r.inviteeSecretId = ?'
  );
  $stmt->execute([$secretId]);
  $used = $stmt->fetch() ?: null;
  $stmt = $pdo->prepare(
    'select u.userId, r.redeemedAt, r.inviterBonusCoins, r.inviterBonusPaidAt
     from invite_redemptions r join user_list u on u.secretId = r.inviteeSecretId
     where r.inviterSecretId = ? order by r.redeemedAt desc'
  );
  $stmt->execute([$secretId]);
  $invitees = array_map(function ($r) {
    return [
      'userId' => $r['userId'],
      'redeemedAt' => (int) $r['redeemedAt'],
      'bonusCoins' => (int) $r['inviterBonusCoins'],
      'bonusPaid' => $r['inviterBonusPaidAt'] !== null,
    ];
  }, $stmt->fetchAll());
  return [
    'inviteCode' => $code,
    'inviteeBonusCoins' => COIN_INVITE_INVITEE_BONUS,
    'inviterBonusCoins' => COIN_INVITE_INVITER_BONUS,
    'canRedeem' => $used === null && time() <= $deadline,
    'redeemDeadline' => $deadline,
    'redeemed' => $used === null ? null : [
      'inviteCode' => $used['inviteCode'],
      'inviterUserId' => $used['inviterUserId'],
      'redeemedAt' => (int) $used['redeemedAt'],
      'bonusCoins' => (int) $used['inviteeBonusCoins'],
    ],
    'invitees' => $invitees,
    'inviteeCount' => count($invitees),
  ];
}

/**
 * 招待コードを使う（登録から1ヶ月以内・1回だけ・自分のコード不可）。
 * 新規側へ即時付与。失敗時は RuntimeException（メッセージはそのまま表示可）。
 */
function coinRedeemInvite($secretId, $code)
{
  $normalized = coinNormalizeInviteCode($code);
  if ($normalized === '') throw new RuntimeException('招待コードは8文字で入力してください');
  $pdo = SQLConnect();
  $stmt = $pdo->prepare('select secretId, status from user_list where inviteCode = ?');
  $stmt->execute([$normalized]);
  $owner = $stmt->fetch();
  if (!$owner || ($owner['status'] ?? '') === 'disabled') {
    throw new RuntimeException('招待コードが見つかりません。入力を確認してください');
  }
  if ($owner['secretId'] === $secretId) throw new RuntimeException('自分の招待コードは使えません');
  $stmt = $pdo->prepare('select createdAt from user_list where secretId = ?');
  $stmt->execute([$secretId]);
  if (time() > coinInviteRedeemDeadline((int) $stmt->fetchColumn())) {
    throw new RuntimeException('招待コードを入れられるのは登録から1ヶ月以内です');
  }
  try {
    $pdo->prepare(
      'insert into invite_redemptions
         (inviteeSecretId, inviterSecretId, inviteCode, redeemedAt, inviteeBonusCoins, inviterBonusCoins)
       values (?, ?, ?, ?, ?, ?)'
    )->execute([$secretId, $owner['secretId'], $normalized, time(),
                COIN_INVITE_INVITEE_BONUS, COIN_INVITE_INVITER_BONUS]);
  } catch (PDOException $e) {
    if ((string) $e->getCode() === '23000') throw new RuntimeException('招待コードは既に使っています');
    throw $e;
  }
  $res = coinApplyDelta($secretId, COIN_INVITE_INVITEE_BONUS, 'invite:invitee', 'invite-invitee:' . $secretId);
  return ['balance' => $res['balance']] + coinInviteInfo($secretId);
}

/**
 * 招待した側の特典を、条件を満たしていれば払う（冪等・1回だけ）。
 * 既定の条件: 招待された側が、使用日とは別の日本時間の日付でログボを受け取っている。
 * アプリ固有の条件（走行距離など）にしたい場合は $force=true で任意の場所から呼ぶ。
 */
function coinPayInviterBonusIfEligible($inviteeSecretId, $force = false)
{
  $pdo = SQLConnect();
  $stmt = $pdo->prepare(
    'select inviterSecretId, inviterBonusCoins, redeemedAt from invite_redemptions
     where inviteeSecretId = ? and inviterBonusPaidAt is null'
  );
  $stmt->execute([$inviteeSecretId]);
  $row = $stmt->fetch();
  if (!$row) return false;
  if (!$force) {
    $stmt = $pdo->prepare(
      'select count(*) from login_bonus_claims where secretId = ? and bonusDate > ?'
    );
    $stmt->execute([$inviteeSecretId, coinTodayJst((int) $row['redeemedAt'])]);
    if ((int) $stmt->fetchColumn() === 0) return false;
  }
  coinApplyDelta((string) $row['inviterSecretId'], (int) $row['inviterBonusCoins'],
                 'invite:inviter', 'invite-inviter:' . $inviteeSecretId);
  $pdo->prepare(
    'update invite_redemptions set inviterBonusPaidAt = ?
     where inviteeSecretId = ? and inviterBonusPaidAt is null'
  )->execute([time(), $inviteeSecretId]);
  return true;
}
