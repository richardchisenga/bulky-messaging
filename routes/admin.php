<?php
/** @var App\Core\Router $r */
$tv = ['auth' => true, 'perm' => 'platform.tenants.view']; $tm = ['auth' => true, 'perm' => 'platform.tenants.manage'];
$sm = ['auth' => true, 'perm' => 'platform.settings.manage']; $su = ['auth' => true, 'perm' => 'platform.support.manage'];
$r->get('/admin', 'AdminController@dashboard', $tv);
$r->get('/admin/tenants', 'AdminController@tenants', $tv);
$r->get('/admin/tenants/new', 'AdminController@form', $tm);
$r->post('/admin/tenants', 'AdminController@create', $tm);
$r->get('/admin/tenants/{id}', 'AdminController@view', $tv);
$r->post('/admin/tenants/{id}/status', 'AdminController@status', $tm);
$r->post('/admin/tenants/{id}', 'AdminController@update', $tm);
$r->get('/admin/providers', 'AdminProviderController@index', $sm);
$r->post('/admin/providers/key', 'AdminProviderController@saveKey', $sm);
$r->post('/admin/providers/test', 'AdminProviderController@test', $sm);
$r->post('/admin/providers/rate/{id}', 'AdminProviderController@rate', $sm);
$r->get('/admin/system', 'AdminSystemController@index', $sm);
$r->post('/admin/system/settings', 'AdminSystemController@settings', $sm);
$r->get('/admin/audit', 'AdminSystemController@audit', $sm);
$r->get('/admin/support', 'AdminSupportController@index', $su);
$r->get('/admin/support/{id}', 'AdminSupportController@view', $su);
$r->post('/admin/support/{id}/status', 'AdminSupportController@status', $su);
$r->post('/admin/support/{id}', 'AdminSupportController@reply', $su);
// Tenant side
$tt = ['auth' => true, 'perm' => 'team.manage']; $sc = ['auth' => true, 'perm' => 'support.create'];
$r->get('/team', 'TeamController@index', $tt);
$r->post('/team/invite', 'TeamController@invite', $tt);
$r->post('/team/{id}/role', 'TeamController@role', $tt);
$r->post('/team/{id}/status', 'TeamController@status', $tt);
$r->get('/support', 'SupportController@index', $sc);
$r->post('/support', 'SupportController@create', $sc);
$r->get('/support/{id}', 'SupportController@view', $sc);
$r->post('/support/{id}/close', 'SupportController@close', $sc);
$r->post('/support/{id}', 'SupportController@reply', $sc);
// Password reset (public)
$r->get('/forgot', 'AuthController@showForgot');
$r->post('/forgot', 'AuthController@forgot');
$r->get('/reset/{token}', 'AuthController@showReset');
$r->post('/reset/{token}', 'AuthController@reset');
