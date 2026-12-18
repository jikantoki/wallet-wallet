<?php

/**
 * DBまわりの共通処理
 * <p>
 * 値はすべてプリペアドステートメントで渡す。テーブル名・列名・演算子は
 * プレースホルダにできないため、ホワイトリストと識別子パターンで検証する。
 * 接続はリクエスト内で使い回す。
 * </p>
 */

/** アクセストークンの有効期間（秒） */
define('ACCESS_TOKEN_TTL', 180 * 24 * 60 * 60);
/** ログインOTPの有効期間（秒） */
define('LOGIN_OTP_TTL', 10 * 60);
/** パスワードリセット用トークンの有効期間（秒） */
define('RESET_OTP_TTL', 30 * 60);
/** OTPの試行上限 */
define('OTP_MAX_RETRY', 5);

/** ランダムな一文字を生成（暗号論的乱数） */
function randomChar()
{
  $words = 'abcdefghijklmnopqrstuvwxyz0123456789_';
  return $words[random_int(0, strlen($words) - 1)];
}

/** ランダムな文字列を生成（暗号論的乱数） */
function randomString($length)
{
  $text = '';
  for ($count = 0; $count < $length; $count++) {
    $text .= randomChar();
  }
  return $text;
}

/** ランダムなOTP（6桁の文字列）を生成 */
function randomOTP()
{
  return (string) random_int(100000, 999999);
}

/**
 * SQLに接続して、そのPDOを返す（リクエスト内では同じ接続を使い回す）
 */
function SQLConnect()
{
  static $pdo = null;
  if ($pdo !== null) {
    return $pdo;
  }
  $sql = 'mysql:host=' . MySQL_Host . ';dbname=' . MySQL_DBName . ';charset=utf8mb4';
  $pdo = new PDO($sql, MySQL_User, MySQL_Password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  return $pdo;
}

/** 使ってよいテーブル／ビューのホワイトリスト */
function sqlAllowedTables()
{
  return [
    'USER_MAIL_VIEW',
    'USER_PROFILE_VIEW',
    'USER_TOKEN_VIEW',
    'api_list',
    'api_listForView',
    'follow_list',
    'location_list',
    'mail_list',
    'push_token_list',
    'rate_limit_list',
    'invite_redemptions',
    'login_bonus_claims',
    'coin_ledger',
    'coin_wallet',
    'tableAA',
    'user_accesstoken_list',
    'user_list',
    'user_mail_list',
    'user_profile_list',
    'user_secret_list',
    'usersList',
  ];
}

/** テーブル名を検証してバッククォート付きで返す */
function sqlTable($table)
{
  if (!in_array($table, sqlAllowedTables(), true)) {
    throw new InvalidArgumentException('unknown table: ' . $table);
  }
  return '`' . $table . '`';
}

/** 列名を検証してバッククォート付きで返す */
function sqlColumn($column)
{
  if (!is_string($column) || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column)) {
    throw new InvalidArgumentException('invalid column: ' . $column);
  }
  return '`' . $column . '`';
}

/** 比較演算子を検証する */
function sqlOperator($func)
{
  $allowed = ['=', '!=', '<>', '<', '>', '<=', '>=', 'like'];
  $op = strtolower(trim((string) $func));
  if (!in_array($op, $allowed, true)) {
    throw new InvalidArgumentException('invalid operator: ' . $func);
  }
  return $op;
}

/**
 * 条件配列（key/value/func）からWHERE句とパラメータを作る
 * value が null の場合は IS NULL / IS NOT NULL として扱う
 */
function sqlWhere($array)
{
  $clauses = [];
  $params = [];
  foreach ($array as $obj) {
    $column = sqlColumn($obj['key']);
    $op = sqlOperator($obj['func'] ?? '=');
    if ($obj['value'] === null) {
      $clauses[] = $column . ($op === '!=' || $op === '<>' ? ' is not null' : ' is null');
    } else {
      $clauses[] = $column . ' ' . $op . ' ?';
      $params[] = $obj['value'];
    }
  }
  return [implode(' and ', $clauses), $params];
}

/**
 * 生SQLを実行し、最初の一つの結果を取得
 * ユーザー入力を含むSQLには使わないこと（プリペアド系ヘルパーを使う）
 */
