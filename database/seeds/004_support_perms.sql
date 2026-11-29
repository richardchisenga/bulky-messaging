INSERT IGNORE INTO permissions (code,label,scope) VALUES ('support.create','Open and reply to support tickets','tenant');
INSERT IGNORE INTO role_permissions SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code='support.create'
  WHERE r.code IN ('tenant_owner','tenant_admin','campaign_manager','messaging_operator','finance_officer');
INSERT IGNORE INTO platform_settings (k,v) VALUES ('maintenance','0'),('maintenance_message','We are performing maintenance. Please try again shortly.'),
 ('company_name','RYICHIE TECH'),('company_address',''),('support_email','');
