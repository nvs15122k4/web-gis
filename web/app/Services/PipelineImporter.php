<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Nạp các lớp GeoJSON đã phân tích vào PostGIS bằng UPSERT (Mục 10: không xoá-tạo-lại ID đang tham chiếu).
 * Dùng chung cho lệnh `webgis:import` và trang nhập dữ liệu của admin.
 *
 * Không kiểm tra dữ liệu ở đây: dữ liệu sai sẽ gây lỗi CSDL và cả giao dịch được rollback.
 */
class PipelineImporter
{
    public const LAYERS = ['baseline', 'shorelines', 'transects', 'hotspots', 'reference'];

    /** Khoá advisory của PostgreSQL: mỗi lúc chỉ một lần nạp, tránh nhân đôi các lớp thay toàn bộ (hotspot, tham chiếu). */
    public const LOCK_KEY = 20260919;

    /** Số dòng gộp trong một câu INSERT: giảm số lượt đi-về tới CSDL ở xa mà vẫn dưới trần 65535 tham số. */
    private const CHUNK = 500;

    private const STAT_COLS = ['nsm_m', 'epr_m_per_year', 'lrr_m_per_year', 'se_lrr', 'unc_lrr', 'r_squared', 'is_significant',
        'change_class', 'consecutive_erosion_periods', 'u_shoreline_avg'];

    /**
     * @param  array<string, list<array>>  $layers  feature GeoJSON theo tên lớp (xem LAYERS); lớp thiếu hoặc rỗng thì bỏ qua
     * @param  bool  $dryRun  vẫn chạy đủ mọi câu ghi rồi rollback, để lỗi ràng buộc CSDL lộ ra
     * @param  bool  $prune  xoá transect không còn trong dữ liệu mới
     * @return array<string, int> số feature đã nạp theo lớp, 'distances_removed' là số khoảng cách cũ bị xoá vì năm đó không có trong dữ liệu mới (thêm khoá 'pruned' khi $prune)
     *
     * @throws \Throwable lỗi bất kỳ, sau khi đã rollback
     */
    public function import(array $layers, bool $dryRun = false, bool $prune = false): array
    {
        $layers += array_fill_keys(self::LAYERS, []);
        $pg = DB::connection('pgsql');
        $pg->beginTransaction();

        try {
            // Không chờ: lần nhập thứ hai mà chờ sẽ giữ kết nối tới khi hàm trên Vercel hết giờ.
            if (! $pg->selectOne('SELECT pg_try_advisory_xact_lock('.self::LOCK_KEY.') AS ok')->ok) {
                throw new ImportBusyException;
            }
            $removed = 0;

            $baselineId = $this->baseline($pg, $layers['baseline']);
            $counts = [
                'baseline' => $layers['baseline'] ? 1 : 0,
                'shorelines' => $this->shorelines($pg, $layers['shorelines']),
                'transects' => $this->transects($pg, $layers['transects'], $baselineId, $removed),
                'hotspots' => $this->replaceLayer($pg, $layers['hotspots'], 'erosion_hotspots', ['severity', 'period_start_year', 'period_end_year', 'notes']),
                'reference' => $this->replaceLayer($pg, $layers['reference'], 'reference_landslide_events', ['event_date', 'description', 'source', 'danger_level', 'length_m', 'location']),
                'distances_removed' => $removed,
            ];
            if ($prune) {
                $counts['pruned'] = $this->pruneTransects($pg, $layers['transects']);
            }
            $dryRun ? $pg->rollBack() : $pg->commit();
        } catch (\Throwable $e) {
            $pg->rollBack();

            throw $e;
        }

        return $counts;
    }