function SQL($sql, $params = [])
{
  $stmt = SQLConnect()->prepare($sql);
  $stmt->execute($params);
  $row = $stmt->fetch();
  return $row === false ? false : $row;
}

/** 生SQLを実行し、全ての結果を取得 */
function SQLfetchAll($sql, $params = [])
{
  $stmt = SQLConnect()->prepare($sql);
  $stmt->execute($params);
  return $stmt->fetchAll();
}

function SQLshowTable()
{
  return SQLfetchAll('show tables');
}

function SQLsearchTable($tableName)
{
  $row = SQL('show tables like ?', [$tableName]);
  return $row !== false;
}

/** テーブル全件取得（ホワイトリスト検証付き） */
function SQLselectTable($tableName)
{
  return SQLfetchAll('select * from ' . sqlTable($tableName));
}

/**
 * 二つの表をleft joinして最初の一件を取得
 * $where は生SQLではなく条件配列（key/value/func）で渡すこと。
 * 旧形式の文字列whereはSQLインジェクションになるため受け付けない。
 */
function SQLjoin($baseTable, $joinTable, $baseKey, $joinKey, $where = null)
{
  $sql = 'select * from ' . sqlTable($baseTable)
    . ' left join ' . sqlTable($joinTable)
    . ' on ' . sqlTable($baseTable) . '.' . sqlColumn($baseKey)
    . ' = ' . sqlTable($joinTable) . '.' . sqlColumn($joinKey);
  $params = [];
  if ($where) {
    if (!is_array($where)) {
      throw new InvalidArgumentException('SQLjoin where must be a condition array');
    }
    [$whereSql, $params] = sqlWhere($where);
    $sql .= ' where ' . $whereSql;
  }
  return SQL($sql, $params);
}

/**
 * 新規テーブルの作成（セットアップ用）
 * 型はホワイトリストにあるものだけ許可する
 */
function SQLcreateTable($tableName, $array)
{
  if (SQLsearchTable($tableName)) {
    return 1;
  }
  $allowedTypes = ['int', 'float', 'text', 'datetime'];
  $defs = [];
  foreach ($array as $key => $val) {
    $type = strtolower(trim((string) $val));
    if (!in_array($type, $allowedTypes, true)
      && !preg_match('/^varchar\([0-9]{1,5}\)$/', $type)) {
      throw new InvalidArgumentException('invalid column type: ' . $val);
    }
    $defs[] = sqlColumn($key) . ' ' . $type;
  }
  SQLConnect()->exec('create table ' . sqlTable($tableName) . ' (' . implode(',', $defs) . ')');
  return false;
}

/**
 * 新規コンテンツの挿入
 *
 * @param string $table テーブル名
 * @param array $array 列名 => 値
 */
function SQLinsert($table, $array)
{
  $columns = [];
  $placeholders = [];
  $params = [];
  foreach ($array as $key => $val) {
    $columns[] = sqlColumn($key);
    $placeholders[] = '?';
    $params[] = $val;
  }
  $stmt = SQLConnect()->prepare(
    'insert into ' . sqlTable($table)
    . ' (' . implode(',', $columns) . ') values (' . implode(',', $placeholders) . ')'
  );
  return $stmt->execute($params);
}

/**
 * テーブルの中の'key'列から$funcの演算子で検索し、一致した項目の'updateKey'を更新
 * 0や空文字もそのまま保存する（nullにしたい場合は明示的にnullを渡す）
 */
function SQLupdateEx($table, $updateKey, $updateValue, $key, $value, $func)
{
  [$where, $params] = sqlWhere([['key' => $key, 'value' => $value, 'func' => $func]]);
  $stmt = SQLConnect()->prepare(
    'update ' . sqlTable($table) . ' set ' . sqlColumn($updateKey) . ' = ? where ' . $where
  );
  return $stmt->execute(array_merge([$updateValue], $params));
}

function SQLupdate($table, $updateKey, $updateValue, $key, $value)
{
  return SQLupdateEx($table, $updateKey, $updateValue, $key, $value, '=');
}

/**
 * 複数条件で検索（最初の一件のみ）
 * $array は [['key'=>列名,'value'=>値,'func'=>演算子], ...]
 */
function SQLfindSome($table, $array)
{
  [$where, $params] = sqlWhere($array);
  $row = SQL('select * from ' . sqlTable($table) . ' where ' . $where . ' limit 1', $params);
  return $row === false ? false : $row;
}

