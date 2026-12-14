<?php

declare(strict_types=1);

use App\Http\Controllers\EventosController;
use Illuminate\Support\Facades\Route;

Route::resource('eventos', EventosController::class)
    ->middleware('module.access:eventos')
    ->middlewareFor(['index'], 'permission.access:eventos.calendario,view')
    ->middlewareFor(['store', 'update'], 'permission.access:eventos.calendario,edit')
    ->middlewareFor(['destroy'], 'permission.access:eventos.calendario,delete')
    ->only(['index', 'store', 'update', 'destroy']);

// Event participant management routes
Route::post('eventos/{event}/participantes', [EventosController::class, 'addParticipant'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.convocatorias,edit'])
    ->name('eventos.participantes.add');
Route::delete('eventos/{event}/participantes/{user}', [EventosController::class, 'removeParticipant'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.convocatorias,delete'])
    ->name('eventos.participantes.remove');
Route::put('eventos/{event}/participantes/{user}', [EventosController::class, 'updateParticipantStatus'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.convocatorias,edit'])
    ->name('eventos.participantes.update');
Route::get('eventos-stats', [EventosController::class, 'stats'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.resultados,view'])
    ->name('eventos.stats');

Route::get('eventos/{event}/tarefas', [\App\Http\Controllers\EventWorkController::class, 'index'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.tarefas.index');
Route::post('eventos/{event}/tarefas', [\App\Http\Controllers\EventWorkController::class, 'store'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.tarefas.store');

Route::get('eventos/{event}/externos', [\App\Http\Controllers\ExternalEntryController::class, 'index'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.externos.index');
Route::post('eventos/{event}/externos', [\App\Http\Controllers\ExternalEntryController::class, 'store'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.externos.store');
Route::get('eventos/{event}/documentos-externos', [\App\Http\Controllers\EventDocumentController::class, 'index'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.documentos-externos.index');
Route::post('eventos/{event}/documentos-externos', [\App\Http\Controllers\EventDocumentController::class, 'store'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.documentos-externos.store');

Route::get('eventos/{event}/financeiro-externo', [\App\Http\Controllers\ExternalEntryFinanceController::class, 'index'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.financeiro-externo.index');
Route::post('eventos/{event}/financeiro-externo', [\App\Http\Controllers\ExternalEntryFinanceController::class, 'store'])
    ->middleware(['module.access:eventos', 'permission.access:eventos.calendario,edit'])->name('eventos.financeiro-externo.store');
