<?php

namespace App\Console\Commands;

use App\Services\PipelineImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Nạp output (GeoJSON do QGIS xuất, hoặc output của script đối chiếu) vào PostGIS bằng UPSERT (Mục 10: không xoá-tạo-lại ID đang tham chiếu).
 *
 * Thư mục nguồn chứa các file GeoJSON (EPSG:4326), đuôi .json hoặc .geojson (.json được ưu tiên nếu có cả hai):
 *   baseline.json   1 feature LineString
 *   shorelines.json properties: year, water_index, source_image_date?
 *   transects.json  properties: transect_code, distances{"2018": m,...}, stats{nsm_m, epr_m_per_year,
 *                      lrr_m_per_year, se_lrr, unc_lrr, r_squared, is_significant, change_class,
 *                      consecutive_erosion_periods, u_shoreline_avg}
 *   hotspots.json   properties: severity, period_start_year, period_end_year, notes
 *   reference.json  properties: event_date, description, source, danger_level?, length_m?, location?
 *                      (danger_level: dac_biet_nguy_hiem | nguy_hiem | binh_thuong — theo QĐ 01/2011/QĐ-TTg)
 * File nào không có thì bỏ qua.
 */
class ImportPipelineOutput extends Command
{
    protected $signature = 'webgis:import {dir : Thư mục chứa output GeoJSON của pipeline} {--dry-run : Chỉ kiểm tra, không ghi} {--prune : Xoá transect không còn trong output mới (mặc định giữ lại)}';

    protected $description = 'Nạp output pipeline (GeoJSON) vào PostGIS bằng UPSERT';

    public function handle(PipelineImporter $importer): int
    {
        $dir = rtrim($this->argument('dir'), '/');
        if (! is_dir($dir)) {
            $this->error("Không tìm thấy thư mục: {$dir}");

            return self::FAILURE;
        }

        try {
            $layers = [];
            foreach (PipelineImporter::LAYERS as $name) {
                $layers[$name] = $this->features($dir, $name);
            }
            $counts = $importer->import($layers, (bool) $this->option('dry-run'), (bool) $this->option('prune'));
        } catch (\Throwable $e) {
            // Câu INSERT gộp nhiều dòng nên thông báo của QueryException có thể rất dài; phần lỗi của PostgreSQL nằm ở đầu.
            $this->error('Import thất bại, đã rollback: '.Str::limit($e->getMessage(), 2000));

            return self::FAILURE;
        }

        if ($counts['distances_removed']) {
            $this->warn("Xoá {$counts['distances_removed']} khoảng cách cũ của các năm không có trong file transect.");
        }
        unset($counts['baseline'], $counts['distances_removed']); // baseline chỉ có một, không liệt kê
        foreach ($counts as $k => $v) {
            $this->line(sprintf('  %-11s %d', $k, $v));
        }
        $this->info($this->option('dry-run') ? 'Dry-run xong (đã rollback).' : 'Import xong.');

        return self::SUCCESS;
    }

    /** Đọc {name}.json, hoặc {name}.geojson (đuôi QGIS xuất ra) nếu không có file .json. */
    private function features(string $dir, string $name): array
    {
        $file = is_file("{$dir}/{$name}.json") ? "{$dir}/{$name}.json" : "{$dir}/{$name}.geojson";

        return $this->featuresOf($file);
    }

    private function featuresOf(string $file): array
    {
        return $this->readJson($file)['features'] ?? [];
    }

    private function readJson(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