/** 複数条件で検索（全件） */
function SQLfindSomeAll($table, $array)
{
  [$where, $params] = sqlWhere($array);
  return SQLfetchAll('select * from ' . sqlTable($table) . ' where ' . $where, $params);
}

function SQLfindEx($table, $key, $value, $func)
{
  return SQLfindSome($table, [['key' => $key, 'value' => $value, 'func' => $func]]);
}

function SQLfindExAll($table, $key, $value, $func)
{
  return SQLfindSomeAll($table, [['key' => $key, 'value' => $value, 'func' => $func]]);
}

function SQLfind($table, $key, $value)
{
  return SQLfindEx($table, $key, $value, '=');
}

function SQLfindAll($table, $key, $value)
{
  return SQLfindExAll($table, $key, $value, '=');
}

/** テーブルの任意の列で未使用なランダムIDを生成 */
function SQLmakeRandomId($table, $key)
{
  do {
    $random = randomString(16) . time();
  } while (SQLfind($table, $key, $random));
  return $random;
}

/** $tableから$keyが$valueに一致する項目を全て削除 */
function SQLdeleteFull($table, $key, $value)
{
  [$where, $params] = sqlWhere([['key' => $key, 'value' => $value, 'func' => '=']]);
  $stmt = SQLConnect()->prepare('delete from ' . sqlTable($table) . ' where ' . $where);
  return $stmt->execute($params);
}

/** $tableから$keyが$valueに一致する項目を一件のみ削除 */
function SQLdelete($table, $key, $value)
{
  [$where, $params] = sqlWhere([['key' => $key, 'value' => $value, 'func' => '=']]);
  $stmt = SQLConnect()->prepare('delete from ' . sqlTable($table) . ' where ' . $where . ' limit 1');
  return $stmt->execute($params);
}

/**
 * 複数条件で削除
 *
 * @param string $table テーブル名
 * @param array $array 条件配列
 * @param int $limit 最大削除数（0以下なら無制限）
 */
function SQLdeleteSome($table, $array, $limit = 1)
{
  [$where, $params] = sqlWhere($array);
  $sql = 'delete from ' . sqlTable($table) . ' where ' . $where;
  if ($limit > 0) {
    $sql .= ' limit ' . (int) $limit;
  }
  $stmt = SQLConnect()->prepare($sql);
  return $stmt->execute($params);
}

/** クライアントIP（レート制限用） */
function clientIp()
{
  return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
}

/**
 * レート制限チェック
 * $windowSeconds の窓の中で $limit 回まで許可し、超えたら false
 * rate_limit_list テーブルが必要（マイグレーション参照）
 */
function checkRateLimit($key, $limit, $windowSeconds)
{
  $now = time();
  $windowStart = $now - ($now % $windowSeconds);
  $rateKey = hash('sha256', $key);
  $pdo = SQLConnect();
  $stmt = $pdo->prepare(
    'insert into rate_limit_list (rateKey, windowStart, count) values (?, ?, 1)
     on duplicate key update
       count = if(windowStart = values(windowStart), count + 1, 1),
       windowStart = values(windowStart)'
  );
  $stmt->execute([$rateKey, $windowStart]);
  $row = SQLfind('rate_limit_list', 'rateKey', $rateKey);
  return $row && (int) $row['count'] <= $limit;
}

/** レート制限に引っかかったらJSONを返して終了する */
function enforceRateLimit($key, $limit, $windowSeconds)
{
  if (!checkRateLimit($key, $limit, $windowSeconds)) {
    http_response_code(429);
    echo json_encode([
      'status' => 'ng',
      'reason' => 'too many requests',
      'errCode' => 4290
    ]);
    exit;
  }
}

// ##############################
//
// ここから先はWebサイト固有の機能
//
// ##############################

/**
 * ## アカウント作成
 * @param string $userId ユーザー名
 * @param string $password パスワード
 * @param string $mailAddress メアド
 * @return string 既にアカウントがある場合はAlready、問題なく作れたら0
 */
