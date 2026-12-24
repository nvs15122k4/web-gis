<?php

namespace App\Services;

/**
 * Kiểm tra một file GeoJSON do admin tải lên trước khi nạp bằng PipelineImporter: bắt mọi dữ liệu mà CSDL sẽ từ chối
 * (kiểu cột, ràng buộc) và lỗi thường gặp khi xuất từ QGIS (sai hệ toạ độ, đảo trục, có Z), kèm thông báo chỉ rõ
 * file và đối tượng. Lệnh `webgis:import` không dùng lớp này.
 */
class GeoJsonLayerValidator
{
    /** Số thông báo tối đa cho mỗi file; phần còn lại chỉ báo số lượng. */
    public const MAX_ERRORS = 10;

    private const YEAR_MIN = 1900;

    private const YEAR_MAX = 2100;

    /** Trần độ lớn của mọi số đo (m, m/năm): giá trị nodata kiểu 1.79e308 lọt vào sẽ làm AVG() ở trang tổng quan tràn số. */
    private const MAX_NUMBER = 1e6;

    /** Khung bao Việt Nam, gồm cả Hoàng Sa và Trường Sa: [kinh độ min, max, vĩ độ min, max]. */
    private const BOUNDS = [101, 118, 6, 24];

    /** Chỉ số nước mà đề tài dùng; tên gõ sai sẽ thành một đường bờ thứ hai cùng năm mà giao diện không xoá được. */
    private const WATER_INDEXES = ['MNDWI'];

    private const ANY_GEOMETRY = ['Point', 'MultiPoint', 'LineString', 'MultiLineString', 'Polygon', 'MultiPolygon'];

    private const GEOMETRY = [
        'baseline' => ['LineString'],
        'shorelines' => ['LineString', 'MultiLineString'],
        'transects' => ['LineString'],
        'hotspots' => self::ANY_GEOMETRY,
        'reference' => self::ANY_GEOMETRY,
    ];

    private const CHANGE_CLASSES = ['accretion', 'stable', 'mild_erosion', 'severe_erosion'];

    private const DANGER_LEVELS = ['dac_biet_nguy_hiem', 'nguy_hiem', 'binh_thuong'];

    /** Trường thống kê dạng số ghi vào CSDL: tên dạng lồng => tên dạng phẳng (QGIS). */
    private const STAT_NUMBERS = ['nsm_m' => 'nsm', 'epr_m_per_year' => 'epr', 'lrr_m_per_year' => 'lrr', 'r_squared' => 'r2',
        'se_lrr' => 'se_lrr', 'unc_lrr' => 'unc_lrr', 'u_shoreline_avg' => 'u_shoreline_avg'];

