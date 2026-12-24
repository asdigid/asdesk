<?php
use App\Http\Controllers\ClientFileToolsController;
use App\Http\Middleware\RespectPanelMaintenance;
use Illuminate\Support\Facades\Route;
Route::prefix('client/file-tools')->name('client.file-tools.')->middleware(['auth','auth.session',RespectPanelMaintenance::class])->group(function (): void {
    Route::get('{page}',[ClientFileToolsController::class,'index'])->whereIn('page',['lock','scan','ftp','logs','repair'])->name('index');
    Route::get('{page}/data',[ClientFileToolsController::class,'data'])->whereIn('page',['lock','scan','ftp','logs','repair'])->middleware('throttle:60,1')->name('data');
    Route::post('{page}/data',[ClientFileToolsController::class,'data'])->whereIn('page',['lock','scan','ftp','logs','repair'])->middleware('throttle:12,1')->name('store');
});
