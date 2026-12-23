<?php

use App\Http\Controllers\MapController;
use App\Http\Controllers\Web\BookmarkController;
use App\Http\Controllers\Web\RegisterController;
use App\Http\Controllers\Web\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/', [MapController::class, 'index']);
Route::get('/gioi-thieu', [MapController::class, 'about']);
Route::get('/quy-trinh-qgis', [MapController::class, 'workflow']);
Route::get('/huong-dan', [MapController::class, 'guide']);
// Quản trị: khách -> chuyển tới /dang-nhap; không phải admin -> 403.
Route::get('/admin', [MapController::class, 'admin'])->middleware(['auth', 'admin']);

Route::get('/dang-nhap', [SessionController::class, 'create'])->name('login');
Route::post('/dang-nhap', [SessionController::class, 'store']);
Route::post('/dang-xuat', [SessionController::class, 'destroy'])->middleware('auth');

// Báo cáo nội bộ: khách -> chuyển tới /dang-nhap; không phải admin -> 403.
Route::get('/bao-cao', [MapController::class, 'report'])->middleware(['auth', 'admin']);


// Đăng ký có xác nhận OTP qua email (giới hạn tần suất theo IP).
Route::middleware('guest')->group(function () {
    Route::get('/dang-ky', [RegisterController::class, 'create']);
    Route::post('/dang-ky', [RegisterController::class, 'store'])->middleware('throttle:10,10');
});
Route::get('/xac-nhan-email', [RegisterController::class, 'verifyForm']);
Route::post('/xac-nhan-email', [RegisterController::class, 'verify'])->middleware('throttle:20,10');
Route::post('/xac-nhan-email/gui-lai', [RegisterController::class, 'resend'])->middleware('throttle:5,10');

// Trang bản đồ hỏi cho cả khách: khách nhận codes = null (200), không phải 401.
Route::get('/yeu-thich/ma', [BookmarkController::class, 'codes']);

// Yêu thích và ghi chú riêng: cần đăng nhập, mỗi người chỉ thấy mục của mình.
Route::middleware('auth')->group(function () {
    Route::get('/yeu-thich', [BookmarkController::class, 'index']);
    Route::delete('/yeu-thich/ma/{code}', [BookmarkController::class, 'destroyByCode'])->where('code', '[A-Za-z0-9_-]+');
    Route::post('/yeu-thich', [BookmarkController::class, 'store']);
    Route::delete('/yeu-thich/{bookmark}', [BookmarkController::class, 'destroy'])->whereNumber('bookmark');
});
