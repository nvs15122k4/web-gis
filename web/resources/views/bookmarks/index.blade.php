<!DOCTYPE html>
<html lang="vi">
<head>
    @include('partials.head', ['title' => 'Yêu thích và ghi chú — WebGIS Sông Hậu', 'description' => 'Transect yêu thích và ghi chú riêng của bạn.'])
    @vite(['resources/css/app.css'])
</head>
<body class="page">
@include('partials.nav')
<main class="sheet-page" id="main-content" tabindex="-1">
    <div class="sheet sheet--single">
        <div class="sheet-body">
            <h1>Yêu thích và ghi chú</h1>
            <p class="lead">Chỉ bạn xem được danh sách này. Để lưu nhanh, mở <a href="/">bản đồ</a>, chọn một transect rồi bấm ★.</p>

            @if (session('status'))
                <p class="lead" role="status">{{ session('status') }}</p>
            @endif

            <form method="post" action="/yeu-thich" class="sheet-form" id="bookmark-form">
                @csrf
                <label>Mã transect <input type="text" name="transect_code" value="{{ old('transect_code') }}" maxlength="40" required placeholder="vd. T05"></label>
                <label>Ghi chú <textarea name="note" rows="3" maxlength="1000">{{ old('note') }}</textarea></label>
                @if ($errors->any())
                    <p class="field-error" role="alert">{{ $errors->first() }}</p>
                @endif
                <button type="submit" class="btn btn-primary btn-block">Lưu</button>
            </form>

            <ul class="bookmark-list" style="list-style:none;padding:0;margin-top:32px;display:grid;gap:12px">
                @forelse ($bookmarks as $b)
                    <li>
                        <strong>{{ $b->transect_code }}</strong>
                        @if (isset($transectIds[$b->transect_code]))<a href="/#t={{ $transectIds[$b->transect_code] }}">Xem trên bản đồ</a>@endif
                        @if ($b->note)<p>{{ $b->note }}</p>@endif
                        <form method="post" action="/yeu-thich/{{ $b->id }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn">Xoá</button>
                        </form>
                    </li>
                @empty
                    <li>Chưa có mục nào. Mở bản đồ, chọn một transect rồi bấm ★ để lưu.</li>
                @endforelse
            </ul>

            @if ($bookmarks->hasMorePages())
                <p><a href="{{ $bookmarks->nextPageUrl() }}">Xem thêm</a></p>
            @endif
        </div>
    </div>
</main>
</body>
</html>
