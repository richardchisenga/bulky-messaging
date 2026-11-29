INSERT IGNORE INTO roles (code,label,scope) VALUES
 ('super_admin','Platform Super Administrator','platform'),
 ('support_admin','Platform Support Administrator','platform'),
 ('tenant_owner','Tenant Owner','tenant'),
 ('tenant_admin','Tenant Administrator','tenant'),
 ('campaign_manager','Campaign Manager','tenant'),
 ('messaging_operator','Messaging Operator','tenant'),
 ('finance_officer','Finance Officer','tenant'),
 ('viewer','Viewer','tenant');

INSERT IGNORE INTO permissions (code,label,scope) VALUES
 ('platform.tenants.manage','Manage tenants','platform'),
 ('platform.tenants.view','View tenants','platform'),
 ('platform.billing.manage','Manage platform billing','platform'),
 ('platform.settings.manage','Manage platform settings','platform'),
 ('platform.support.manage','Manage support tickets','platform'),
 ('contacts.view','View contacts','tenant'),
 ('contacts.manage','Create/edit/delete contacts','tenant'),
 ('groups.manage','Manage contact groups','tenant'),
 ('templates.manage','Manage templates','tenant'),
 ('campaigns.view','View campaigns','tenant'),
 ('campaigns.create','Create campaigns','tenant'),
 ('campaigns.launch','Launch campaigns','tenant'),
 ('reports.view','View reports','tenant'),
 ('wallet.view','View wallet and invoices','tenant'),
 ('wallet.manage','Top up and manage billing','tenant'),
 ('integrations.manage','Manage provider integrations','tenant'),
 ('team.manage','Manage team members','tenant'),
 ('settings.manage','Manage tenant settings','tenant');

-- super_admin: all platform perms
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.scope='platform' WHERE r.code='super_admin';
-- support_admin: view + support only (no billing, no credentials)
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('platform.tenants.view','platform.support.manage') WHERE r.code='support_admin';
-- tenant_owner: all tenant perms
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.scope='tenant' WHERE r.code='tenant_owner';
-- tenant_admin: everything except billing management and integrations
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.scope='tenant' AND p.code NOT IN ('wallet.manage','integrations.manage') WHERE r.code='tenant_admin';
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('contacts.view','contacts.manage','groups.manage','templates.manage','campaigns.view','campaigns.create','campaigns.launch','reports.view') WHERE r.code='campaign_manager';
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('contacts.view','contacts.manage','groups.manage','campaigns.view','campaigns.create','campaigns.launch') WHERE r.code='messaging_operator';
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('wallet.view','wallet.manage','reports.view') WHERE r.code='finance_officer';
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('contacts.view','campaigns.view','reports.view') WHERE r.code='viewer';

INSERT IGNORE INTO platform_settings (k,v) VALUES
 ('app_name','RYICHIE BULK MESSENGER'),('currency','ZMW'),('default_country','ZM'),('timezone','Africa/Lusaka');
