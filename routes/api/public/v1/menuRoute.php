<?php

use App\Http\Controllers\Api\V1\Menu\CategoryController;
use Illuminate\Support\Facades\Route;


Route::group(['prefix' => 'menu'], function () {
    Route::get('', [CategoryController::class, 'getMenu']);
    Route::post('guest-wifi/copied', [CategoryController::class, 'recordGuestWifiCopy'])->middleware('throttle:120,1');
});
