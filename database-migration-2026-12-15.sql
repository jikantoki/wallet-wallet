-- wallet-wallet 2026-12-15 php共通コード セキュリティ修正のマイグレーション
-- 新しいPHPをデプロイする前に、必ずこのSQLを先に実行してください。
-- （OTP期限列とレート制限テーブルがないとログイン・登録が失敗します）

-- 1. OTPの期限・試行回数・リセット用トークンの分離
ALTER TABLE `user_secret_list`
  ADD COLUMN `otpExpiresAt` int(11) DEFAULT NULL COMMENT 'ログインOTPの有効期限unixtime',
  ADD COLUMN `otpRetryCount` int(11) NOT NULL DEFAULT 0 COMMENT 'ログインOTPの試行回数',
  ADD COLUMN `resetOtp` text COMMENT 'パスワードリセット用トークン（ハッシュ）',
  ADD COLUMN `resetOtpExpiresAt` int(11) DEFAULT NULL COMMENT 'リセット用トークンの有効期限unixtime',
  ADD COLUMN `resetOtpRetryCount` int(11) NOT NULL DEFAULT 0 COMMENT 'リセット用トークンの試行回数';

-- 発行済みの旧OTPは期限なしで残っているので、すべて無効化する（再発行で使える）
UPDATE `user_secret_list` SET `otp` = NULL;

-- 2. レート制限用テーブル
CREATE TABLE IF NOT EXISTS `rate_limit_list` (
  `rateKey` varchar(64) NOT NULL COMMENT 'レート制限キー（sha256）',
  `windowStart` int(11) NOT NULL COMMENT '窓の開始unixtime',
  `count` int(11) NOT NULL DEFAULT 0 COMMENT '窓の中の回数',
  PRIMARY KEY (`rateKey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='レート制限用カウンタ';
