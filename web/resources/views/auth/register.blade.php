<!DOCTYPE html>
<html lang="vi">
<head>
    @include('partials.head', ['title' => 'Đăng ký — WebGIS Sông Hậu', 'description' => 'Tạo tài khoản WebGIS giám sát biến động bờ sông Hậu để lưu transect yêu thích và ghi chú.'])
    @vite(['resources/css/app.css'])
</head>
<body class="page">
@include('partials.nav')
<div class="auth-split">
    <aside class="auth-aside" aria-hidden="true">
        <p class="eyebrow">WebGIS Sông Hậu</p>
        <p class="auth-claim">Lưu lại đoạn bờ bạn quan tâm.</p>
        <p class="auth-sub">Tài khoản người dùng cho phép đánh dấu transect yêu thích và ghi chú riêng.</p>
    </aside>
    <main class="sheet-page" id="main-content" tabindex="-1">
        <div class="sheet">
            <div class="sheet-body">
                <h1>Đăng ký</h1>
                <p class="lead">Mã xác nhận 6 số sẽ được gửi tới email của bạn.</p>

                <form method="post" action="/dang-ky" id="register-form" class="sheet-form">
                    @csrf
                    <label>Họ tên <input type="text" name="name" value="{{ old('name') }}" autocomplete="name" maxlength="100" required></label>
                    <label>Email <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required></label>
                    <label>Mật khẩu <input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
                    <label>Nhập lại mật khẩu <input type="password" name="password_confirmation" autocomplete="new-password" minlength="8" required></label>
                    @if ($errors->any())
                        <p class="field-error" id="register-error" role="alert">{{ $errors->first() }}</p>
                    @endif
                    <button type="submit" class="btn btn-primary btn-block">Gửi mã xác nhận</button>
                </form>

                <ol class="sheet-notes" aria-label="Ghi chú">
                    <li>Mật khẩu tối thiểu 8 ký tự, gồm chữ và số.</li>
                    <li>Mã có hiệu lực 10 phút; nhập sai 5 lần phải đăng ký lại.</li>
                    <li>Đã có tài khoản? <a href="/dang-nhap">Đăng nhập</a>.</li>
                </ol>
            </div>
        </div>
    </main>
</div>
</body>
</html>
