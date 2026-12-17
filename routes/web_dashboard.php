<?php

declare(strict_types=1);

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DigitalOffice\AiSimulationController;
use App\Http\Controllers\DigitalOffice\DecisionReviewController;
use App\Http\Controllers\DigitalOffice\ObservationController;
use App\Http\Controllers\DigitalOffice\ObservationScheduleController;
use Illuminate\Support\Facades\Route;

// The controller dispatches athlete/guardian versus administrative dashboards.
// Do not add module.access:inicio: it would reject personal-dashboard users first.
Route::get('/dashboard', [DashboardController::class, 'index'])
    ->name('dashboard');

Route::post('/dashboard/gabinete-digital/triagem', [DecisionReviewController::class, '__invoke'])
    ->name('digital-office.decisions.review');

Route::post('/dashboard/gabinete-digital/observar', [ObservationController::class, '__invoke'])
    ->middleware('throttle:2,1')
    ->name('digital-office.observations.run');

Route::post('/dashboard/gabinete-digital/simular', [AiSimulationController::class, '__invoke'])
    ->middleware('throttle:6,1')
    ->name('digital-office.simulations.run');

Route::post('/dashboard/gabinete-digital/agendamento', [ObservationScheduleController::class, '__invoke'])
    ->name('digital-office.schedule.update');
