<?php

use App\Http\Controllers\MongoadminGatewayController;
use Illuminate\Support\Facades\Route;

Route::get('admin/mongoadmin-authorize', [MongoadminGatewayController::class, 'authorizeGateway'])
    ->defaults('scope', 'admin')->middleware('auth.session')->name('admin.mongoadmin.authorize');
Route::get('client/mongoadmin-authorize', [MongoadminGatewayController::class, 'authorizeGateway'])
    ->defaults('scope', 'kerja')->middleware('auth.session')->name('client.mongoadmin.authorize');
