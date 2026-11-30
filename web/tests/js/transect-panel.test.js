import { beforeAll, describe, expect, it } from 'vitest';
import { UPDATING } from '../../resources/js/status';

let periodsText;
beforeAll(async () => {
    // layers.js đọc window.WEBGIS khi nạp module: chế độ GeoJSON (không GeoServer) là đủ.
    window.WEBGIS = { geoserver: {}, years: { all: [], available: [] } };
    ({ periodsText } = await import('../../resources/js/transect-panel'));
});

describe('periodsText', () => {
    it.each([
        [3, '3 giai đoạn (4 mốc năm)'],
        [2, '2 giai đoạn (3 mốc năm)'],
        [1, '1 giai đoạn (2 mốc năm)'],
        [0, '0'],
    ])('%s giai đoạn giảm liên tục → "%s" (khớp tiêu chí theo mốc năm ở trang Phương pháp)', (n, expected) => {
        // Act + Assert
        expect(periodsText(n)).toBe(expected);
    });

    it('thiếu số liệu thì hiện "Đang cập nhật"', () => {
        expect(periodsText(null)).toContain(UPDATING);
        expect(periodsText(undefined)).toContain(UPDATING);
    });
});
