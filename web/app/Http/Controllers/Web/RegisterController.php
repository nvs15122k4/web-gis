<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Mail\OtpMail;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password;

/** Đăng ký tài khoản (vai trò viewer, ngang tài khoản người dùng demo) có xác nhận OTP qua email. */
class RegisterController extends Controller
{
    public function create(Request $request): View|RedirectResponse
    {
        return $request->user() ? redirect('/') : view('auth.register');
    }

    public function store(Request $request): RedirectResponse
    {
        // Chuẩn hoá trước khi kiểm tra trùng: Postgres (production) phân biệt hoa thường, MySQL thì không.
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'confirmed', Password::min(8)->letters()->numbers()],
        ], ['email.unique' => 'Email này đã có tài khoản. Hãy đăng nhập.']);

        $email = strtolower($data['email']);
        $existing = PendingRegistration::where('email', $email)->first();
        if ($existing && $existing->sent_at->diffInSeconds(now(), true) < PendingRegistration::RESEND_SECONDS) {
            return back()->withInput($request->only('name', 'email'))
                ->withErrors(['email' => 'Vừa gửi mã cho email này. Chờ ít giây rồi thử lại.']);
        }

        $code = $this->newCode();
        $pending = PendingRegistration::updateOrCreate(['email' => $email], [
            'name' => $data['name'],
            'password' => Hash::make($data['password']),
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(PendingRegistration::TTL_MINUTES),
            'sent_at' => now(),
        ]);

        if (! $this->sendCode($pending, $code)) {
            $pending->delete();

            return back()->withInput($request->only('name', 'email'))
                ->withErrors(['email' => 'Chưa gửi được email xác nhận. Vui lòng thử lại sau.']);
        }

        $request->session()->put('register_email', $email);

        return redirect('/xac-nhan-email');
    }

    public function verifyForm(Request $request): View|RedirectResponse
    {
        $email = $request->session()->get('register_email');
        if (! $email || ! PendingRegistration::where('email', $email)->exists()) {
            return redirect('/dang-ky');
        }

        return view('auth.verify', ['email' => $email, 'minutes' => PendingRegistration::TTL_MINUTES]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $request->validate(['code' => ['required', 'digits:6']], ['code.*' => 'Mã gồm đúng 6 chữ số.']);

        $email = $request->session()->get('register_email');
        $pending = $email ? PendingRegistration::where('email', $email)->first() : null;
        if (! $pending) {
            return redirect('/dang-ky')->withErrors(['email' => 'Phiên đăng ký đã hết. Hãy đăng ký lại.']);
        }

        if ($pending->isExpired() || $pending->attempts >= PendingRegistration::MAX_ATTEMPTS) {
            $pending->delete();
            $request->session()->forget('register_email');

            return redirect('/dang-ky')->withErrors(['email' => 'Mã đã hết hạn hoặc nhập sai quá nhiều lần. Hãy đăng ký lại.']);
        }

        if (! Hash::check($request->input('code'), $pending->code_hash)) {
            $pending->increment('attempts');
            $left = PendingRegistration::MAX_ATTEMPTS - $pending->attempts;

            return back()->withErrors(['code' => $left > 0 ? "Mã không đúng. Còn {$left} lần thử." : 'Nhập sai quá nhiều lần. Hãy đăng ký lại.']);
        }

        $user = DB::transaction(function () use ($pending) {
            // Mật khẩu đã băm bcrypt từ bước đăng ký; cast 'hashed' của User nhận ra và không băm lần hai.
            $user = new User(['name' => $pending->name, 'email' => $pending->email, 'password' => $pending->password, 'role' => 'viewer']);
            $user->email_verified_at = now();
            $user->save();
            $pending->delete();

            return $user;
        });

        $request->session()->forget('register_email');
        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/')->with('status', 'Đăng ký thành công. Chọn một transect rồi bấm ★ để lưu yêu thích.');
    }

    public function resend(Request $request): RedirectResponse
    {
        $email = $request->session()->get('register_email');
        $pending = $email ? PendingRegistration::where('email', $email)->first() : null;
        if (! $pending) {
            return redirect('/dang-ky');
        }

        if ($pending->sent_at->diffInSeconds(now(), true) < PendingRegistration::RESEND_SECONDS) {
            return back()->withErrors(['code' => 'Vừa gửi mã. Chờ ít giây rồi gửi lại.']);
        }

        $code = $this->newCode();
        $pending->update([
            'code_hash' => Hash::make($code),
            'attempts' => 0,
            'expires_at' => now()->addMinutes(PendingRegistration::TTL_MINUTES),
            'sent_at' => now(),
        ]);

        if (! $this->sendCode($pending, $code)) {
            return back()->withErrors(['code' => 'Chưa gửi được email. Vui lòng thử lại sau.']);
        }

        return back()->with('status', 'Đã gửi mã mới.');
    }

    private function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function sendCode(PendingRegistration $pending, string $code): bool
    {
        try {
            Mail::to($pending->email)->send(new OtpMail($code, $pending->name));

            return true;
        } catch (\Throwable $e) {
            Log::error('Gửi OTP thất bại: '.$e->getMessage());

            return false;
        }
    }
}
