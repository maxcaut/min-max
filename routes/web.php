<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\GameController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'game');
Route::view('/stanza/{code}', 'game')->where('code', '[A-Z0-9]{6}');
Route::middleware('throttle:30,1')->group(function () {
    Route::post('/api/rooms/matchmaking', [GameController::class, 'matchmake']);
    Route::post('/api/rooms', [GameController::class, 'create']);
    Route::post('/api/rooms/{code}/join', [GameController::class, 'join']);
});
Route::middleware('throttle:120,1')->group(function () {
    Route::get('/api/rooms/{code}', [GameController::class, 'state']);
    Route::post('/api/rooms/{code}/action', [GameController::class, 'action']);
    Route::post('/api/rooms/{code}/declare', [GameController::class, 'declare']);
    Route::post('/api/rooms/{code}/bet', [GameController::class, 'bet']);
    Route::post('/api/rooms/{code}/leave', [GameController::class, 'leave']);
});

Route::get('/admin', [AdminController::class, 'index']);
Route::post('/admin/login', [AdminController::class, 'login'])->middleware('throttle:5,1');
Route::post('/admin/logout', [AdminController::class, 'logout']);
