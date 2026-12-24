<?php

namespace App\Services;

/** Một lần nhập khác đang giữ khoá: chưa có câu ghi nào được chạy. */
class ImportBusyException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Đang có một lần nhập dữ liệu khác chạy. Hãy thử lại sau ít phút.');
    }
}
