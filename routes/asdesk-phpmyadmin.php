<?php

use App\Http\Controllers\PhpMyAdminController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('admin/phpmyadmin/authorize', [PhpMyAdminController::class, 'authorizeGateway'])->name('admin.phpmyadmin.authorize');
Route::get('admin/phpmyadmin', [PhpMyAdminController::class, 'index'])->middleware(['auth', 'can:accessAdmin,'.User::class])->name('admin.phpmyadmin.index');
