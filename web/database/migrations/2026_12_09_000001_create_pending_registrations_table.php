<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Đăng ký chờ xác nhận OTP: chỉ khi nhập đúng mã mới tạo dòng trong users. Lưu CSDL vì Vercel không giữ cache/file giữa các lần gọi. */
    public function up(): void
    {
        Schema::create('pending_registrations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password'); // đã băm bcrypt
            $table->string('code_hash'); // OTP đã băm, không lưu mã thô
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('sent_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pending_registrations');
    }
};
