<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Mục yêu thích kèm ghi chú riêng của người dùng. Lưu mã transect (không khoá ngoại) vì transects nằm ở CSDL không gian và được nhập lại theo mã. */
    public function up(): void
    {
        Schema::create('user_bookmarks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('transect_code', 40);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'transect_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_bookmarks');
    }
};
