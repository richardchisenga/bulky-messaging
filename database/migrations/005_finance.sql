-- Migration 005: wallets, append-only ledger, reservations, top-ups, pricing, invoices, subscriptions
SET NAMES utf8mb4;

-- All money = integer ten-thousandths of ZMW (10000 = K1.00). Never floats.
CREATE TABLE wallets (
  tenant_id BIGINT UNSIGNED PRIMARY KEY,
  balance_units BIGINT NOT NULL DEFAULT 0,
  reserved_units BIGINT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT chk_wallet_nonneg CHECK (balance_units >= 0 AND reserved_units >= 0 AND reserved_units <= balance_units),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Append-only: the application only INSERTs. (Optional DB triggers: database/optional/append_only_triggers.sql)
CREATE TABLE wallet_transactions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  type ENUM('initial_credit','manual_topup','mobile_money_topup','subscription_payment','sms_usage','whatsapp_usage',
            'campaign_reservation','campaign_release','refund','promotional_credit','administrative_adjustment') NOT NULL,
  balance_delta BIGINT NOT NULL DEFAULT 0,
  reserved_delta BIGINT NOT NULL DEFAULT 0,
  balance_after BIGINT NOT NULL,
  reserved_after BIGINT NOT NULL,
  reference VARCHAR(80) NOT NULL,            -- idempotency key: a reference can be applied once per tenant
  description VARCHAR(255) NULL,
  campaign_id BIGINT UNSIGNED NULL,
  recipient_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_txn_ref (tenant_id, reference),
  KEY idx_txn_tenant (tenant_id, id),
  KEY idx_txn_campaign (campaign_id),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE wallet_reservations (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  campaign_id BIGINT UNSIGNED NOT NULL,
  amount_units BIGINT NOT NULL,
  consumed_units BIGINT NOT NULL DEFAULT 0,
  status ENUM('held','released','settled') NOT NULL DEFAULT 'held',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_resv_campaign (campaign_id),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  FOREIGN KEY (campaign_id) REFERENCES campaigns(id) ON DELETE CASCADE
) ENGINE=InnoDB;

ALTER TABLE campaigns
  ADD COLUMN unit_price_units INT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN billing_mode ENUM('byok','platform') NOT NULL DEFAULT 'byok';
ALTER TABLE campaign_recipients
  ADD COLUMN billing_state ENUM('none','charged','refunded','unbilled') NOT NULL DEFAULT 'none';

CREATE TABLE pricing_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NULL,            -- NULL = platform default
  channel VARCHAR(20) NOT NULL DEFAULT 'sms',
  markup_bp INT UNSIGNED NOT NULL DEFAULT 0, -- basis points: 2500 = +25%
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pricing (channel, active, tenant_id)
) ENGINE=InnoDB;

CREATE TABLE payment_requests (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  method ENUM('mtn_momo','airtel_money') NOT NULL,
  amount_units BIGINT UNSIGNED NOT NULL,
  payer_phone VARCHAR(20) NOT NULL,
  transaction_ref VARCHAR(60) NOT NULL,
  proof_path VARCHAR(255) NULL,
  status ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  reviewed_by BIGINT UNSIGNED NULL,
  reviewed_at DATETIME NULL,
  review_note VARCHAR(255) NULL,
  invoice_id BIGINT UNSIGNED NULL,
  created_by BIGINT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_payment_ref (method, transaction_ref),   -- one mobile-money transaction can only be claimed once
  KEY idx_pay_status (status, created_at),
  KEY idx_pay_tenant (tenant_id, created_at),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE invoices (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL,
  number VARCHAR(30) NOT NULL UNIQUE,
  type ENUM('topup','subscription') NOT NULL,
  status ENUM('issued','paid','void') NOT NULL DEFAULT 'paid',
  total_units BIGINT UNSIGNED NOT NULL,
  issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  paid_at DATETIME NULL,
  KEY idx_invoice_tenant (tenant_id, id),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE invoice_items (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id BIGINT UNSIGNED NOT NULL,
  description VARCHAR(255) NOT NULL,
  amount_units BIGINT UNSIGNED NOT NULL,
  FOREIGN KEY (invoice_id) REFERENCES invoices(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Limits are explicit numbers: nothing is silently unlimited. Edit in the admin billing page.
CREATE TABLE plans (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(30) NOT NULL UNIQUE,
  name VARCHAR(60) NOT NULL,
  monthly_price_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
  annual_price_units BIGINT UNSIGNED NOT NULL DEFAULT 0,
  max_contacts INT UNSIGNED NOT NULL,
  max_users INT UNSIGNED NOT NULL,
  max_campaigns_per_month INT UNSIGNED NOT NULL,
  api_access TINYINT(1) NOT NULL DEFAULT 0,
  advanced_reports TINYINT(1) NOT NULL DEFAULT 0,
  active TINYINT(1) NOT NULL DEFAULT 1,
  sort INT NOT NULL DEFAULT 0
) ENGINE=InnoDB;

CREATE TABLE subscriptions (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tenant_id BIGINT UNSIGNED NOT NULL UNIQUE,
  plan_id INT UNSIGNED NOT NULL,
  status ENUM('trial','active','past_due','cancelled','expired') NOT NULL,
  billing_cycle ENUM('monthly','annual') NOT NULL DEFAULT 'monthly',
  current_period_start DATETIME NOT NULL,
  current_period_end DATETIME NOT NULL,
  trial_ends_at DATETIME NULL,
  grace_ends_at DATETIME NULL,
  cancel_at_period_end TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_sub_status (status, current_period_end),
  FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  FOREIGN KEY (plan_id) REFERENCES plans(id)
) ENGINE=InnoDB;
