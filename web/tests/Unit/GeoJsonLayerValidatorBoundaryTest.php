<?php

namespace Tests\Unit;

use App\Services\GeoJsonLayerValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Giá trị biên và cận biên của file GeoJSON nhập ở /admin: đúng biên được nhận, vượt một bước nhỏ nhất bị từ chối. */
class GeoJsonLayerValidatorBoundaryTest extends TestCase
{
    private const LINE = ['type' => 'LineString', 'coordinates' => [[105.2, 10.6], [105.21, 10.6]]];

    private static function errors(string $layer, array $properties, array $geometry = self::LINE, int $copies = 1): array
    {
        $feature = ['type' => 'Feature', 'geometry' => $geometry, 'properties' => $properties];
        $json = json_encode(['type' => 'FeatureCollection', 'features' => array_fill(0, $copies, $feature)]);

        return (new GeoJsonLayerValidator)->validate($layer, $json, 'f.geojson')['errors'];
    }

    public static function cases(): array
    {
        $shore = fn ($year) => ['shorelines', ['year' => $year, 'water_index' => 'MNDWI']];
        $date = fn ($d) => ['shorelines', ['year' => 2024, 'water_index' => 'MNDWI', 'source_image_date' => $d]];
        $code = fn ($n) => ['transects', ['transect_code' => str_repeat('A', $n), 'd2018' => 1]];
        $dist = fn ($d) => ['transects', ['transect_code' => 'W1', 'd2018' => $d]];
        $distYear = fn ($y) => ['transects', ['transect_code' => 'W1', 'distances' => [$y => 1]]];
        $periods = fn ($n) => ['transects', ['transect_code' => 'W1', 'distances' => ['2018' => 1],
            'stats' => ['change_class' => 'stable', 'consecutive_erosion_periods' => $n]]];
        $point = fn ($lng, $lat) => ['hotspots', ['severity' => 1], ['type' => 'Point', 'coordinates' => [$lng, $lat]]];
        $source = fn ($n) => ['reference', ['description' => 'A', 'source' => str_repeat('ạ', $n)]];
        $line = fn ($n) => ['baseline', [], ['type' => 'LineString', 'coordinates' => array_slice([[105, 10], [105, 11], [105, 12]], 0, $n)]];
        $ring = fn ($c) => ['hotspots', ['severity' => 1], ['type' => 'Polygon', 'coordinates' => [$c]]];

        return [
            'năm 1899' => [false, ...$shore(1899)], 'năm 1900' => [true, ...$shore(1900)], 'năm 1901' => [true, ...$shore(1901)],
            'năm 2099' => [true, ...$shore(2099)], 'năm 2100' => [true, ...$shore(2100)], 'năm 2101' => [false, ...$shore(2101)],
            '29/2 năm nhuận' => [true, ...$date('2024-02-29')], '29/2 năm thường' => [false, ...$date('2023-02-29')],
            'ngày 31/12' => [true, ...$date('2024-12-31')], 'ngày 32/12' => [false, ...$date('2024-12-32')],
            'tháng 0' => [false, ...$date('2024-00-01')], 'tháng 13' => [false, ...$date('2024-13-01')],
            'mã 0 ký tự' => [false, ...$code(0)], 'mã 1 ký tự' => [true, ...$code(1)],
            'mã 40 ký tự' => [true, ...$code(40)], 'mã 41 ký tự' => [false, ...$code(41)],
            'khoảng cách 1e6' => [true, ...$dist(1000000)], 'khoảng cách 1e6+0,01' => [false, ...$dist(1000000.01)],
            'khoảng cách -1e6' => [true, ...$dist(-1000000)], 'khoảng cách -1e6-0,01' => [false, ...$dist(-1000000.01)],
            'khoảng cách 0' => [true, ...$dist(0)],
            'distances năm 1899' => [false, ...$distYear('1899')], 'distances năm 1900' => [true, ...$distYear('1900')],
            'distances năm 2100' => [true, ...$distYear('2100')], 'distances năm 2101' => [false, ...$distYear('2101')],
            'giai đoạn -1' => [false, ...$periods(-1)], 'giai đoạn 0' => [true, ...$periods(0)],
            'giai đoạn 32767' => [true, ...$periods(32767)], 'giai đoạn 32768' => [false, ...$periods(32768)],
            'kinh độ 100,999999' => [false, ...$point(100.999999, 10)], 'kinh độ 101' => [true, ...$point(101, 10)],
            'kinh độ 118' => [true, ...$point(118, 10)], 'kinh độ 118,000001' => [false, ...$point(118.000001, 10)],
            'vĩ độ 5,999999' => [false, ...$point(105, 5.999999)], 'vĩ độ 6' => [true, ...$point(105, 6)],
            'vĩ độ 24' => [true, ...$point(105, 24)], 'vĩ độ 24,000001' => [false, ...$point(105, 24.000001)],
            'nguồn 255 ký tự có dấu' => [true, ...$source(255)], 'nguồn 256 ký tự có dấu' => [false, ...$source(256)],
            'đường 1 điểm' => [false, ...$line(1)], 'đường 2 điểm' => [true, ...$line(2)],
            'vòng 3 điểm' => [false, ...$ring([[105, 10], [106, 10], [105, 10]])],
            'vòng 4 điểm khép kín' => [true, ...$ring([[105, 10], [106, 10], [106, 11], [105, 10]])],
        ];
    }

    #[DataProvider('cases')]
    public function test_boundary(bool $accepted, string $layer, array $properties, array $geometry = self::LINE): void
    {
        $errors = self::errors($layer, $properties, $geometry);
        $this->assertCount($accepted ? 0 : 1, $errors, implode("\n", $errors));
    }

    public function test_baseline_count_boundary(): void
    {
        $this->assertSame([], self::errors('baseline', []));
        $this->assertSame(['f.geojson: baseline phải có đúng 1 đối tượng LineString, file có 2.'], self::errors('baseline', [], copies: 2));
    }

    /** Đúng 10 lỗi thì liệt kê hết; lỗi thứ 11 chỉ được đếm. */
    public function test_error_cap_boundary(): void
    {
        $this->assertCount(10, self::errors('hotspots', ['severity' => 'x'], copies: 10));
        $eleven = self::errors('hotspots', ['severity' => 'x'], copies: 11);
        $this->assertCount(11, $eleven);
        $this->assertSame('f.geojson: còn 1 lỗi khác chưa liệt kê.', $eleven[10]);
    }
}
