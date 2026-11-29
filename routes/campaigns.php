<?php
/** @var App\Core\Router $r */
$cv = ['auth' => true, 'perm' => 'campaigns.view'];
$cc = ['auth' => true, 'perm' => 'campaigns.create'];
$cl = ['auth' => true, 'perm' => 'campaigns.launch'];
$r->get('/campaigns', 'CampaignController@index', $cv);
$r->get('/campaigns/new', 'CampaignController@form', $cc);
$r->post('/campaigns', 'CampaignController@store', $cc);
$r->get('/scheduled', 'CampaignController@scheduled', $cv);
$r->get('/messages', 'MessageController@history', $cv);
$r->get('/campaigns/{id}', 'CampaignController@view', $cv);
$r->get('/campaigns/{id}/edit', 'CampaignController@edit', $cc);
$r->get('/campaigns/{id}/recipients', 'CampaignController@recipients', $cv);
$r->get('/campaigns/{id}/report', 'CampaignController@report', $cv);
$r->post('/campaigns/{id}/launch', 'CampaignController@launch', $cl);
$r->post('/campaigns/{id}/pause', 'CampaignController@pause', $cl);
$r->post('/campaigns/{id}/resume', 'CampaignController@resume', $cl);
$r->post('/campaigns/{id}/cancel', 'CampaignController@cancel', $cl);
$r->post('/campaigns/{id}/duplicate', 'CampaignController@duplicate', $cc);
$r->post('/campaigns/{id}/delete', 'CampaignController@destroy', $cc);
$r->post('/campaigns/{id}', 'CampaignController@update', $cc);
