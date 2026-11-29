-- Initial published Zambox rates (per SMS segment / per WhatsApp message). Confirm with Zambox before billing.
INSERT INTO rate_cards (provider,channel,category,min_units,max_units,price_units)
SELECT * FROM (
 SELECT 'zambox' p,'sms' ch,NULL c,0 mn,1000 mx,2500 pr UNION ALL
 SELECT 'zambox','sms',NULL,1001,5000,2200 UNION ALL
 SELECT 'zambox','sms',NULL,5001,20000,2000 UNION ALL
 SELECT 'zambox','sms',NULL,20001,NULL,1900 UNION ALL
 SELECT 'zambox','whatsapp','authentication',0,NULL,5500 UNION ALL
 SELECT 'zambox','whatsapp','utility',0,NULL,2000 UNION ALL
 SELECT 'zambox','whatsapp','marketing',0,NULL,9000
) t WHERE NOT EXISTS (SELECT 1 FROM rate_cards);
