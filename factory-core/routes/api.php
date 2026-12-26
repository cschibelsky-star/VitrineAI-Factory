<?php

use App\Http\Controllers\ViaFactoryMissionController;
use Illuminate\Support\Facades\Route;

Route::get('/via/factory/missions/{mission}', [ViaFactoryMissionController::class, 'show'])
    ->whereNumber('mission');

// Test-only candidate receipt; the controller fails closed outside testing.
Route::post('/devops/factory/candidates', [\App\Http\Controllers\FactoryCodexCandidateController::class, 'store']);
