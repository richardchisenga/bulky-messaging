-- Migration 004: provider accounts, sender IDs, webhook event store, polling columns
SET NAMES utf8mb4;

-- tenant_id NULL = platform-level account (platform-managed mode). Keys are AES-256-GCM encrypted.
CREATE TABLE provider_accounts (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NULL,
  provider VARCHAR(30) NOT NULL DEFAULT 'zambox',
  api_key_enc TEXT NULL,
  key_hint VARCHAR(8) NULL,                 -- last 4 chars only, for display
  status ENUM('untested','ok','error') NOT NULL DEFAULT 'untested',
  last_test_at DATETIME NULL,
  last_test_ok_at DATETIME NULL,
  last_error VARCHAR(255) NULL,
  verified_send_at DATETIME NULL,           -- a deliberate real test SMS was accepted by the provider
  webhook_token CHAR(32) NOT NULL,
  webhook_secret_enc TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_provider_tenant (tenant_id, provider),
  UNIQUE KEY uq_webhook_token (webhook_token),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Local mirror of Zambox sender IDs. Status is whatever the provider reports; we never self-approve.
CREATE TABLE sender_ids (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  provider VARCHAR(30) NOT NULL DEFAULT 'zambox',
  provider_ref VARCHAR(64) NOT NULL,
  sender_id VARCHAR(20) NOT NULL,
  status VARCHAR(30) NOT NULL,
  rejection_reason VARCHAR(255) NULL,
  signing_url VARCHAR(500) NULL,
  synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_sender_ref (tenant_id, provider, provider_ref),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Raw inbound webhook events. Stored and de-duplicated; NOT applied to message status (see README).
CREATE TABLE provider_webhook_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(30) NOT NULL,
  tenant_id BIGINT UNSIGNED NULL,
  webhook_id VARCHAR(120) NOT NULL,
  verified TINYINT(1) NOT NULL DEFAULT 0,
  payload MEDIUMTEXT NULL,
  received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_webhook (provider, webhook_id),
  KEY idx_webhook_tenant (tenant_id, received_at)
) ENGINE=InnoDB;

ALTER TABLE campaign_recipients
  ADD COLUMN last_polled_at DATETIME NULL,
  ADD COLUMN poll_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN last_provider_status VARCHAR(40) NULL,
  ADD KEY idx_rcpt_poll (provider, status, last_polled_at);
