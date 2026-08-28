<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
Route::post('/signup', ['AuthController', 'signup']);
Route::post('/signin', ['AuthController', 'signin']);

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/signout', ['AuthController', 'signout']);
    Route::get('verify,', ['AuthController', 'verify']);
});

