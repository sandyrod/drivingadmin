<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\StudentController;
use App\Http\Controllers\InstructorController;
use App\Http\Controllers\InstructorPortalController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\PackageController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\UploadController;

// ---------- Authentication ----------
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1')->name('login.attempt');
});

Route::post('/logout', [LoginController::class, 'logout'])->middleware('auth')->name('logout');

// ---------- ES / EN language switch (also on the login page and "Mis clases") ----------
Route::get('/language/{locale}', [\App\Http\Controllers\LanguageController::class, 'switch'])
    ->whereIn('locale', ['es', 'en'])->name('language.switch');

// ---------- Instructor "Mis clases" (personal link, no login) ----------
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/i/{token}', [InstructorPortalController::class, 'show'])->name('instructor.portal');
    Route::post('/i/{token}/lessons/{lessonId}', [InstructorPortalController::class, 'updateStatus'])
        ->whereNumber('lessonId')->name('instructor.portal.status');
});

// ---------- Public price lists to send to customers (no login) ----------
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/prices/packages', [\App\Http\Controllers\PriceListController::class, 'packages'])->name('prices.packages');
    Route::get('/prices/services', [\App\Http\Controllers\PriceListController::class, 'services'])->name('prices.services');
});

// ---------- Admin panel (requires a logged-in user) ----------
Route::middleware('auth')->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'));

    Route::get('/driving', [StudentController::class, 'index'])->name('dashboard');
    Route::post('/students', [StudentController::class, 'store'])->name('students.store');
    Route::put('/students/{id}/payment', [StudentController::class, 'recordPayment'])->name('students.payment');
    Route::delete('/students/{id}', [StudentController::class, 'destroy'])->name('students.destroy');
    Route::put('/students/{id}', [StudentController::class, 'update'])->name('students.update');
    Route::put('/students/{id}/package', [StudentController::class, 'assignPackage'])->name('students.package');
    Route::post('/students/{id}/charges', [StudentController::class, 'storeCharge'])->name('students.charges.store');
    Route::get('/invoices/{id}', [StudentController::class, 'printAdditionalInvoice'])->name('invoices.show');
    Route::put('/settings/sheet-columns', [\App\Http\Controllers\SettingsController::class, 'updateSheetColumns'])->name('settings.sheet-columns');
    Route::put('/invoices/{id}/void', [StudentController::class, 'voidInvoice'])->name('invoices.void');
    Route::delete('/invoices/{id}', [StudentController::class, 'destroyInvoice'])->name('invoices.destroy');
    Route::get('/students/{id}/invoice', [StudentController::class, 'printInvoice'])->name('students.invoice');
    Route::post('/students/{id}/notes', [StudentController::class, 'storeNote'])->name('students.notes.store');
    Route::delete('/students/{id}/notes/{noteId}', [StudentController::class, 'destroyNote'])->name('students.notes.destroy');

    // Package catalog
    Route::post('/packages', [PackageController::class, 'store'])->name('packages.store');
    Route::put('/packages/{id}', [PackageController::class, 'update'])->name('packages.update');
    Route::put('/packages/{id}/active', [PackageController::class, 'setActive'])->name('packages.active');
    Route::delete('/packages/{id}', [PackageController::class, 'destroy'])->name('packages.destroy');

    // Driving lessons (agenda)
    Route::post('/lessons', [LessonController::class, 'store'])->name('lessons.store');
    Route::put('/lessons/{id}', [LessonController::class, 'update'])->name('lessons.update');
    Route::put('/lessons/{id}/status', [LessonController::class, 'updateStatus'])->name('lessons.status');

    // Student Payments
    Route::post('/payments', [StudentController::class, 'storePayment'])->name('payments.store');
    Route::get('/payments/{id}/receipt', [StudentController::class, 'printReceipt'])->name('payments.receipt');

    Route::post('/instructors', [InstructorController::class, 'store'])->name('instructors.store');
    Route::delete('/instructors/{id}', [InstructorController::class, 'destroy'])->name('instructors.destroy');
    Route::put('/instructors/{id}', [InstructorController::class, 'update'])->name('instructors.update');
    Route::post('/instructors/{id}/portal-link', [InstructorController::class, 'portalLink'])->name('instructors.portal-link');

    Route::post('/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
    Route::delete('/vehicles/{id}', [VehicleController::class, 'destroy'])->name('vehicles.destroy');
    Route::put('/vehicles/{id}', [VehicleController::class, 'update'])->name('vehicles.update');

    Route::post('/reviews', [ReviewController::class, 'store'])->name('reviews.store');
    Route::put('/reviews/{id}/visibility', [ReviewController::class, 'toggleVisibility'])->name('reviews.visibility');

    // Student / instructor photos and licenses (private files)
    Route::get('/uploads/{folder}/{file}', [UploadController::class, 'show'])
        ->where(['folder' => 'students|instructors|licenses', 'file' => '[A-Za-z0-9_\-]+\.(jpe?g|png|gif|webp)'])
        ->name('uploads.show');

    Route::get('/test-design', function () {
        return view('test-design');
    });
});
