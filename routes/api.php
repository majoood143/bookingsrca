<?php

use App\Http\Controllers\GateController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

// Hall gates (GateController). All gates of a venue share one IP, hence the high limit.
Route::post('/gate/scan', [GateController::class, 'scan'])->middleware('throttle:600,1')->name('gate.scan');
