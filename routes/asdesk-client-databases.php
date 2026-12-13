<?php

use App\Http\Controllers\ClientDatabaseController;
use App\Http\Controllers\ClientDatabaseToolsController;
use App\Http\Controllers\ClientToolWorkspaceController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;

Route::get('client/databases/tools/authorize', [ClientDatabaseToolsController::class, 'authorizePhpMyAdmin'])
    ->middleware('auth.session')->name('client.databases.tools.authorize');

Route::prefix('client/databases')->name('client.databases.')->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->group(function (): void {
    Route::get('/', [ClientDatabaseController::class, 'index'])->middleware('throttle:90,1,client-database-list')->name('index');
    Route::get('tools', [ClientDatabaseController::class, 'index'])->name('tools');
    Route::post('mysql', [ClientDatabaseController::class, 'storeMysql'])->middleware('throttle:10,1,client-mysql-operation')->name('mysql');
    Route::post('engine', [ClientDatabaseController::class, 'storeEngine'])->middleware('throttle:60,1,client-database-operation')->name('engine');
    Route::get('operations/{id}', [ClientDatabaseController::class, 'progress'])->whereNumber('id')->middleware('throttle:60,1,client-database-progress')->name('progress');
});

Route::get('client/databases/tools/workspace/{engine}/authorize', [ClientToolWorkspaceController::class, 'authorizeWorkspace'])
    ->whereIn('engine', ['postgresql', 'mongodb'])->middleware('auth.session')->name('client.databases.workspace.authorize');
Route::get('client/databases/tools/workspace/{engine}/launch', [ClientToolWorkspaceController::class, 'launch'])
    ->whereIn('engine', ['postgresql', 'mongodb'])->middleware(['auth', 'auth.session', RespectPanelMaintenance::class])->name('client.databases.workspace.launch');
Route::post('client/databases/tools/workspace/{engine}/prepare', [ClientToolWorkspaceController::class, 'prepare'])
    ->whereIn('engine', ['postgresql', 'mongodb'])->middleware(['auth', 'auth.session', RespectPanelMaintenance::class, 'throttle:60,1,client-tool-prepare'])->name('client.databases.workspace.prepare');
