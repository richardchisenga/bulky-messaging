<?php
/** @var App\Core\Router $r */
$i = ['auth' => true, 'perm' => 'integrations.manage'];
$r->get('/settings/integrations', 'IntegrationController@index', $i);
$r->post('/settings/integrations/key', 'IntegrationController@saveKey', $i);
$r->post('/settings/integrations/webhook-secret', 'IntegrationController@saveWebhookSecret', $i);
$r->post('/settings/integrations/test', 'IntegrationController@test', $i);
$r->post('/settings/integrations/test-sms', 'IntegrationController@testSms', $i);
$r->post('/settings/integrations/remove', 'IntegrationController@remove', $i);
$r->get('/settings/sender-ids', 'SenderIdController@index', $i);
$r->post('/settings/sender-ids/refresh', 'SenderIdController@refresh', $i);
$r->post('/settings/sender-ids/request', 'SenderIdController@request', $i);
$r->post('/settings/sender-ids/{id}/withdraw', 'SenderIdController@withdraw', $i);
$r->post('/campaigns/{id}/reconcile', 'CampaignController@reconcile', ['auth' => true, 'perm' => 'campaigns.launch']);
// Public, token-in-path, no session/CSRF (provider calls it).
$r->post('/webhooks/zambox/{token}', 'WebhookController@zambox', ['csrf' => false]);
