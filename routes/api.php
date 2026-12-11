<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\MarketingTemplateController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\TemplateController;
use Illuminate\Support\Facades\Route;

// API per i gestionali dei ristoranti: ognuno con la sua chiave (Bearer).
Route::prefix('v1')->middleware('tenant')->group(function () {
    Route::post('messages', [MessageController::class, 'store'])->name('api.v1.messages.store');
    Route::get('account', [AccountController::class, 'show'])->name('api.v1.account.show');
    Route::post('onboarding-links', [AccountController::class, 'onboardingLink'])->name('api.v1.onboarding-links.store');
    Route::get('templates', [TemplateController::class, 'index'])->name('api.v1.templates.index');
    Route::post('templates', [TemplateController::class, 'store'])->name('api.v1.templates.store');
    Route::get('marketing-templates', [MarketingTemplateController::class, 'index'])->name('api.v1.marketing-templates.index');
    Route::post('marketing-templates', [MarketingTemplateController::class, 'store'])->name('api.v1.marketing-templates.store');
    Route::delete('marketing-templates/{name}', [MarketingTemplateController::class, 'destroy'])->name('api.v1.marketing-templates.destroy');
});