    /**
     * @param  string  $layer  tên lớp (PipelineImporter::LAYERS)
     * @param  string  $name  tên file để nêu trong thông báo
     * @return array{features: list<array>, errors: list<string>} feature đã chuẩn hoá để nạp; rỗng nếu có lỗi
     */
    public function validate(string $layer, string $json, string $name): array
    {
        $data = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $json), true);
        $problem = $this->collectionError($layer, $data);
        if ($problem !== null) {
            return ['features' => [], 'errors' => ["{$name}: {$problem}"]];
        }

        $features = $errors = $seen = [];
        $hidden = 0;
        foreach ($data['features'] as $i => $f) {
            [$clean, $problems] = $this->feature($layer, $f);

            // Trùng khoá trong cùng một file: không rõ bản nào đúng nên báo lỗi thay vì ghi đè âm thầm.
            $key = $problems ? null : $this->uniqueKey($layer, $clean['properties']);
            if ($key !== null) {
                if (isset($seen[$key])) {
                    $problems[] = "trùng {$key} với đối tượng {$seen[$key]}.";
                }
                $seen[$key] ??= $i + 1;
            }

            foreach ($problems as $p) {
                count($errors) < self::MAX_ERRORS ? $errors[] = "{$name}, đối tượng ".($i + 1).": {$p}" : $hidden++;
            }
            if (! $errors) {
                $features[] = $clean;
            }
        }
        if ($hidden) {
            $errors[] = "{$name}: còn {$hidden} lỗi khác chưa liệt kê.";
        }

        return ['features' => $errors ? [] : $features, 'errors' => $errors];
    }

    private function collectionError(string $layer, mixed $data): ?string
    {
        if (! is_array($data)) {
            return 'không phải JSON hợp lệ.';
        }
        if (($data['type'] ?? null) !== 'FeatureCollection' || ! is_array($data['features'] ?? null) || ! array_is_list($data['features'])) {
            return 'không phải GeoJSON dạng FeatureCollection.';
        }
        if (isset($data['crs'])) {
            $crs = $data['crs']['properties']['name'] ?? null;
            // Các cách viết của CRS84 và EPSG:4326: "EPSG:4326", "urn:ogc:def:crs:EPSG::4326", "urn:ogc:def:crs:OGC:1.3:CRS84".
            if (! is_string($crs) || ! preg_match('/^(urn:ogc:def:crs:)?(OGC:(1\.3)?:?CRS84|EPSG:([\d.]*:)?4326)$/iD', $crs)) {
                return 'hệ toạ độ phải là EPSG:4326 (WGS 84); hãy chọn lại CRS khi xuất từ QGIS.';
            }
        }
        if ($data['features'] === []) {
            return 'không có đối tượng nào.';
        }
        if ($layer === 'baseline' && count($data['features']) !== 1) {
            return 'baseline phải có đúng 1 đối tượng LineString, file có '.count($data['features']).'.';
        }

        return null;
    }

    /** @return array{0: array, 1: list<string>} [feature đã chuẩn hoá, các lỗi] */
    private function feature(string $layer, mixed $f): array
    {
        if (! is_array($f) || ($f['type'] ?? null) !== 'Feature') {
            return [[], ['không phải Feature của GeoJSON.']];
        }
        $errors = [];
        $geometry = $f['geometry'] ?? null;
        if ($e = $this->geometryError($geometry, self::GEOMETRY[$layer])) {
            $errors[] = $e;
        }
        $p = $f['properties'] ?? [];
        if (! is_array($p)) {
            return [[], [...$errors, 'properties phải là một đối tượng JSON.']];
        }
        match ($layer) {
            'baseline' => null,
            'shorelines' => $this->shoreline($p, $errors),
            'transects' => $this->transect($p, $errors),
            'hotspots' => $this->hotspot($p, $errors),
            'reference' => $this->reference($p, $errors),
        };
        if ($errors) {
            return [[], $errors];
        }

        // Chỉ giữ type + coordinates: các thành viên khác (crs, bbox...) không được lọt tới ST_GeomFromGeoJSON.
        return [['geometry' => ['type' => $geometry['type'], 'coordinates' => $geometry['coordinates']], 'properties' => $p], []];
    }

    private function uniqueKey(string $layer, array $p): ?string
    {
        return match ($layer) {
            'shorelines' => "năm {$p['year']}, chỉ số {$p['water_index']}",
            'transects' => "transect_code \"{$p['transect_code']}\"",
            default => null,
        };
    }

    // ---- Thuộc tính ----

    private function shoreline(array &$p, array &$errors): void
    {
        $this->year($p, 'year', $errors, required: true);
        $this->text($p, 'water_index', $errors, required: true);
        if (is_string($p['water_index'] ?? null)) {
            $p['water_index'] = strtoupper($p['water_index']); // như lúc ghi, để so trùng đúng
            if (! in_array($p['water_index'], self::WATER_INDEXES, true)) {
                $errors[] = 'water_index phải là '.implode(', ', self::WATER_INDEXES).'.';
            }
        }
        $this->date($p, 'source_image_date', $errors);
    }

    private function transect(array &$p, array &$errors): void
    {
        $this->text($p, 'transect_code', $errors, required: true);
        // Cùng tập ký tự và độ dài với đường dẫn, bảng yêu thích (nút ★).
        if (is_string($p['transect_code'] ?? null) && ! preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $p['transect_code'])) {
            $errors[] = 'transect_code chỉ gồm chữ không dấu, số, "-", "_" và tối đa 40 ký tự.';
        }

        $before = count($errors);
        $nested = isset($p['distances']);
        $distances = $nested ? $p['distances'] : [];
        if (! $nested) {
            foreach (preg_grep('/^d\d{4}$/D', array_keys($p)) as $k) {
                $distances[substr($k, 1)] = $p[$k];
            }
            if ($distances === []) {
                $errors[] = 'thiếu khoảng cách theo năm (distances hoặc các cột d2018, d2019, ...).';
            }
        }
        if (! is_array($distances)) {
            $errors[] = 'distances phải là đối tượng dạng {"2018": số mét, ...}.';
            $distances = [];
        }
        foreach ($distances as $year => $d) {
            if (! preg_match('/^\d{4}$/D', (string) $year) || $year < self::YEAR_MIN || $year > self::YEAR_MAX) {
                $errors[] = 'distances có năm không hợp lệ (cần '.self::YEAR_MIN.'–'.self::YEAR_MAX.').';
                break;
            }
            if ($d !== null && $d !== '' && ! $this->isNumber($d)) {
                $errors[] = "khoảng cách năm {$year} phải là số (tối đa ±1.000.000) hoặc để trống.";
            }
        }
        if (isset($p['stats']) && ! is_array($p['stats'])) {
            $errors[] = 'stats phải là một đối tượng JSON.';
        }
        if (count($errors) > $before) {
            return;
        }

        // Kiểm is_significant trên giá trị gốc: chuẩn hoá dạng phẳng ép kiểu bool nên "false" sẽ thành true.
        $significant = $nested ? ($p['stats']['is_significant'] ?? null) : ($p['is_significant'] ?? null);
        $p = PipelineImporter::normalizeTransectProps($p);
        $p['distances'] = array_map(fn ($d) => $d === '' || $d === null ? null : $this->number($d), $p['distances']);
        if (empty($p['stats'])) {
            return;
        }

        $s = &$p['stats'];
        if (! in_array($s['change_class'] ?? null, self::CHANGE_CLASSES, true)) {
            $errors[] = 'change_class phải là một trong: '.implode(', ', self::CHANGE_CLASSES).'.';
        }
        foreach (self::STAT_NUMBERS as $field => $flat) {
            $this->nullableNumber($s, $field, $errors, $nested ? $field : $flat);
        }
        if (! in_array($significant, [null, true, false, 0, 1], true)) {
            $errors[] = 'is_significant phải là true/false.';
        }
        if (isset($s['consecutive_erosion_periods'])) {
            $n = $this->integer($s['consecutive_erosion_periods']);
            if ($n === null || $n < 0 || $n > 32767) {
                $errors[] = 'consecutive_erosion_periods phải là số nguyên không âm hoặc để trống (null).';
            }
            $s['consecutive_erosion_periods'] = $n;
        }
    }

    private function hotspot(array &$p, array &$errors): void
    {
        if (! isset($p['severity'])) {
            $errors[] = 'thiếu severity.';
        }
        $this->nullableNumber($p, 'severity', $errors);
        $this->year($p, 'period_start_year', $errors);
        $this->year($p, 'period_end_year', $errors);
        $this->text($p, 'notes', $errors);
    }

    private function reference(array &$p, array &$errors): void
    {
        $this->text($p, 'description', $errors, required: true);
        $this->date($p, 'event_date', $errors);
        $this->text($p, 'source', $errors, max: 255);
        $this->text($p, 'location', $errors);
        $this->nullableNumber($p, 'length_m', $errors);
        if (isset($p['danger_level']) && ! in_array($p['danger_level'], self::DANGER_LEVELS, true)) {
            $errors[] = 'danger_level phải là một trong: '.implode(', ', self::DANGER_LEVELS).', hoặc để trống (null).';
        }
    }

    // ---- Từng kiểu giá trị: báo lỗi, đồng thời đưa giá trị về đúng kiểu cột ----

    private function text(array &$p, string $key, array &$errors, ?int $max = null, bool $required = false): void
    {
        $v = $p[$key] ?? null;
        if ($v === null || (is_string($v) && trim($v) === '')) {
            if ($required) {
                $errors[] = "thiếu {$key}.";
            }
            $p[$key] = null;

            return;
        }
        if (! is_string($v) && ! is_int($v) && ! is_float($v)) {
            $errors[] = "{$key} phải là chuỗi ký tự.";

            return;
        }
        $v = trim((string) $v, " \t\n\r"); // không cắt \0 để kiểm bên dưới bắt được
        if (str_contains($v, "\0")) { // PostgreSQL không lưu được ký tự NUL trong cột văn bản
            $errors[] = "{$key} chứa ký tự không hợp lệ.";
        } elseif ($max !== null && mb_strlen($v) > $max) {
            $errors[] = "{$key} dài quá {$max} ký tự.";
        }
        $p[$key] = $v;
    }

    private function year(array &$p, string $key, array &$errors, bool $required = false): void
    {
        if (! isset($p[$key])) {
            if ($required) {
                $errors[] = "thiếu {$key}.";
            }

            return;
        }
        $n = $this->integer($p[$key]);
        if ($n === null || $n < self::YEAR_MIN || $n > self::YEAR_MAX) {
            $errors[] = "{$key} phải là năm dạng số nguyên (".self::YEAR_MIN.'–'.self::YEAR_MAX.')'.($required ? '.' : ' hoặc để trống (null).');
        }
        $p[$key] = $n;
    }

    /** Nhận YYYY-MM-DD, hoặc ngày giờ ISO (QGIS xuất trường DateTime) và chỉ giữ phần ngày. */
    private function date(array &$p, string $key, array &$errors): void
    {
        $v = $p[$key] ?? null;
        if ($v === null) {
            return;
        }
        if (! is_string($v) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/D', $v, $m)
            || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors[] = "{$key} phải là ngày hợp lệ dạng YYYY-MM-DD hoặc để trống (null).";

            return;
        }
        $p[$key] = "{$m[1]}-{$m[2]}-{$m[3]}";
    }

    /** @param  string|null  $label  tên cột trong file, khi khác tên trường đã chuẩn hoá */
    private function nullableNumber(array &$p, string $key, array &$errors, ?string $label = null): void
    {
        if (! isset($p[$key])) {
            return;
        }
        if (! $this->isNumber($p[$key])) {
            $errors[] = ($label ?? $key).' phải là số (tối đa ±1.000.000) hoặc để trống (null).';

            return;
        }
        $p[$key] = $this->number($p[$key]);
    }

    private function isNumber(mixed $v): bool
    {
        return (is_int($v) || is_float($v) || (is_string($v) && is_numeric($v))) && abs((float) $v) <= self::MAX_NUMBER;
    }

    private function number(int|float|string $v): int|float
    {
        return is_string($v) ? (float) $v : $v;
    }

    /** Số nguyên, kể cả khi file ghi 2018.0 hoặc "2018" (trường số thực/chuỗi trong QGIS). */
    private function integer(mixed $v): ?int
    {
        return $this->isNumber($v) && abs((float) $v) < 1e9 && floor((float) $v) === (float) $v ? (int) $v : null;
    }

    // ---- Hình học ----

    private function geometryError(mixed $g, array $allowed): ?string
    {
        if (! is_array($g) || ! is_string($g['type'] ?? null)) {
            return 'thiếu hình học (geometry).';
        }
        if (! in_array($g['type'], $allowed, true)) {
            return 'hình học phải là '.implode(', ', $allowed).'.';
        }
        $c = $g['coordinates'] ?? null;

        return match ($g['type']) {
            'Point' => $this->pointError($c),
            'MultiPoint' => $this->eachError($c, $this->pointError(...)),
            'LineString' => $this->lineError($c),
            'MultiLineString' => $this->eachError($c, $this->lineError(...)),
            'Polygon' => $this->polygonError($c),
            'MultiPolygon' => $this->eachError($c, $this->polygonError(...)),
        };
    }

    private function eachError(mixed $items, callable $check): ?string
    {
        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
            return 'hình học rỗng hoặc sai cấu trúc toạ độ.';
        }
        foreach ($items as $item) {
            if ($e = $check($item)) {
                return $e;
            }
        }

        return null;
    }

    private function pointError(mixed $c): ?string
    {
        if (! is_array($c) || ! array_is_list($c) || array_filter($c, fn ($v) => ! is_int($v) && ! is_float($v))) {
            return 'toạ độ phải là cặp số [kinh độ, vĩ độ].';
        }
        if (count($c) !== 2) {
            return 'mỗi toạ độ phải có đúng 2 giá trị [kinh độ, vĩ độ]; hãy bỏ giá trị Z khi xuất.';
        }
        [$west, $east, $south, $north] = self::BOUNDS;
        if ($c[0] < $west || $c[0] > $east || $c[1] < $south || $c[1] > $north) {
            return 'toạ độ nằm ngoài phạm vi Việt Nam; kiểm tra hệ toạ độ (EPSG:4326) và thứ tự kinh độ trước, vĩ độ sau.';
        }

        return null;
    }

    private function lineError(mixed $c): ?string
    {
        return $this->eachError($c, $this->pointError(...)) ?? (count($c) < 2 ? 'đường phải có ít nhất 2 điểm.' : null);
    }

    private function polygonError(mixed $c): ?string
    {
        return $this->eachError($c, fn ($ring) => $this->eachError($ring, $this->pointError(...))
            ?? (count($ring) < 4 || $ring[0] != end($ring) ? 'mỗi vòng của vùng (polygon) phải có ít nhất 4 điểm và khép kín.' : null));
    }
}
