<?php
use Illuminate\Support\Facades\Route;
Route::get('/', fn () => response()->json(['service' => 'upstream-challenge', 'horizon' => url('/horizon')]));
