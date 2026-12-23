<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Transect;
use App\Models\UserBookmark;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Mục yêu thích và ghi chú riêng của người dùng đã đăng nhập (mỗi người chỉ thấy của mình). */
class BookmarkController extends Controller
{
    public function index(Request $request): View
    {
        $bookmarks = $request->user()->bookmarks()->orderByDesc('id')->cursorPaginate(20);
        $ids = Transect::whereIn('transect_code', $bookmarks->pluck('transect_code'))->pluck('id', 'transect_code');

        return view('bookmarks.index', ['bookmarks' => $bookmarks, 'transectIds' => $ids]);
    }

    /** Mã transect đã lưu của người dùng + CSRF token mới (trang bản đồ có thể được cache nên không nhúng token vào HTML). Khách: cả hai đều null. */
    public function codes(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'codes' => $user?->bookmarks()->pluck('transect_code'),
            'token' => $user ? csrf_token() : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function destroyByCode(Request $request, string $code): JsonResponse
    {
        $request->user()->bookmarks()->where('transect_code', $code)->delete();

        return response()->json(['saved' => false]);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'transect_code' => ['required', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $code = trim($data['transect_code']);

        if (! Transect::where('transect_code', $code)->exists()) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Không có transect với mã này.'], 422);
            }

            return back()->withInput()->withErrors(['transect_code' => 'Không có transect với mã này.']);
        }

        $request->user()->bookmarks()->updateOrCreate(['transect_code' => $code], ['note' => $data['note'] ?? null]);

        if ($request->wantsJson()) {
            return response()->json(['saved' => true]);
        }

        return redirect('/yeu-thich')->with('status', "Đã lưu {$code}.");
    }

    public function destroy(Request $request, UserBookmark $bookmark): RedirectResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $bookmark->delete();

        return redirect('/yeu-thich')->with('status', 'Đã xoá mục yêu thích.');
    }
}
