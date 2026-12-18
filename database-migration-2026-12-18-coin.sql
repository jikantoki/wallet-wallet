-- コイン・ログボ・招待コード共通ベース（2026-12-18）
-- 新しいPHPが本番で動く前に実行すること。既存テーブルは壊さない（追加のみ）。
ALTER TABLE `user_list` ADD COLUMN `inviteCode` varchar(8) NULL COMMENT '自分の招待コード（8文字。全アカウント発行）';
ALTER TABLE `user_list` ADD UNIQUE KEY `uq_user_invite_code` (`inviteCode`);

CREATE TABLE IF NOT EXISTS `coin_wallet` (
  `secretId` varchar(64) NOT NULL COMMENT '内部処理用ID',
  `balance` bigint NOT NULL DEFAULT 0 COMMENT 'コイン残高',
  `updatedAt` int(11) NOT NULL COMMENT '更新unixtime',
  PRIMARY KEY (`secretId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='コイン残高';

CREATE TABLE IF NOT EXISTS `coin_ledger` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `secretId` varchar(64) NOT NULL COMMENT '内部処理用ID',
  `delta` bigint NOT NULL COMMENT '増減（付与は正、消費は負）',
  `balanceAfter` bigint NOT NULL COMMENT '増減後の残高',
  `reason` varchar(64) NOT NULL COMMENT 'login_bonus / invite:invitee / invite:inviter 等',
  `idempotencyKey` varchar(191) NULL COMMENT '二重付与防止キー',
  `createdAt` int(11) NOT NULL COMMENT 'unixtime',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_coin_ledger_idem` (`idempotencyKey`),
  KEY `idx_coin_ledger_user` (`secretId`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='コイン取引履歴';

CREATE TABLE IF NOT EXISTS `login_bonus_claims` (
  `secretId` varchar(64) NOT NULL COMMENT '内部処理用ID',
  `bonusDate` date NOT NULL COMMENT '日本時間の日付',
  `bonusCoins` int(11) NOT NULL COMMENT '付与コイン数',
  `claimedAt` int(11) NOT NULL COMMENT '受け取りunixtime',
  PRIMARY KEY (`secretId`, `bonusDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='ログインボーナス受け取り記録';

CREATE TABLE IF NOT EXISTS `invite_redemptions` (
  `inviteeSecretId` varchar(64) NOT NULL COMMENT '招待コードを使った側',
  `inviterSecretId` varchar(64) NOT NULL COMMENT '招待コードの所有者',
  `inviteCode` varchar(8) NOT NULL COMMENT '使われた招待コード',
  `redeemedAt` int(11) NOT NULL COMMENT '使用unixtime',
  `inviteeBonusCoins` int(11) NOT NULL DEFAULT 0 COMMENT '新規側の即時特典',
  `inviterBonusCoins` int(11) NOT NULL DEFAULT 0 COMMENT '招待した側の特典（条件達成時）',
  `inviterBonusPaidAt` int(11) NULL COMMENT '招待した側へ払った時刻（未払いはNULL）',
  PRIMARY KEY (`inviteeSecretId`),
  KEY `idx_invite_inviter` (`inviterSecretId`, `redeemedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='招待コード使用記録';
