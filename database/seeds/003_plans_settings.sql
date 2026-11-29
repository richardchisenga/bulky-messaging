-- PLACEHOLDER PRICES (K0) and limits: set real prices in Admin -> Billing before commercial launch.
INSERT IGNORE INTO plans (code,name,monthly_price_units,annual_price_units,max_contacts,max_users,max_campaigns_per_month,api_access,advanced_reports,sort) VALUES
 ('starter','Starter',0,0,500,1,10,0,0,1),
 ('business','Business',0,0,5000,5,100,1,1,2),
 ('enterprise','Enterprise',0,0,1000000,50,10000,1,1,3);
INSERT IGNORE INTO platform_settings (k,v) VALUES
 ('trial_days','14'),('grace_days','7'),('refund_on_provider_failure','1'),
 ('pay_mtn_number',''),('pay_airtel_number',''),('pay_account_name','');
INSERT INTO pricing_rules (tenant_id,channel,markup_bp) SELECT NULL,'sms',0 WHERE NOT EXISTS (SELECT 1 FROM pricing_rules);
