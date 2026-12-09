<!DOCTYPE html>
<html lang="vi">
<head>
    @include('partials.head', ['title' => 'Xác nhận email — WebGIS Sông Hậu', 'description' => 'Nhập mã xác nhận gửi tới email để hoàn tất đăng ký tài khoản WebGIS.'])
    @vite(['resources/css/app.css'])
</head>
<body class="page">
@include('partials.nav')
<div class="auth-split">
    <aside class="auth-aside" aria-hidden="true">
        <p class="eyebrow">WebGIS Sông Hậu</p>
        <p class="auth-claim">Một bước nữa là xong.</p>
    </aside>
    <main class="sheet-page" id="main-content" tabindex="-1">
        <div class="sheet">
            <div class="sheet-body">
                <h1>Xác nhận email</h1>
                <p class="lead">Đã gửi mã 6 số tới <strong>{{ $email }}</strong>. Mã có hiệu lực {{ $minutes }} phút.</p>

                <form method="post" action="/xac-nhan-email" id="verify-form" class="sheet-form">
                    @csrf
                    <label>Mã xác nhận <input type="text" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required autofocus></label>
                    @if (session('status'))
                        <p class="lead" role="status">{{ session('status') }}</p>
                    @endif
                    @if ($errors->any())
                        <p class="field-error" id="verify-error" role="alert">{{ $errors->first() }}</p>
                    @endif
                    <button type="submit" class="btn btn-primary btn-block">Xác nhận</button>
                </form>

                <form method="post" action="/xac-nhan-email/gui-lai" class="sheet-form" style="margin-top:16px">
                    @csrf
                    <button type="submit" class="btn btn-block">Gửi lại mã</button>
                </form>
            </div>
        </div>
    </main>
</div>
</body>
</html>
