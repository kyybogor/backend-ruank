<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DesignBuildController;
use App\Http\Controllers\Api\DesignerController;
use App\Http\Controllers\Api\DetailProyekController;
use App\Http\Controllers\Api\ForgotPasswordController;
use App\Http\Controllers\Api\ProyekController;
use App\Http\Controllers\Api\RegisterBrandController;
use App\Http\Controllers\Api\RegisterClientController;
use App\Http\Controllers\Api\RegisterDesignerController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [AuthController::class, 'health']);
Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout']);
Route::get('/user/{userId}', [AuthController::class, 'profile'])->whereNumber('userId');

Route::prefix('forgot-password')->group(function (): void {
    Route::post('/send-otp', [ForgotPasswordController::class, 'sendOtp']);
    Route::post('/verify-otp', [ForgotPasswordController::class, 'verifyOtp']);
    Route::post('/reset-password', [ForgotPasswordController::class, 'resetPassword']);
});

Route::prefix('register/client')->group(function (): void {
    Route::get('/locations', [RegisterClientController::class, 'locations']);
    Route::get('/check-email', [RegisterClientController::class, 'checkEmail']);
    Route::post('/', [RegisterClientController::class, 'register']);
    Route::post('/verify-otp', [RegisterClientController::class, 'verifyOtp']);
    Route::post('/resend-otp', [RegisterClientController::class, 'resendOtp']);
});

Route::prefix('register/designer')->group(function (): void {
    Route::get('/options', [RegisterDesignerController::class, 'options']);
    Route::get('/check-email', [RegisterDesignerController::class, 'checkEmail']);
    Route::post('/gaya-desain', [RegisterDesignerController::class, 'addGayaDesain']);
    Route::post('/', [RegisterDesignerController::class, 'register']);
    Route::get('/status', [RegisterDesignerController::class, 'status']);
});

Route::prefix('register/brand')->group(function (): void {
    Route::get('/check-email', [RegisterBrandController::class, 'checkEmail']);
    Route::post('/', [RegisterBrandController::class, 'register']);
    Route::get('/status', [RegisterBrandController::class, 'status']);
});

Route::prefix('design-build')->group(function (): void {
    Route::get('/home', [DesignBuildController::class, 'home']);
});

Route::get('/proyek', [ProyekController::class, 'index']);
Route::get('/proyek/{id}', [DetailProyekController::class, 'show'])->whereNumber('id');
Route::get('/designer', [DesignerController::class, 'index']);
