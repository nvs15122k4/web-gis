<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['name', 'email', 'password', 'code_hash', 'attempts', 'expires_at', 'sent_at'])]
#[Hidden(['password', 'code_hash'])]
class PendingRegistration extends Model
{
    /** Số lần nhập sai OTP tối đa; quá số này phải đăng ký lại. */
    public const MAX_ATTEMPTS = 5;

    /** OTP hết hạn sau số phút này. */
    public const TTL_MINUTES = 10;

    /** Giãn cách tối thiểu (giây) giữa hai lần gửi mã. */
    public const RESEND_SECONDS = 60;

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