function makeAccount($userId, $password, $mailAddress)
{
  $already = SQLfind('user_list', 'userId', $userId);
  if ($already) {
    //既にアカウントがある
    return 'Already';
  }
  $already = SQLfind('user_mail_list', 'mailAddress', $mailAddress);
  if ($already) {
    //既にアカウントがある
    return 'Already';
  }
  /** 未使用なランダムID */
  $secretId = SQLmakeRandomId('user_list', 'secretId');
  /** 現在のunixtime */
  $createdAt = time();
  /** アカウントステータス:未認証 */
  $status = 'uncertified';
  /** パスワード */
  $password = password_hash($password, PASSWORD_DEFAULT);
  /** メールアドレス */
  $mail = $mailAddress;

  $pdo = SQLConnect();
  $pdo->beginTransaction();
  try {
  SQLinsert('user_list', [
    'secretId' => $secretId,
    'userId' => $userId,
    'createdAt' => $createdAt,
    'status' => $status
  ]);

  SQLinsert('user_secret_list', [
    'secretId' => $secretId,
    'password' => $password,
    'otp' => null
  ]);

  SQLinsert('user_profile_list', [
    'secretId' => $secretId,
    'icon' => null,
    'coverImg' => null,
    'name' => null,
    'message' => null
  ]);
  SQLinsert('user_mail_list', [
    'secretId' => $secretId,
    'mailAddress' => $mail,
    'status' => 'Uncertified',
    'token' => randomString(32)
  ]);
  $pdo->commit();
  } catch (Throwable $e) { $pdo->rollBack(); throw $e; }
  return 0;
}

/**
 * OTPを検証する（期限・試行上限・使用後の無効化付き）
 *
 * @param string $kind 'otp'（ログイン）か 'resetOtp'（パスワードリセット）
 */
function verifyOtp($secretId, $otp, $kind)
{
  $expiresKey = $kind . 'ExpiresAt';
  $retryKey = $kind . 'RetryCount';
  $user = SQLfind('user_secret_list', 'secretId', $secretId);
  if (!$user || empty($user[$kind])) {
    return false;
  }
  $invalidate = function () use ($secretId, $kind, $expiresKey, $retryKey) {
    $stmt = SQLConnect()->prepare(
      'update user_secret_list set ' . sqlColumn($kind) . ' = null, '
      . sqlColumn($expiresKey) . ' = null, ' . sqlColumn($retryKey) . ' = 0 where secretId = ?'
    );
    $stmt->execute([$secretId]);
  };
  if (!empty($user[$expiresKey]) && (int) $user[$expiresKey] < time()) {
    $invalidate();
    return false;
  }
  if (!password_verify((string) $otp, $user[$kind])) {
    $retry = (int) ($user[$retryKey] ?? 0) + 1;
    if ($retry >= OTP_MAX_RETRY) {
      $invalidate();
    } else {
      SQLupdate('user_secret_list', $retryKey, $retry, 'secretId', $secretId);
    }
    return false;
  }
  // 成功したら即座に無効化する（再利用防止）
  $invalidate();
  return true;
}

/** OTPを発行して保存する（期限と試行回数をリセット） */
function issueOtp($secretId, $otp, $kind, $ttl)
{
  $stmt = SQLConnect()->prepare(
    'update user_secret_list set ' . sqlColumn($kind) . ' = ?, '
    . sqlColumn($kind . 'ExpiresAt') . ' = ?, '
    . sqlColumn($kind . 'RetryCount') . ' = 0 where secretId = ?'
  );
  $stmt->execute([password_hash((string) $otp, PASSWORD_DEFAULT), time() + $ttl, $secretId]);
}

/**
 * ユーザー用のアクセストークンを発行する
 * パスワードとログインOTP（10分有効・5回まで）の両方が合った場合のみ
 */
function createUserToken($id, $password, $otp)
{
  if (!$id || !$password || !$otp) {
    return false;
  }
  $secretId = idToSecretId($id);
  if (!$secretId) {
    return false;
  }
  $user = SQLfind('user_secret_list', 'secretId', $secretId);
  if (!$user || !password_verify($password, $user['password'])) {
    return false;
  }
  if (!verifyOtp($secretId, $otp, 'otp')) {
    return false;
  }
  $token = randomString(64);
  // トークン自体が十分ランダムなので、保存は高速ハッシュでよい（照合を速くするため）
  SQLinsert('user_accesstoken_list', [
    'tokenId' => randomString(48) . time(),
    'token' => hash('sha256', $token),
    'secretId' => $secretId,
    'createdAt' => time()
  ]);
  // 期限切れと、増えすぎた古いトークンを掃除する（最大10件）
  $stmt = SQLConnect()->prepare(
    'delete from user_accesstoken_list where secretId = ? and createdAt < ?'
  );
  $stmt->execute([$secretId, time() - ACCESS_TOKEN_TTL]);
  $tokens = SQLfetchAll(
    'select tokenId from user_accesstoken_list where secretId = ? order by createdAt desc',
    [$secretId]
  );
  foreach (array_slice($tokens, 10) as $old) {
    SQLdelete('user_accesstoken_list', 'tokenId', $old['tokenId']);
  }
  return $token;
}

