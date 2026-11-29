-- Migration 003: campaigns, recipients (per-message record), queue, events, rate cards
SET NAMES utf8mb4;

CREATE TABLE campaigns (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  name VARCHAR(150) NOT NULL,
  channel ENUM('sms','whatsapp','both') NOT NULL DEFAULT 'sms',
  status ENUM('draft','scheduled','queued','processing','paused','completed','partially_completed','failed','cancelled') NOT NULL DEFAULT 'draft',
  body TEXT NOT NULL,                       -- snapshot: later template edits do not change this campaign
  template_id BIGINT UNSIGNED NULL,
  group_ids JSON NOT NULL,
  sender_id VARCHAR(11) NULL,               -- wired to approved sender IDs in Phase 4
  scheduled_at DATETIME NULL,               -- UTC
  launched_at DATETIME NULL,
  completed_at DATETIME NULL,
  total_recipients INT UNSIGNED NOT NULL DEFAULT 0,
  total_segments INT UNSIGNED NOT NULL DEFAULT 0,
  est_cost_units BIGINT UNSIGNED NOT NULL DEFAULT 0,   -- ten-thousandths of ZMW, integer money
  excluded JSON NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_campaign_status (tenant_id, status),
  KEY idx_campaign_sched (status, scheduled_at),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- One row per outgoing message. This is the authoritative message record and history.
CREATE TABLE campaign_recipients (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  campaign_id BIGINT UNSIGNED NOT NULL,
  contact_id BIGINT UNSIGNED NULL,
  phone_e164 VARCHAR(20) NOT NULL,
  channel ENUM('sms','whatsapp') NOT NULL DEFAULT 'sms',
  body TEXT NOT NULL,                       -- fully rendered text
  encoding VARCHAR(10) NOT NULL DEFAULT 'GSM-7',
  segments SMALLINT UNSIGNED NOT NULL DEFAULT 1,
  status ENUM('pending','queued','submitted','sent','delivered','read','failed','rejected','cancelled','refunded') NOT NULL DEFAULT 'queued',
  provider VARCHAR(30) NULL,
  provider_message_id VARCHAR(100) NULL,
  error_code VARCHAR(60) NULL,
  error_message VARCHAR(255) NULL,
  cost_units BIGINT UNSIGNED NULL,          -- confirmed charge only; NULL until reconciled
  submitted_at DATETIME NULL,
  delivered_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_recipient (campaign_id, phone_e164, channel),
  KEY idx_rcpt_status (campaign_id, status),
  KEY idx_rcpt_provider_id (provider, provider_message_id),
  KEY idx_rcpt_tenant (tenant_id, created_at),
  FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE,
  FOREIGN KEY (contact_id) REFERENCES contacts(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE message_queue (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  campaign_id BIGINT UNSIGNED NOT NULL,
  recipient_id BIGINT UNSIGNED NOT NULL,
  channel ENUM('sms','whatsapp') NOT NULL DEFAULT 'sms',
  status ENUM('pending','processing','done','failed','cancelled','reconcile') NOT NULL DEFAULT 'pending',
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
  available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  locked_at DATETIME NULL,
  locked_by VARCHAR(60) NULL,
  idempotency_key CHAR(36) NOT NULL,        -- stable across retries of the same message
  submit_started_at DATETIME NULL,          -- set right before the provider call
  provider_message_id VARCHAR(100) NULL,
  last_error VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  processed_at DATETIME NULL,
  UNIQUE KEY uq_queue_recipient (recipient_id),
  UNIQUE KEY uq_queue_idem (idempotency_key),
  KEY idx_queue_claim (status, available_at),
  KEY idx_queue_campaign (campaign_id, status),
  FOREIGN KEY (recipient_id) REFERENCES campaign_recipients(id) ON DELETE CASCADE,
  FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE message_events (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  recipient_id BIGINT UNSIGNED NOT NULL,
  status VARCHAR(20) NOT NULL,
  provider_event_id VARCHAR(120) NULL,
  detail VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_event (provider_event_id),
  KEY idx_event_rcpt (recipient_id, created_at),
  FOREIGN KEY (recipient_id) REFERENCES campaign_recipients(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE worker_heartbeats (
  name VARCHAR(60) PRIMARY KEY,
  last_seen DATETIME NOT NULL,
  processed BIGINT UNSIGNED NOT NULL DEFAULT 0,
  pid INT UNSIGNED NULL
) ENGINE=InnoDB;

-- Admin-editable provider cost rates. Prices are integer ten-thousandths of ZMW (2500 = K0.25).
CREATE TABLE rate_cards (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  provider VARCHAR(30) NOT NULL,
  channel VARCHAR(20) NOT NULL,
  category VARCHAR(20) NULL,
  min_units INT UNSIGNED NOT NULL DEFAULT 0,
  max_units INT UNSIGNED NULL,
  price_units INT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  effective_from DATE NOT NULL DEFAULT (CURRENT_DATE),
  KEY idx_rate (provider, channel, active)
) ENGINE=InnoDB;
