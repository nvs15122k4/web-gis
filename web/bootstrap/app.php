<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // /healthz nằm ngoài nhóm middleware web (không phiên/cookie/CSRF) để UptimeRobot gọi nhẹ nhất.
        then: function (): void {
            \Illuminate\Support\Facades\Route::get('/healthz', \App\Http\Controllers\HealthController::class);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Khách chưa đăng nhập vào trang cần quyền thì chuyển tới form đăng nhập (API vẫn trả 401 JSON).
        // Sau proxy/CDN của Vercel: chỉ tin X-Forwarded-Proto (không tin X-Forwarded-For để IP không bị giả).
        $middleware->trustProxies(at: '*', headers: Request::HEADER_X_FORWARDED_PROTO);
        $middleware->redirectGuestsTo('/dang-nhap');
        // Trang /admin gọi API bằng phiên đăng nhập hiện có (cookie + CSRF), không cần token.
        $middleware->statefulApi();
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureIsAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Trang 404 của giao diện chạy qua nhóm middleware web (phiên, cookie) để thanh điều hướng đúng trạng thái
        // đăng nhập; làm ở đây thay vì Route::fallback để URL sai phương thức vẫn trả 405 như thông lệ.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return null;
            }

            return (new \Illuminate\Pipeline\Pipeline(app()))
                ->send($request)
                ->through(array_values(array_filter(
                    app('router')->getMiddlewareGroups()['web'],
                    fn ($m) => $m !== \Illuminate\Routing\Middleware\SubstituteBindings::class, // cần route đã khớp
                )))
                ->then(fn () => response(view('errors.404', ['exception' => $e])->render(), 404, ['Content-Type' => 'text/html; charset=UTF-8']));
        });

        // Thân yêu cầu vượt post_max_size bị chặn trước khi tới controller: vẫn trả thông báo tiếng Việt như controller.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            if ($request->is('api/admin/import')) {
                return response()->json(['message' => \App\Http\Controllers\Api\ImportController::TOO_LARGE], 413);
            }
        });

        // Chưa có CSDL (hoặc CSDL chưa migrate): API trả 503 "đang cập nhật" thay vì lỗi 500,
        // để giao diện vẫn chạy và hiển thị trạng thái rỗng.
        $exceptions->render(function (QueryException|\PDOException $e, Request $request) {
            if ($request->is('api/*')) {
                report($e);

                return response()->json(['message' => 'Dữ liệu đang cập nhật.', 'status' => 'updating'], 503);
            }
        });
    })->create();