    /**
     * Thuộc tính transect xuất từ QGIS là phẳng (d2018..d2026, lrr, epr, nsm, r2, ...): đưa về dạng lồng
     * distances{năm: m} + stats{...} mà phần nạp bên dưới dùng. Dạng lồng giữ nguyên.
     */
    public static function normalizeTransectProps(array $p): array
    {
        if (isset($p['distances']) || ! preg_grep('/^d\d{4}$/', array_keys($p))) {
            return $p;
        }
        $d = [];
        foreach ($p as $k => $v) {
            if (preg_match('/^d(\d{4})$/', $k, $m)) {
                // Rỗng/không phải số = thiếu dữ liệu (null), không được ép thành 0 m.
                $d[$m[1]] = is_numeric($v) ? (float) $v : null;
            }
        }
        ksort($d);
        $map = ['nsm' => 'nsm_m', 'epr' => 'epr_m_per_year', 'lrr' => 'lrr_m_per_year', 'r2' => 'r_squared'];
        $stats = [];
        foreach (['nsm', 'epr', 'lrr', 'r2', 'se_lrr', 'unc_lrr', 'unc_epr', 't_crit', 'is_significant', 'change_class',
            'consecutive_erosion_periods', 'u_shoreline_avg', 'n_years', 'first_year', 'last_year', 'low_r2_caution'] as $k) {
            if (array_key_exists($k, $p)) {
                $stats[$map[$k] ?? $k] = in_array($k, ['is_significant', 'low_r2_caution'], true) ? (bool) $p[$k] : $p[$k];
            }
        }
        $p['distances'] = $d;
        $p['stats'] = $stats ?: null;

        return $p;
    }

    private function baseline(Connection $pg, array $features): int
    {
        // Chỉ giữ 1 baseline: cập nhật hình học tại chỗ để không đổi ID mà transect đang tham chiếu.
        $existing = (int) $pg->table('baseline')->orderBy('id')->value('id');
        if (! $features) {
            return $existing;
        }
        $geom = json_encode($features[0]['geometry']);
        if ($existing) {
            $pg->statement('UPDATE baseline SET geom = ST_SetSRID(ST_GeomFromGeoJSON(?), 4326) WHERE id = ?', [$geom, $existing]);

            return $existing;
        }

        return $pg->selectOne('INSERT INTO baseline (geom) VALUES (ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)) RETURNING id', [$geom])->id;
    }

    private function shorelines(Connection $pg, array $features): int
    {
        // Chỉ vài dòng (mỗi năm một đường bờ) nên ghi từng dòng, giữ được COALESCE cả khi file trùng khoá.
        foreach ($features as $f) {
            $p = $f['properties'];
            $pg->statement(
                'INSERT INTO shorelines (year, water_index, source_image_date, geom)
                 VALUES (?, ?, ?, ST_Multi(ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)))
                 ON CONFLICT (year, water_index) DO UPDATE
                 SET source_image_date = COALESCE(EXCLUDED.source_image_date, shorelines.source_image_date), geom = EXCLUDED.geom',
                [$p['year'], strtoupper((string) $p['water_index']), $p['source_image_date'] ?? null, json_encode($f['geometry'])]
            );
        }

