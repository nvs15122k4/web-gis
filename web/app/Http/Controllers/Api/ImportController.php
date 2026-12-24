<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Services\GeoJsonLayerValidator;
use App\Services\ImportBusyException;
use App\Services\PipelineImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ImportController extends Controller
{
    /** Tổng dung lượng các file; phải dưới mức 4.5 MB mà Vercel chặn thân yêu cầu. */
    public const MAX_BYTES = 4 * 1024 * 1024;

    public const TOO_LARGE = 'Tổng dung lượng các file vượt quá 4 MB. Hãy nhập từng lớp riêng hoặc giảm số chữ số thập phân của toạ độ khi xuất.';

    /** POST /api/admin/import — chỉ admin. dry_run=1: chạy thử rồi rollback; dry_run=0: ghi thật. */
    public function store(Request $request, GeoJsonLayerValidator $validator, PipelineImporter $importer): JsonResponse
    {
        $dryRun = $request->input('dry_run');
        if (! in_array($dryRun, ['0', '1', 0, 1], true)) {
            return $this->invalid(['dry_run' => ['Cần chọn rõ dry_run: "1" (chỉ kiểm tra) hoặc "0" (ghi vào cơ sở dữ liệu).']]);
        }
        $dryRun = (bool) $dryRun;

        $files = $errors = [];
        $total = 0;
        foreach (PipelineImporter::LAYERS as $layer) {
            $file = $request->file($layer);
            if ($file === null && $request->input($layer) === null) {
                continue;
            }
            if (! $file instanceof UploadedFile) {
                $errors[$layer] = ["{$layer}: cần đúng một file .geojson hoặc .json."];

                continue;
            }
            // File vượt mức của PHP mà mức đó không thấp hơn 4 MB thì chắc chắn vượt giới hạn chung.
            if ($file->getError() === UPLOAD_ERR_INI_SIZE && UploadedFile::getMaxFilesize() >= self::MAX_BYTES) {
                return $this->tooLarge();
            }
            $total += $file->isValid() ? $file->getSize() : 0;
            if ($e = $this->uploadError($file)) {
                $errors[$layer] = [$this->name($file).': '.$e];
            }
            $files[$layer] = $file;
        }
        if ($total > self::MAX_BYTES) {
            return $this->tooLarge();
        }
        if (! $files && ! $errors) {
            $errors['files'] = ['Cần chọn ít nhất một file GeoJSON.'];
        }

        try {
            $layers = [];
            foreach (array_diff_key($files, $errors) as $layer => $file) {
                $result = $validator->validate($layer, $file->getContent(), $this->name($file));
                if ($result['errors']) {
                    $errors[$layer] = $result['errors'];
                }
                $layers[$layer] = $result['features'];
            }
            if (isset($files['transects']) && ! isset($files['baseline']) && ! DB::connection('pgsql')->table('baseline')->exists()) {
                $errors['transects'][] = $this->name($files['transects']).': cơ sở dữ liệu chưa có đường cơ sở (baseline); hãy tải kèm file baseline.';
            }
            if ($errors) {
                return $this->invalid($errors);
            }

            $counts = $importer->import($layers, $dryRun);
        } catch (ImportBusyException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Nhập dữ liệu thất bại, không có thay đổi nào được ghi.'], 500);
        }

        $removed = $counts['distances_removed'];
        unset($counts['distances_removed']);
        if (! $dryRun) {
            $this->afterImport($request, array_intersect_key($counts, $layers));
        }

        return response()->json([
            'dry_run' => $dryRun,
            'counts' => $counts,
            'distances_removed' => $removed,
            'message' => $dryRun
                ? 'Dữ liệu hợp lệ. Đây là lần kiểm tra, chưa ghi gì vào cơ sở dữ liệu.'
                : 'Đã nhập dữ liệu. Bản đồ công khai có thể mất vài phút để cập nhật.',
        ]);
    }

    /** Dữ liệu đã commit: lỗi ở bước này chỉ ghi nhận, không được báo là nhập thất bại. */
    private function afterImport(Request $request, array $counts): void
    {
        try {
            Cache::forget('map.available_years');
            ActivityLog::create([
                'user_id' => $request->user()->id,
                'action' => 'import_data:'.http_build_query($counts, '', ','),
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function uploadError(UploadedFile $file): ?string
    {
        return match (true) {
            $file->getError() === UPLOAD_ERR_INI_SIZE, $file->getError() === UPLOAD_ERR_FORM_SIZE => 'file vượt quá dung lượng tải lên mà máy chủ cho phép.',
            $file->getError() === UPLOAD_ERR_PARTIAL => 'file chỉ được tải lên một phần, hãy thử lại.',
            ! $file->isValid() => 'không tải được file lên máy chủ, hãy thử lại.',
            ! in_array(strtolower($file->getClientOriginalExtension()), ['geojson', 'json'], true) => 'chỉ nhận file .geojson hoặc .json.',
            default => null,
        };
    }

    /** Tên file do trình duyệt gửi: bỏ byte không phải UTF-8 (sẽ làm hỏng JSON trả về) và cắt ngắn. */
    private function name(UploadedFile $file): string
    {
        return mb_substr(mb_scrub($file->getClientOriginalName(), 'UTF-8'), 0, 100);
    }

    private function invalid(array $errors): JsonResponse
    {
        return response()->json(['message' => 'Dữ liệu chưa hợp lệ, chưa có gì được ghi.', 'errors' => $errors], 422);
    }

    private function tooLarge(): JsonResponse
    {
        return response()->json(['message' => self::TOO_LARGE], 413);
    }
}
