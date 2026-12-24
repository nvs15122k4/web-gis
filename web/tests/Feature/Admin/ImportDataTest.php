<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\PipelineImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** POST /api/admin/import: admin tải GeoJSON lên, kiểm tra (dry_run=1) rồi ghi (dry_run=0). */
class ImportDataTest extends TestCase
{
    private const URL = '/api/admin/import';

    private const TABLES = ['baseline', 'shorelines', 'transects', 'transect_shoreline_distances', 'shoreline_change_stats', 'erosion_hotspots', 'reference_landslide_events'];

    private const LINE = ['type' => 'LineString', 'coordinates' => [[105.2, 10.6], [105.21, 10.6]]];

    private const POINT = ['type' => 'Point', 'coordinates' => [105.2, 10.6]];

    private const STATS = ['nsm_m' => -10, 'epr_m_per_year' => -5, 'lrr_m_per_year' => -4.5, 'r_squared' => 0.8, 'change_class' => 'mild_erosion', 'is_significant' => true, 'consecutive_erosion_periods' => 2];

    private function pg()
    {
        return DB::connection('pgsql');
    }

    private static function feature(?array $geometry, ?array $props): array
    {
        return ['type' => 'Feature', 'geometry' => $geometry, 'properties' => $props];
    }

    private static function fc(array $features, array $extra = []): string
    {
        return json_encode(['type' => 'FeatureCollection', ...$extra, 'features' => $features]);
    }

    /** Một bộ đủ 5 lớp hợp lệ. */
    private static function validSet(): array
    {
        return [
            'baseline' => self::fc([self::feature(['type' => 'LineString', 'coordinates' => [[105.2, 10.59], [105.2, 10.61]]], [])]),
            'shorelines' => self::fc([self::feature(self::LINE, ['year' => 2030, 'water_index' => 'mndwi', 'source_image_date' => '2030-03-01'])]),
            'transects' => self::fc([
                self::feature(self::LINE, ['transect_code' => 'W01', 'distances' => ['2018' => 100, '2019' => null, '2020' => ''], 'stats' => self::STATS]),
                self::feature(self::LINE, ['transect_code' => 'W02', 'd2018' => 90.5, 'd2019' => 91, 'lrr' => 0.5, 'change_class' => 'stable', 'is_significant' => false]),
            ]),
            'hotspots' => self::fc([self::feature(self::LINE, ['severity' => 3.5, 'period_start_year' => 2018, 'period_end_year' => 2026, 'notes' => 'H'])]),
            'reference' => self::fc([self::feature(self::POINT, ['description' => 'Sạt lở', 'event_date' => '2019-08-01', 'danger_level' => 'nguy_hiem', 'length_m' => 85])]),
        ];
    }

    /** @param  array<string, string|UploadedFile>  $files */
    private function import(array $files, mixed $dryRun = '0', string $email = 'admin@webgis.test'): TestResponse
    {
        foreach ($files as $layer => $content) {
            $files[$layer] = is_string($content) ? UploadedFile::fake()->createWithContent("{$layer}.geojson", $content) : $content;
        }

        return $this->actingAs(User::where('email', $email)->firstOrFail(), 'sanctum')
            ->post(self::URL, [...$files, ...($dryRun === null ? [] : ['dry_run' => $dryRun])], ['Accept' => 'application/json']);
    }