        return count($features);
    }

    /**
     * Xoá transect có trong DB mà output mới không còn (vd. pipeline dựng lại transect từ đường bờ mới và bỏ bớt
     * một transect). Khoá ngoại ON DELETE CASCADE nên khoảng cách và thống kê của nó đi theo.
     * Không bao giờ xoá khi output không có transect nào: file thiếu/rỗng không được coi là "xoá hết".
     */
    private function pruneTransects(Connection $pg, array $features): int
    {
        $codes = array_values(array_filter(array_map(fn ($f) => $f['properties']['transect_code'] ?? null, $features)));
        if ($codes === []) {
            return 0;
        }

        // Ép chuỗi: khi giả lập prepare, số nguyên không so sánh được với cột VARCHAR.
        return $pg->table('transects')->whereNotIn('transect_code', array_map('strval', $codes))->delete();
    }

    private function transects(Connection $pg, array $features, int $baselineId, int &$removed): int
    {
        // Gộp theo mã trước khi ghi: ON CONFLICT không cho một câu INSERT chạm cùng một dòng hai lần.
        // Mã lặp lại trong file: feature sau ghi đè feature trước, riêng thống kê giữ bản có gần nhất.
        $rows = [];
        foreach ($features as $f) {
            $p = self::normalizeTransectProps($f['properties']);
            $key = (string) $p['transect_code'];
            $distances = [];
            foreach ($p['distances'] ?? [] as $year => $d) {
                if ($d !== null) { // năm thiếu dữ liệu: không ghi, không nội suy
                    $distances[(int) $year] = $d;
                }
            }
            $rows[$key] = [
                'code' => $p['transect_code'],
                'geom' => json_encode($f['geometry']),
                'distances' => $distances,
                'stats' => ! empty($p['stats']) ? $p['stats'] : ($rows[$key]['stats'] ?? null),
            ];
        }

        $ids = [];
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $bind = [];
            foreach ($chunk as $r) {
                array_push($bind, $r['code'], $baselineId, $r['geom']);
            }
            $saved = $pg->select(
                'INSERT INTO transects (transect_code, baseline_id, geom)
                 VALUES '.$this->tuples('(?, ?, ST_SetSRID(ST_GeomFromGeoJSON(?), 4326))', count($chunk)).'
                 ON CONFLICT (transect_code) DO UPDATE SET geom = EXCLUDED.geom, baseline_id = EXCLUDED.baseline_id
                 RETURNING id, transect_code',
                $bind
            );
            foreach ($saved as $s) {
                $ids[$s->transect_code] = $s->id;
            }
        }

        $distances = $stats = $byYears = [];
        foreach ($rows as $key => $r) {
            $id = $ids[$key];
            foreach ($r['distances'] as $year => $d) {
                $distances[] = [$id, $year, $d];
            }
            $years = array_keys($r['distances']);
            sort($years);
            $byYears[implode(',', $years)][] = $id;
            if ($r['stats']) {
                $stats[] = [$id, ...array_map(fn ($c) => $this->statValue($c, $r['stats'][$c] ?? null), self::STAT_COLS)];
            }
        }

        $this->upsert($pg, 'transect_shoreline_distances', ['transect_id', 'year', 'distance_m'], $distances,
            'ON CONFLICT (transect_id, year) DO UPDATE SET distance_m = EXCLUDED.distance_m');

        // Năm không còn trong output mới (kể cả năm nay là null) thì xoá khỏi chuỗi. Các transect thường có cùng
        // tập năm nên gom lại, mỗi tập một câu xoá.
        foreach ($byYears as $years => $transectIds) {
            $q = $pg->table('transect_shoreline_distances')->whereIntegerInRaw('transect_id', $transectIds);
            if ($years !== '') {
                $q->whereIntegerNotInRaw('year', explode(',', (string) $years));
            }
            $removed += $q->delete();
        }

        $this->upsert($pg, 'shoreline_change_stats', ['transect_id', ...self::STAT_COLS], $stats,
            'ON CONFLICT (transect_id) DO UPDATE SET '.implode(', ', array_map(fn ($c) => "{$c} = EXCLUDED.{$c}", self::STAT_COLS)));

        return count($features);
    }

    private function statValue(string $col, mixed $v): mixed
    {
        return match ($col) {
            // Laravel gắn bool thành số nguyên, mà khi giả lập prepare (Supabase pooler) PostgreSQL không nhận
            // số nguyên cho cột BOOLEAN; gửi dạng chuỗi thì cả hai chế độ đều nhận.
            'is_significant' => is_int($v) ? (string) $v : (is_bool($v) || $v === null ? ($v ? 'true' : 'false') : $v),
            'consecutive_erosion_periods' => $v ?? 0,
            default => $v,
        };
    }

    /** Lớp không có khoá tự nhiên (hotspot, sạt lở tham chiếu): không lớp nào tham chiếu tới ID nên thay toàn bộ. */
    private function replaceLayer(Connection $pg, array $features, string $table, array $cols): int
    {
        if (! $features) {
            return 0;
        }
        $pg->table($table)->delete();
        $rows = array_map(fn ($f) => [json_encode($f['geometry']), ...array_map(fn ($c) => $f['properties'][$c] ?? null, $cols)], $features);
        $this->upsert($pg, $table, ['geom', ...$cols], $rows);

        return count($features);
    }

    /**
     * INSERT nhiều dòng theo từng khối. Cột geom nhận chuỗi GeoJSON.
     *
     * @param  list<string>  $cols
     * @param  list<list<mixed>>  $rows
     */
    private function upsert(Connection $pg, string $table, array $cols, array $rows, string $onConflict = ''): void
    {
        $tuple = '('.implode(', ', array_map(fn ($c) => $c === 'geom' ? 'ST_SetSRID(ST_GeomFromGeoJSON(?), 4326)' : '?', $cols)).')';
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $pg->statement(
                "INSERT INTO {$table} (".implode(', ', $cols).') VALUES '.$this->tuples($tuple, count($chunk))." {$onConflict}",
                array_merge(...$chunk)
            );
        }
    }

    private function tuples(string $tuple, int $n): string
    {
        return implode(', ', array_fill(0, $n, $tuple));
    }
}
