<?php
/** @var App\Core\Router $r */
$r->get('/', 'PublicController@home');
foreach (['about','features','pricing','sms','whatsapp','how-it-works','faq','contact','terms','privacy'] as $p) {
    $r->get('/' . $p, 'PublicController@page');
}
$r->get('/login', 'AuthController@showLogin');
$r->post('/login', 'AuthController@login');
$r->get('/register', 'AuthController@showRegister');
$r->post('/register', 'AuthController@register');
$r->get('/verify-email/{token}', 'AuthController@verify');
$r->post('/logout', 'AuthController@logout', ['auth' => true]);
$r->get('/app', 'DashboardController@index', ['auth' => true]);

$v = ['auth' => true, 'perm' => 'contacts.view'];  $m = ['auth' => true, 'perm' => 'contacts.manage'];
// Specific paths first: {id} would otherwise swallow "new", "export", "import".
$r->get('/contacts', 'ContactController@index', $v);
$r->get('/contacts/new', 'ContactController@form', $m);
$r->get('/contacts/export', 'ContactController@export', $m); // PII export needs manage rights
$r->get('/contacts/import', 'ContactController@importForm', $m);
$r->get('/contacts/import/sample', 'ContactController@sample', $m);
$r->post('/contacts/import', 'ContactController@importUpload', $m);
$r->get('/contacts/import/{token}', 'ContactController@importPreview', $m);
$r->post('/contacts/import/{token}', 'ContactController@importRun', $m);
$r->post('/contacts/bulk', 'ContactController@bulk', $m);
$r->post('/contacts', 'ContactController@store', $m);
$r->get('/contacts/{id}', 'ContactController@view', $v);
$r->get('/contacts/{id}/edit', 'ContactController@edit', $m);
$r->post('/contacts/{id}/delete', 'ContactController@destroy', $m);
$r->post('/contacts/{id}', 'ContactController@update', $m);

$g = ['auth' => true, 'perm' => 'groups.manage'];
$r->get('/groups', 'GroupController@index', $v);
$r->post('/groups', 'GroupController@store', $g);
$r->get('/groups/{id}', 'GroupController@view', $v);
$r->post('/groups/{id}/delete', 'GroupController@destroy', $g);
$r->post('/groups/{id}/remove', 'GroupController@removeMembers', $g);
$r->post('/groups/{id}', 'GroupController@update', $g);

$t = ['auth' => true, 'perm' => 'templates.manage'];
$r->get('/templates', 'TemplateController@index', $t);
$r->post('/templates', 'TemplateController@store', $t);
$r->get('/templates/{id}/edit', 'TemplateController@edit', $t);
$r->post('/templates/{id}/delete', 'TemplateController@destroy', $t);
$r->post('/templates/{id}', 'TemplateController@update', $t);

$r->get('/suppression', 'SuppressionController@index', $v);
$r->post('/suppression/{id}/remove', 'SuppressionController@remove', $m);
require __DIR__ . '/campaigns.php';
require __DIR__ . '/providers.php';
require __DIR__ . '/finance.php';
require __DIR__ . '/reports.php';
require __DIR__ . '/admin.php';