    /** Toàn bộ dữ liệu PostGIS, để so trước/sau. */
    private function snapshot(): array
    {
        return array_map(fn ($t) => $this->pg()->table($t)->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), self::TABLES);
    }

    private function emulatePrepares(): void
    {
        $this->pg()->getPdo()->setAttribute(\PDO::ATTR_EMULATE_PREPARES, true);
        // Chắc chắn đang ở chế độ giả lập: số nguyên được chèn thẳng vào câu lệnh nên có kiểu integer.
        $this->assertSame('integer', $this->pg()->selectOne('SELECT pg_typeof(?) AS t', [1])->t);
    }

    // ---- Quyền ----

    public function test_guest_is_401_and_viewer_is_403(): void
    {
        $this->postJson(self::URL, ['dry_run' => '1'])->assertUnauthorized();
        $before = $this->snapshot();
        $this->import(self::validSet(), '0', 'viewer@webgis.test')->assertForbidden();
        $this->assertSame($before, $this->snapshot());
    }

    // ---- Kiểm tra và ghi ----

    public function test_dry_run_reports_counts_and_writes_nothing(): void
    {
        Cache::put('map.available_years', [1], 60);
        $before = $this->snapshot();
        $r = $this->import(self::validSet(), '1')->assertOk();

        $r->assertJson(['dry_run' => true, 'counts' => ['baseline' => 1, 'shorelines' => 1, 'transects' => 2, 'hotspots' => 1, 'reference' => 1]]);
        $this->assertSame(['dry_run', 'counts', 'distances_removed', 'message'], array_keys($r->json()));
        $r->assertJsonPath('distances_removed', 0);
        $this->assertSame(PipelineImporter::LAYERS, array_keys($r->json('counts')));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, ActivityLog::count());
        $this->assertSame([1], Cache::get('map.available_years'));
    }

    public function test_real_import_writes_logs_and_clears_year_cache(): void
    {
        Cache::put('map.available_years', [1], 60);
        $this->import(self::validSet())->assertOk()->assertJsonPath('dry_run', false)->assertJsonPath('counts.transects', 2);

        $pg = $this->pg();
        $this->assertSame('MNDWI', $pg->table('shorelines')->where('year', 2030)->value('water_index'));
        $id = $pg->table('transects')->where('transect_code', 'W01')->value('id');
        // null và chuỗi rỗng đều là thiếu dữ liệu, không thành 0 m
        $this->assertEquals([2018 => 100.0], $pg->table('transect_shoreline_distances')->where('transect_id', $id)->pluck('distance_m', 'year')->all());
        $this->assertTrue($pg->table('shoreline_change_stats')->where('transect_id', $id)->value('is_significant'));
        $id2 = $pg->table('transects')->where('transect_code', 'W02')->value('id');
        $this->assertSame(2, $pg->table('transect_shoreline_distances')->where('transect_id', $id2)->count());
        $this->assertFalse($pg->table('shoreline_change_stats')->where('transect_id', $id2)->value('is_significant'));
        $this->assertSame(1, $pg->table('baseline')->count());

        $log = ActivityLog::sole();
        $this->assertSame('import_data:baseline=1,shorelines=1,transects=2,hotspots=1,reference=1', $log->action);
        $this->assertSame(User::where('email', 'admin@webgis.test')->value('id'), (int) $log->user_id);
        $this->assertSame('127.0.0.1', $log->ip_address);
        $this->assertNull(Cache::get('map.available_years'));
    }

    public function test_single_layer_upload_leaves_other_layers_and_counts_them_zero(): void
    {
        $before = array_slice($this->snapshot(), 0, 5);
        $this->import(['hotspots' => self::validSet()['hotspots']])->assertOk()
            ->assertExactJson(['dry_run' => false, 'counts' => ['baseline' => 0, 'shorelines' => 0, 'transects' => 0, 'hotspots' => 1, 'reference' => 0], 'distances_removed' => 0,
                'message' => 'Đã nhập dữ liệu. Bản đồ công khai có thể mất vài phút để cập nhật.']);
        $this->assertSame($before, array_slice($this->snapshot(), 0, 5));
        $this->assertSame('import_data:hotspots=1', ActivityLog::sole()->action);
    }

    public function test_hotspots_and_reference_are_replaced_not_appended(): void
    {
        $files = array_intersect_key(self::validSet(), ['hotspots' => 1, 'reference' => 1]);
        $this->import($files)->assertOk();
        $this->import($files)->assertOk();
        $this->assertSame(['H'], $this->pg()->table('erosion_hotspots')->pluck('notes')->all());
        $this->assertSame(['Sạt lở'], $this->pg()->table('reference_landslide_events')->pluck('description')->all());
    }

    public function test_reimport_keeps_transect_ids_and_drops_missing_years(): void
    {
        $tid = $this->pg()->table('transects')->where('transect_code', 'T01')->value('id');
        $this->import(['transects' => self::fc([self::feature(self::LINE, ['transect_code' => 'T01', 'distances' => ['2018' => 7, '2019' => 8]])])])->assertOk();

        $this->assertSame($tid, $this->pg()->table('transects')->where('transect_code', 'T01')->value('id'));
        $this->assertEquals([2018 => 7.0, 2019 => 8.0], $this->pg()->table('transect_shoreline_distances')->where('transect_id', $tid)->orderBy('year')->pluck('distance_m', 'year')->all());
        // transect không có trong file: giữ nguyên
        $this->assertSame(10, $this->pg()->table('transects')->count());
        $other = $this->pg()->table('transects')->where('transect_code', 'T02')->value('id');
        $this->assertSame(8, $this->pg()->table('transect_shoreline_distances')->where('transect_id', $other)->count());
    }

    public function test_import_works_with_emulated_prepares_as_in_production(): void
    {
        $this->emulatePrepares();
        $this->import(self::validSet(), '1')->assertOk();
        $this->import(self::validSet())->assertOk();
        $this->import(self::validSet())->assertOk(); // nhánh ON CONFLICT

        $sig = $this->pg()->table('shoreline_change_stats as s')->join('transects as t', 't.id', '=', 's.transect_id')
            ->whereIn('t.transect_code', ['W01', 'W02'])->orderBy('t.transect_code')->pluck('s.is_significant')->all();
        $this->assertSame([true, false], $sig);
    }

    public function test_prune_works_with_emulated_prepares(): void
    {
        $this->emulatePrepares();
        $counts = app(PipelineImporter::class)->import(['transects' => [
            self::feature(self::LINE, ['transect_code' => 7, 'distances' => ['2018' => 1], 'stats' => ['change_class' => 'stable', 'is_significant' => 1]]),
        ]], prune: true);
        $this->assertSame(10, $counts['pruned']);
        $this->assertSame(['7'], $this->pg()->table('transects')->pluck('transect_code')->all());
    }

    public function test_import_uses_few_round_trips(): void
    {
        $features = array_map(fn ($i) => self::feature(self::LINE, ['transect_code' => "R{$i}", 'd2018' => 1, 'd2019' => 2, 'change_class' => 'stable']), range(1, 300));
        $n = 0;
        $this->pg()->listen(function ($q) use (&$n) {
            $n += $q->connectionName === 'pgsql' ? 1 : 0;
        });
        $this->import(['transects' => self::fc($features)], '1')->assertOk()->assertJsonPath('counts.transects', 300);
        $this->assertLessThan(20, $n);
    }

    public function test_import_holds_advisory_lock_until_transaction_ends(): void
    {
        $this->import(['hotspots' => self::validSet()['hotspots']])->assertOk();
        // Transaction ngoài của TestCase chưa kết thúc nên khoá phải còn; kết nối khác không lấy được.
        config(['database.connections.pgsql_other' => config('database.connections.pgsql')]);
        $other = DB::connection('pgsql_other');
        $this->assertFalse($other->selectOne('SELECT pg_try_advisory_lock('.PipelineImporter::LOCK_KEY.') AS ok')->ok);
        $other->disconnect();
    }

    public function test_second_import_is_409_while_another_holds_the_lock(): void
    {
        config(['database.connections.pgsql_other' => config('database.connections.pgsql')]);
        $other = DB::connection('pgsql_other');
        $other->select('SELECT pg_advisory_lock('.PipelineImporter::LOCK_KEY.')');
        $before = $this->snapshot();
        try {
            $this->import(self::validSet())->assertStatus(409)->assertJsonPath('message', 'Đang có một lần nhập dữ liệu khác chạy. Hãy thử lại sau ít phút.');
        } finally {
            $other->disconnect();
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_dry_run_reports_distances_that_would_be_removed(): void
    {
        $file = fn (array $d) => ['transects' => self::fc([self::feature(self::LINE, ['transect_code' => 'W9', 'distances' => $d])])];
        $this->import($file(['2018' => 1, '2019' => 2, '2020' => 3]))->assertOk()->assertJsonPath('distances_removed', 0);
        $count = fn () => $this->pg()->table('transect_shoreline_distances AS d')->join('transects AS t', 't.id', '=', 'd.transect_id')->where('t.transect_code', 'W9')->count();

        $this->import($file(['2020' => 4]), '1')->assertOk()->assertJsonPath('distances_removed', 2);
        $this->assertSame(3, $count());
        $this->import($file(['2020' => 4]))->assertOk()->assertJsonPath('distances_removed', 2);
        $this->assertSame(1, $count());
    }

    public function test_exported_csv_neutralises_formulas_but_keeps_negative_numbers(): void
    {
        $this->import([
            'reference' => self::fc([self::feature(self::POINT, ['description' => '=HYPERLINK("http://x.test")', 'source' => '@SUM(1)'])]),
            'transects' => self::fc([self::feature(self::LINE, ['transect_code' => 'W9', 'distances' => ['2018' => 1], 'stats' => self::STATS])]),
        ])->assertOk();
        $csv = $this->get('/api/export/reference.csv')->getContent();
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'@SUM(1)", $csv);
        $transects = $this->get('/api/export/transects.csv')->getContent();
        $this->assertStringContainsString('-4.5', $transects);
        $this->assertStringNotContainsString("'-", $transects);
    }

    // ---- File thật ----

    public static function realSets(): array
    {
        return ['QGIS' => ['pipeline/data/qgis_gui/giai_doan2/export/%s.geojson', 4], 'pipeline/output' => ['pipeline/output/%s.json', 5]];
    }

    #[DataProvider('realSets')]
    public function test_real_exports_are_accepted(string $pattern, int $expected): void
    {
        $files = [];
        foreach (PipelineImporter::LAYERS as $layer) {
            $path = base_path('../'.sprintf($pattern, $layer));
            if (is_file($path)) {
                $files[$layer] = UploadedFile::fake()->createWithContent(basename($path), file_get_contents($path));
            }
        }
        if (count($files) < $expected) {
            $this->markTestSkipped('Thiếu file xuất thật của pipeline.');
        }
        $this->emulatePrepares();
        $r = $this->import($files, '1');
        $this->assertSame(200, $r->status(), $r->getContent());
    }

    // ---- Tham số và file ----

    public function test_dry_run_must_be_explicit(): void
    {
        foreach ([null, '', 'true', '2', ['1']] as $v) {
            $this->import(['hotspots' => self::validSet()['hotspots']], $v)->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['dry_run']]);
        }
        $this->assertSame(2, $this->pg()->table('erosion_hotspots')->count());
    }

    public function test_at_least_one_file_is_required(): void
    {
        $this->import([])->assertStatus(422)->assertJsonPath('errors.files.0', 'Cần chọn ít nhất một file GeoJSON.');
    }

    public function test_total_size_limit_is_413(): void
    {
        $r = $this->import([
            'shorelines' => UploadedFile::fake()->create('a.geojson', 2100),
            'transects' => UploadedFile::fake()->create('b.geojson', 2100),
        ])->assertStatus(413);
        $this->assertSame(['message'], array_keys($r->json()));
        $this->assertStringContainsString('4 MB', $r->json('message'));
    }

    public function test_body_over_post_max_size_is_413_in_vietnamese(): void
    {
        $r = $this->call('POST', self::URL, server: ['CONTENT_LENGTH' => (string) PHP_INT_MAX, 'HTTP_ACCEPT' => 'application/json']);
        $r->assertStatus(413);
        $this->assertStringContainsString('4 MB', $r->json('message'));
    }

    public function test_php_upload_errors_have_friendly_message(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        $broken = fn (int $error) => new UploadedFile($tmp, 'lon.geojson', 'application/json', $error, true);

        // Mức của PHP từ 4 MB trở lên (như trên Vercel) thì đồng nghĩa vượt giới hạn chung; thấp hơn thì báo lỗi file.
        $r = $this->import(['transects' => $broken(UPLOAD_ERR_INI_SIZE)]);
        if (UploadedFile::getMaxFilesize() >= 4 * 1024 * 1024) {
            $r->assertStatus(413);
        } else {
            $r->assertStatus(422)->assertJsonPath('errors.transects.0', 'lon.geojson: file vượt quá dung lượng tải lên mà máy chủ cho phép.');
        }
        $this->import(['transects' => $broken(UPLOAD_ERR_PARTIAL)])->assertStatus(422)
            ->assertJsonPath('errors.transects.0', 'lon.geojson: file chỉ được tải lên một phần, hãy thử lại.');
        unlink($tmp);
    }

    public function test_wrong_extension_and_non_file_field_are_rejected(): void
    {
        $this->import(['hotspots' => UploadedFile::fake()->createWithContent('a.php', self::validSet()['hotspots'])])
            ->assertStatus(422)->assertJsonPath('errors.hotspots.0', 'a.php: chỉ nhận file .geojson hoặc .json.');
        $this->actingAs(User::where('email', 'admin@webgis.test')->first(), 'sanctum')
            ->postJson(self::URL, ['dry_run' => '1', 'hotspots' => 'abc'])->assertStatus(422)->assertJsonStructure(['errors' => ['hotspots']]);
    }

    public function test_invalid_utf8_file_name_does_not_break_the_response(): void
    {
        $r = $this->import(['hotspots' => UploadedFile::fake()->createWithContent("a\xFF.geojson", '{')])->assertStatus(422);
        $this->assertStringContainsString('không phải JSON hợp lệ', $r->json('errors.hotspots.0'));
    }

    // ---- Quy tắc nội dung ----

    public static function invalidContent(): array
    {
        $line = fn (array $c) => ['type' => 'LineString', 'coordinates' => $c];
        $poly = fn (array $ring) => ['type' => 'Polygon', 'coordinates' => [$ring]];
        $base = fn (?array $g) => self::fc([self::feature($g, [])]);
        $shore = fn (array $p, array $g = self::LINE) => self::fc([self::feature($g, [...['year' => 2030, 'water_index' => 'MNDWI'], ...$p])]);
        $tran = fn (array $p) => self::fc([self::feature(self::LINE, [...['transect_code' => 'W1'], ...$p])]);
        $stat = fn (array $s) => $tran(['distances' => ['2018' => 1], 'stats' => [...self::STATS, ...$s]]);
        $hot = fn (array $p, array $g = self::POINT) => self::fc([self::feature($g, [...['severity' => 1], ...$p])]);
        $ref = fn (array $p) => self::fc([self::feature(self::POINT, [...['description' => 'A'], ...$p])]);
        $shoreF = self::feature(self::LINE, ['year' => 2030, 'water_index' => 'MNDWI']);

        return [
            'JSON hỏng' => ['baseline', '{not json', 'JSON hợp lệ'],
            'không phải FeatureCollection' => ['baseline', json_encode(self::feature(self::LINE, [])), 'FeatureCollection'],
            'features rỗng' => ['hotspots', self::fc([]), 'không có đối tượng nào'],
            'crs UTM' => ['baseline', self::fc([self::feature(self::LINE, [])], ['crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::32648']]]), 'EPSG:4326'],
            'phần tử không phải Feature' => ['hotspots', self::fc([5]), 'đối tượng 1: không phải Feature'],
            // hình học
            'baseline 2 đối tượng' => ['baseline', self::fc([self::feature(self::LINE, []), self::feature(self::LINE, [])]), 'đúng 1 đối tượng'],
            'baseline sai kiểu' => ['baseline', $base(['type' => 'MultiLineString', 'coordinates' => [self::LINE['coordinates']]]), 'phải là LineString'],
            'thiếu geometry' => ['baseline', $base(null), 'thiếu hình học'],
            'shoreline là Point' => ['shorelines', $shore([], self::POINT), 'LineString, MultiLineString'],
            'GeometryCollection' => ['hotspots', $hot([], ['type' => 'GeometryCollection', 'geometries' => [self::POINT]]), 'hình học phải là'],
            'toạ độ UTM' => ['baseline', $base($line([[540000, 1170000], [540001, 1170001]])), 'ngoài phạm vi'],
            'đảo trục' => ['baseline', $base($line([[10.6, 105.2], [10.6, 105.3]])), 'ngoài phạm vi'],
            'có Z' => ['baseline', $base($line([[105.2, 10.6, 0], [105.3, 10.6, 0]])), 'đúng 2 giá trị'],
            'toạ độ dạng chuỗi' => ['baseline', $base($line([['105.2', '10.6'], ['105.3', '10.6']])), 'cặp số'],
            'đường 1 điểm' => ['baseline', $base($line([[105.2, 10.6]])), 'ít nhất 2 điểm'],
            'đường rỗng' => ['baseline', $base($line([])), 'hình học rỗng'],
            'vùng không khép kín' => ['hotspots', $hot([], $poly([[105, 10], [106, 10], [106, 11], [105, 11]])), 'khép kín'],
            'vùng 3 điểm' => ['hotspots', $hot([], $poly([[105, 10], [106, 10], [105, 10]])), 'khép kín'],
            // shorelines
            'thiếu year' => ['shorelines', $shore(['year' => null]), 'thiếu year'],
            'year chữ' => ['shorelines', $shore(['year' => 'abc']), 'year phải là năm'],
            'year tràn smallint' => ['shorelines', $shore(['year' => 40000]), 'year phải là năm'],
            'thiếu water_index' => ['shorelines', $shore(['water_index' => '']), 'thiếu water_index'],
            'water_index lạ' => ['shorelines', $shore(['water_index' => 'MNDW1']), 'water_index phải là MNDWI'],
            'toạ độ [0, 0]' => ['hotspots', $hot([], ['type' => 'Point', 'coordinates' => [0, 0]]), 'ngoài phạm vi Việt Nam'],
            'ngày sai' => ['shorelines', $shore(['source_image_date' => '2030-02-31']), 'source_image_date phải là ngày'],
            'trùng năm và chỉ số' => ['shorelines', self::fc([$shoreF, array_replace_recursive($shoreF, ['properties' => ['water_index' => 'mndwi']])]), 'đối tượng 2: trùng năm 2030'],
            // transects
            'thiếu transect_code' => ['transects', $tran(['transect_code' => null, 'd2018' => 1]), 'thiếu transect_code'],
            'transect_code dài' => ['transects', $tran(['transect_code' => str_repeat('A', 41), 'd2018' => 1]), 'tối đa 40'],
            'transect_code là công thức' => ['transects', $tran(['transect_code' => '=1+1', 'd2018' => 1]), 'transect_code chỉ gồm'],
            'lrr nodata' => ['transects', $stat(['lrr_m_per_year' => 1.7e308]), 'lrr_m_per_year phải là số'],
            'khoảng cách quá lớn' => ['transects', $tran(['d2018' => 1e200]), 'khoảng cách năm 2018'],
            'trùng transect_code' => ['transects', self::fc(array_fill(0, 2, self::feature(self::LINE, ['transect_code' => 'W1', 'd2018' => 1]))), 'trùng transect_code "W1" với đối tượng 1'],
            'thiếu khoảng cách' => ['transects', $tran(['lrr' => 1]), 'thiếu khoảng cách'],
            'khoảng cách phẳng là chữ' => ['transects', $tran(['d2018' => 'abc']), 'khoảng cách năm 2018'],
            'khoảng cách lồng là chữ' => ['transects', $tran(['distances' => ['2018' => 'abc']]), 'khoảng cách năm 2018'],
            'khoảng cách vô hạn' => ['transects', $tran(['distances' => ['2018' => '1e999']]), 'khoảng cách năm 2018'],
            'khoảng cách là danh sách' => ['transects', $tran(['distances' => [1, 2]]), 'năm không hợp lệ'],
            'distances không phải đối tượng' => ['transects', $tran(['distances' => 5]), 'distances phải là'],
            'thiếu change_class' => ['transects', $stat(['change_class' => null]), 'change_class phải là'],
            'change_class phẳng sai' => ['transects', $tran(['d2018' => 1, 'lrr' => 1, 'change_class' => 'xoi_lo']), 'change_class phải là'],
            'lrr chữ (phẳng)' => ['transects', $tran(['d2018' => 1, 'lrr' => 'x', 'change_class' => 'stable']), 'lrr phải là số'],
            'r_squared chữ (lồng)' => ['transects', $stat(['r_squared' => 'x']), 'r_squared phải là số'],
            'is_significant chuỗi (phẳng)' => ['transects', $tran(['d2018' => 1, 'is_significant' => 'false', 'change_class' => 'stable']), 'is_significant'],
            'số kỳ xói lở lẻ' => ['transects', $stat(['consecutive_erosion_periods' => 1.5]), 'consecutive_erosion_periods'],
            // hotspots
            'thiếu severity' => ['hotspots', $hot(['severity' => null]), 'thiếu severity'],
            'severity chữ' => ['hotspots', $hot(['severity' => 'cao']), 'severity phải là số'],
            'năm hotspot chữ' => ['hotspots', $hot(['period_end_year' => 'nay']), 'period_end_year'],
            'notes là mảng' => ['hotspots', $hot(['notes' => ['a']]), 'notes phải là chuỗi'],
            'notes có NUL' => ['hotspots', $hot(['notes' => "a\0b"]), 'ký tự không hợp lệ'],
            // reference
            'thiếu description' => ['reference', $ref(['description' => null]), 'thiếu description'],
            'event_date sai' => ['reference', $ref(['event_date' => '01/08/2019']), 'event_date phải là ngày'],
            'danger_level sai' => ['reference', $ref(['danger_level' => 'rat_nguy_hiem']), 'danger_level phải là'],
            'length_m chữ' => ['reference', $ref(['length_m' => '85 m']), 'length_m phải là số'],
            'source dài' => ['reference', $ref(['source' => str_repeat('a', 256)]), 'dài quá 255'],
        ];
    }

    #[DataProvider('invalidContent')]
    public function test_invalid_content_is_422_naming_file_and_problem(string $layer, string $json, string $needle): void
    {
        $r = $this->import([$layer => $json], '1')->assertStatus(422);
        $this->assertSame(['message', 'errors'], array_keys($r->json()));
        $this->assertSame([$layer], array_keys($r->json('errors')));
        $this->assertStringStartsWith("{$layer}.geojson", $r->json("errors.{$layer}.0"));
        $this->assertStringContainsString($needle, $r->json("errors.{$layer}.0"));
    }

    /** Các dạng hợp lệ ít gặp: phải đi hết tới CSDL, không chỉ qua được bước kiểm tra. */
    public static function acceptedContent(): array
    {
        $ring = [[105, 10], [106, 10], [106, 11], [105.0, 10.0]];
        $hot = fn (array $g, array $p = []) => self::fc([self::feature($g, ['severity' => '1.5', ...$p])]);

        return [
            'BOM đầu file' => ['hotspots', "\xEF\xBB\xBF".$hot(self::POINT)],
            'MultiPoint' => ['hotspots', $hot(['type' => 'MultiPoint', 'coordinates' => [[105, 10], [106, 11]]])],
            'Polygon' => ['hotspots', $hot(['type' => 'Polygon', 'coordinates' => [$ring]])],
            'MultiPolygon' => ['hotspots', $hot(['type' => 'MultiPolygon', 'coordinates' => [[$ring]]])],
            'crs lạ bên trong geometry bị bỏ' => ['hotspots', $hot([...self::POINT, 'crs' => ['type' => 'name', 'properties' => ['name' => 'abc']]])],
            'ghi chú chỉ có NUL và khoảng trắng' => ['hotspots', $hot(self::POINT, ['notes' => " \0 "])],
            'crs EPSG:4326' => ['hotspots', self::fc([self::feature(self::POINT, ['severity' => 1])], ['crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:EPSG::4326']]])],
            'năm dạng số thực, ngày giờ ISO' => ['shorelines', self::fc([self::feature(self::LINE, ['year' => '2030', 'water_index' => 'mndwi', 'source_image_date' => '2030-01-02T00:00:00Z'])])],
            'thống kê toàn null trừ phân lớp' => ['transects', self::fc([self::feature(self::LINE, ['transect_code' => 12, 'distances' => ['2018' => '5.5'],
                'stats' => ['change_class' => 'stable', 'lrr_m_per_year' => null, 'is_significant' => null, 'consecutive_erosion_periods' => null]])])],
            'reference tối thiểu' => ['reference', self::fc([self::feature(self::POINT, ['description' => 'A', 'event_date' => null, 'danger_level' => null, 'length_m' => null, 'source' => null])])],
        ];
    }

    #[DataProvider('acceptedContent')]
    public function test_unusual_but_valid_content_reaches_the_database(string $layer, string $json): void
    {
        $this->import([$layer => $json])->assertOk()->assertJsonPath("counts.{$layer}", 1);
        $this->emulatePrepares();
        $this->import([$layer => $json])->assertOk();
    }

    public function test_errors_are_capped_per_file_and_reported_for_every_file(): void
    {
        $bad = array_fill(0, 40, self::feature(self::POINT, ['severity' => 'x']));
        $r = $this->import(['hotspots' => self::fc($bad), 'reference' => '{', 'shorelines' => self::validSet()['shorelines']])->assertStatus(422);
        $this->assertCount(11, $r->json('errors.hotspots'));
        $this->assertSame('hotspots.geojson: còn 30 lỗi khác chưa liệt kê.', $r->json('errors.hotspots.10'));
        $this->assertCount(1, $r->json('errors.reference'));
        $this->assertSame(0, $this->pg()->table('shorelines')->where('year', 2030)->count()); // file đúng cũng không được ghi
    }

    public function test_transects_need_a_baseline_in_database_or_upload(): void
    {
        $this->pg()->table('transects')->delete();
        $this->pg()->table('baseline')->delete();
        $set = self::validSet();
        $r = $this->import(['transects' => $set['transects']], '1')->assertStatus(422);
        $this->assertStringContainsString('chưa có đường cơ sở (baseline)', $r->json('errors.transects.0'));
        $this->import(['transects' => $set['transects'], 'baseline' => $set['baseline']])->assertOk();
    }

    // ---- Lỗi CSDL ----

    #[DataProvider('modes')]
    public function test_database_failure_rolls_back_everything_without_leaking_sql(string $dryRun): void
    {
        // Ràng buộc tạm (mất khi test rollback) giả lập lỗi mà bước kiểm tra không biết; lớp reference ghi cuối cùng.
        $this->pg()->statement("ALTER TABLE reference_landslide_events ADD CONSTRAINT tmp_import_chk CHECK (description <> 'Sạt lở') NOT VALID");
        $before = $this->snapshot();

        $r = $this->import(self::validSet(), $dryRun)->assertStatus(500);
        $r->assertExactJson(['message' => 'Nhập dữ liệu thất bại, không có thay đổi nào được ghi.']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, ActivityLog::count());
    }

    public static function modes(): array
    {
        return ['kiểm tra' => ['1'], 'ghi thật' => ['0']];
    }
}
