<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;


/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. All
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});

// Публичный POST /api/driver/status удалён (аудит пром-безопасности):
// стоял вне sanctum-группы и позволял гостю менять статус самосвала.
// Веб-версия — защищённый POST /driver/status (auth + roles:driver).

