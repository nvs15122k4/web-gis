<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Transect;
use App\Models\UserBookmark;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Mục yêu thích và ghi chú riêng của người dùng đã đăng nhập (mỗi người chỉ thấy của mình). */
class BookmarkController extends Controller
{
    public function index(Request $request): View
    {
        return view('bookmarks.index', [
            'bookmarks' => $request->user()->bookmarks()->orderByDesc('id')->cursorPaginate(20),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'transect_code' => ['required', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $code = trim($data['transect_code']);

        if (! Transect::where('transect_code', $code)->exists()) {
            return back()->withInput()->withErrors(['transect_code' => 'Không có transect với mã này.']);
        }

        $request->user()->bookmarks()->updateOrCreate(['transect_code' => $code], ['note' => $data['note'] ?? null]);

        return redirect('/yeu-thich')->with('status', "Đã lưu {$code}.");
    }

    public function destroy(Request $request, UserBookmark $bookmark): RedirectResponse
    {
        abort_unless($bookmark->user_id === $request->user()->id, 404);
        $bookmark->delete();

        return redirect('/yeu-thich')->with('status', 'Đã xoá mục yêu thích.');
    }
}
