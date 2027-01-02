<?php declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Src\Compensation\Controllers\CompensationController;

/*
|--------------------------------------------------------------------------
| Compensation API Routes
|--------------------------------------------------------------------------
|
| Định nghĩa các route API cho module Compensation
| Tất cả routes đều có prefix /api/v1/compensation và middleware auth:api
|
*/

Route::prefix('v1/compensation')
    ->middleware(['auth:sanctum', 'tenant.isolation'])
    ->group(function () {
        
        // Task Compensation CRUD routes
        Route::get('/tasks/{taskId}', [CompensationController::class, 'showTaskCompensation'])
            ->middleware('rbac:compensation.view')
            ->name('compensation.tasks.show');

        // Compensation workflow routes
        Route::post('/preview', [CompensationController::class, 'previewCompensation'])
            ->middleware('rbac:compensation.preview')
            ->name('compensation.preview');

        // Statistics and reporting routes
        Route::get('/stats/{projectId}', [CompensationController::class, 'stats'])
            ->middleware('rbac:compensation.stats')
            ->name('compensation.stats');
            
    });
