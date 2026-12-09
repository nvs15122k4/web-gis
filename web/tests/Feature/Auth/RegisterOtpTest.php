<?php

namespace Tests\Feature\Auth;

use App\Mail\OtpMail;
use App\Models\PendingRegistration;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RegisterOtpTest extends TestCase
{
    private const EMAIL = 'moi@webgis.test';

    private function register(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->post('/dang-ky', array_merge([
            'name' => 'Người Mới', 'email' => self::EMAIL,
            'password' => 'matkhau123', 'password_confirmation' => 'matkhau123',
        ], $over));
    }

    private function capturedCode(): string
    {
        $code = null;
        Mail::assertSent(OtpMail::class, function (OtpMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    public function test_register_sends_six_digit_otp_and_stores_only_hash(): void
    {
        Mail::fake();
        $this->register()->assertRedirect('/xac-nhan-email');

        $code = $this->capturedCode();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $p = PendingRegistration::where('email', self::EMAIL)->firstOrFail();
        $this->assertNotSame($code, $p->code_hash);
        $this->assertTrue(Hash::check($code, $p->code_hash));
        $this->assertNotSame('matkhau123', $p->password);
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_correct_code_creates_viewer_logs_in_and_password_works(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedCode();

        $this->post('/xac-nhan-email', ['code' => $code])->assertRedirect('/');

        $u = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertSame('viewer', $u->role);
        $this->assertNotNull($u->email_verified_at);
        $this->assertTrue(Hash::check('matkhau123', $u->password));
        $this->assertAuthenticatedAs($u);
        $this->assertDatabaseMissing('pending_registrations', ['email' => self::EMAIL]);
        $this->get('/bao-cao')->assertForbidden();
    }

    public function test_wrong_code_counts_attempts_then_locks(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < PendingRegistration::MAX_ATTEMPTS; $i++) {
            $this->post('/xac-nhan-email', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        // Đúng mã nhưng đã quá số lần thử: bị huỷ, phải đăng ký lại.
        $this->post('/xac-nhan-email', ['code' => $code])->assertRedirect('/dang-ky');
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('pending_registrations', ['email' => self::EMAIL]);
    }

    public function test_expired_code_is_rejected(): void
    {
        Mail::fake();
        $this->register();
        $code = $this->capturedCode();
        PendingRegistration::where('email', self::EMAIL)->update(['expires_at' => now()->subMinute()]);

        $this->post('/xac-nhan-email', ['code' => $code])->assertRedirect('/dang-ky');
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    public function test_resend_is_throttled_then_issues_new_code(): void
    {
        Mail::fake();
        $this->register();
        $this->post('/xac-nhan-email/gui-lai')->assertSessionHasErrors('code');

        PendingRegistration::where('email', self::EMAIL)->update(['sent_at' => now()->subMinutes(2)]);
        $this->post('/xac-nhan-email/gui-lai')->assertSessionHas('status');
        Mail::assertSent(OtpMail::class, 2);
    }

    public static function badInputs(): array
    {
        return [
            'mật khẩu ngắn' => [['password' => 'a1', 'password_confirmation' => 'a1'], 'password'],
            'mật khẩu không có số' => [['password' => 'chiconchu', 'password_confirmation' => 'chiconchu'], 'password'],
            'xác nhận không khớp' => [['password_confirmation' => 'khac12345'], 'password'],
            'email sai' => [['email' => 'khong-phai-email'], 'email'],
            'thiếu tên' => [['name' => ''], 'name'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badInputs')]
    public function test_invalid_input_is_rejected_without_mail(array $over, string $field): void
    {
        Mail::fake();
        $this->register($over)->assertSessionHasErrors($field);
        Mail::assertNothingSent();
    }

    public function test_existing_email_is_rejected(): void
    {
        Mail::fake();
        User::create(['name' => 'A', 'email' => self::EMAIL, 'password' => 'password', 'role' => 'viewer']);
        $this->register()->assertSessionHasErrors('email');
        Mail::assertNothingSent();
    }

    public function test_email_is_compared_case_insensitively(): void
    {
        Mail::fake();
        User::create(['name' => 'A', 'email' => self::EMAIL, 'password' => 'password', 'role' => 'viewer']);
        $this->register(['email' => strtoupper(self::EMAIL)])->assertSessionHasErrors('email');
        Mail::assertNothingSent();
    }

    public function test_mail_failure_leaves_no_pending_row(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));
        $this->register()->assertSessionHasErrors('email');
        $this->assertDatabaseMissing('pending_registrations', ['email' => self::EMAIL]);
    }

    public function test_verify_form_without_session_redirects_to_register(): void
    {
        $this->get('/xac-nhan-email')->assertRedirect('/dang-ky');
        $this->get('/dang-ky')->assertOk()->assertSee('Gửi mã xác nhận');
    }
}
