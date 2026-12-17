<?php

declare(strict_types=1);

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DigitalOffice\DecisionReviewController;
use Illuminate\Support\Facades\Route;

// The controller dispatches athlete/guardian versus administrative dashboards.
// Do not add module.access:inicio: it would reject personal-dashboard users first.
Route::get('/dashboard', [DashboardController::class, 'index'])
    ->name('dashboard');

Route::post('/dashboard/gabinete-digital/triagem', [DecisionReviewController::class, '__invoke'])
    ->name('digital-office.decisions.review');
