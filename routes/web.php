<?php

use App\Http\Controllers\CompareController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\RunController;
use App\Http\Controllers\StatusController;
use Illuminate\Support\Facades\Route;

// A local tool: the run pages start shell processes, so never expose this publicly.
Route::get('/', DashboardController::class)->name('dashboard');
Route::get('/compare', CompareController::class)->name('compare');
Route::get('/status', StatusController::class)->name('status');
Route::get('/runs', [RunController::class, 'index'])->name('runs.index');
Route::get('/runs/new', [RunController::class, 'create'])->name('runs.create');
Route::post('/runs', [RunController::class, 'store'])->name('runs.store');
Route::get('/runs/{run}', [RunController::class, 'show'])->name('runs.show');
Route::get('/runs/{run}/poll', [RunController::class, 'poll'])->name('runs.poll');
Route::post('/runs/{run}/cancel', [RunController::class, 'cancel'])->name('runs.cancel');
Route::delete('/runs/{run}', [RunController::class, 'destroy'])->name('runs.destroy');
