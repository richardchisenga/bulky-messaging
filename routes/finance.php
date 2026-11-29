<?php
/** @var App\Core\Router $r */
$wv = ['auth' => true, 'perm' => 'wallet.view']; $wm = ['auth' => true, 'perm' => 'wallet.manage']; $ab = ['auth' => true, 'perm' => 'platform.billing.manage'];
$r->get('/wallet', 'WalletController@index', $wv);
$r->get('/wallet/topup', 'WalletController@topup', $wv);
$r->post('/wallet/topup', 'WalletController@topupSubmit', $wm);
$r->get('/wallet/proof/{id}', 'WalletController@proof', $wv);
$r->get('/invoices', 'WalletController@invoices', $wv);
$r->get('/invoices/{id}', 'WalletController@invoice', $wv);
$r->get('/subscription', 'SubscriptionController@index', $wv);
$r->post('/subscription/change', 'SubscriptionController@change', $wm);
$r->post('/subscription/cancel', 'SubscriptionController@cancel', $wm);
$r->get('/admin/billing', 'AdminBillingController@index', $ab);
$r->get('/admin/proof/{id}', 'AdminBillingController@proof', $ab);
$r->post('/admin/billing/approve/{id}', 'AdminBillingController@approve', $ab);
$r->post('/admin/billing/reject/{id}', 'AdminBillingController@reject', $ab);
$r->post('/admin/billing/adjust', 'AdminBillingController@adjust', $ab);
$r->post('/admin/billing/settings', 'AdminBillingController@settings', $ab);
$r->post('/admin/billing/tenant-mode', 'AdminBillingController@tenantMode', $ab);
$r->post('/admin/billing/plan/{id}', 'AdminBillingController@plan', $ab);
