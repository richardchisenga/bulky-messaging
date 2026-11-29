<?php
/** @var App\Core\Router $r */
$rp=['auth'=>true,'perm'=>'campaigns.view'];
$r->get('/reports','ReportsController@index',$rp);
$r->get('/notifications','NotificationController@index',['auth'=>true]);
$r->post('/notifications/read/{id}','NotificationController@read',['auth'=>true]);
$r->post('/notifications/read-all','NotificationController@readAll',['auth'=>true]);