/**
 * パスワードを新しくする（ログインできない人用）
 * リセット用トークンはログインOTPとは別列で管理し、使用後は無効化する。
 * 既存のアクセストークンもすべて失効させる。
 */
function authTokenForResetPassword($id, $mailAddress, $otp, $newPassword)
{
  if (!$id || !$otp) {
    return false;
  }
  $secretId = idToSecretId($id);
  if (!$secretId) {
    return false;
  }
  $mail = SQLfindSome('user_mail_list', [
    ['key' => 'secretId', 'value' => $secretId, 'func' => '='],
    ['key' => 'mailAddress', 'value' => $mailAddress, 'func' => '=']
  ]);
  if (!$mail) {
    return false;
  }
  if (!verifyOtp($secretId, $otp, 'resetOtp')) {
    return false;
  }
  SQLupdate(
    'user_secret_list',
    'password',
    password_hash($newPassword, PASSWORD_DEFAULT),
    'secretId',
    $secretId
  );
  // パスワード変更時は既存セッションをすべて失効させる
  SQLdeleteFull('user_accesstoken_list', 'secretId', $secretId);
  return true;
}

/**
 * ログイン用のワンタイムトークンを発行する
 * @return string|false OTPまたは失敗したらfalse
 */
function requestOnetimeToken($id, $password)
{
  if (!$id) {
    return false;
  }
  $secretId = idToSecretId($id);
  if (!$secretId) {
    return false;
  }
  $user = SQLfind('user_secret_list', 'secretId', $secretId);
  if (!$user || !password_verify($password, $user['password'])) {
    return false;
  }
  $otp = randomOTP();
  issueOtp($secretId, $otp, 'otp', LOGIN_OTP_TTL);
  return $otp;
}

/**
 * パスワードリセット用のワンタイムトークンを発行する
 * @return string|false OTPまたは失敗したらfalse
 */
function requestOnetimeTokenForgotPassword($id, $mailAddress)
{
  if (!$id) {
    return false;
  }
  $secretId = idToSecretId($id);
  if (!$secretId) {
    return false;
  }
  $user = SQLfindSome('user_mail_list', [
    ['key' => 'secretId', 'value' => $secretId, 'func' => '='],
    ['key' => 'mailAddress', 'value' => $mailAddress, 'func' => '=']
  ]);
  if (!$user) {
    return false;
  }
  $otp = randomString(64);
  issueOtp($secretId, $otp, 'resetOtp', RESET_OTP_TTL);
  return $otp;
}

/** UserIdをSecretIdに変換 */
function idToSecretId($id)
{
  if (!$id) {
    return false;
  }
  $sqlRes = SQLfind('user_list', 'userId', $id);
  return $sqlRes ? $sqlRes['secretId'] : false;
}

/** SecretIdをUserIdに変換 */
function secretIdToId($secretId)
{
  if (!$secretId) {
    return false;
  }
  $sqlRes = SQLfind('user_list', 'secretId', $secretId);
  return $sqlRes ? $sqlRes['userId'] : false;
}

/** SecretIdからメールアドレスを特定 */
function secretIdToMailAddress($secretId)
{
  if (!$secretId) {
    return false;
  }
  $sqlRes = SQLfind('user_mail_list', 'secretId', $secretId);
  return $sqlRes ? $sqlRes['mailAddress'] : false;
}

/**
 * 特定のユーザーのプロフィールをゲット
 * 内部ID（secretId）は返さない
 */
function getProfile($id)
{
  $row = SQL(
    'select u.userId, u.createdAt, u.status, p.icon, p.coverImg, p.name, p.message
     from user_list u
     left join user_profile_list p on p.secretId = u.secretId
     where u.userId = ? limit 1',
    [$id]
  );
  return $row === false ? false : $row;
}
