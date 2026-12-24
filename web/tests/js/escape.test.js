import { beforeAll, describe, expect, it, vi } from 'vitest';
import { IMPORTED_EVENT } from '../../resources/js/import-data';

const EVIL = '<img src=x onerror=alert(1)>';
const row = (code) => ({ id: 1, type: 'Feature', geometry: { type: 'LineString', coordinates: [[105.29, 10.54], [105.291, 10.541]] }, properties: { transect_code: code, change_class: 'stable' } });
const fc = (code) => ({ type: 'FeatureCollection', features: [row(code)] });
const ok = (body) => ({ ok: true, status: 200, json: async () => body });
const settle = () => new Promise((r) => setTimeout(r, 20));

describe('chữ từ GeoJSON nhập vào không thành HTML', () => {
    beforeAll(() => { window.WEBGIS = { geoserver: null, years: { available: [2018], all: [2018] } }; });

    it('popup transect', async () => {
        const { popupHtml } = await import('../../resources/js/transect-panel');
        document.body.innerHTML = popupHtml({ transect_code: EVIL });
        expect(document.querySelector('img')).toBeNull();
        expect(document.querySelector('strong').textContent).toBe(EVIL);
    });

    it('danh sách hotspot', async () => {
        const { loadHotspots } = await import('../../resources/js/layers');
        document.body.innerHTML = '<p id="hotspot-count"></p><ul id="hotspot-list"></ul>';
        globalThis.fetch = vi.fn().mockResolvedValue(ok({ type: 'FeatureCollection', features: [{ ...row('T1'), properties: { notes: EVIL, severity: 3 } }] }));
        await loadHotspots(1);
        expect(document.querySelector('#hotspot-list img')).toBeNull();
        expect(document.querySelector('#hotspot-list span').textContent).toBe(EVIL);
        delete globalThis.fetch;
    });

    it('bảng thuộc tính; nhập xong thì trang quản trị tải lại transect và trạng thái, bỏ qua cache', async () => {
        document.body.innerHTML = `<dl id="admin-status"></dl><div id="admin-map"></div>
            <section id="attr-table" hidden><span data-attr-count></span><table><thead data-attr-head></thead><tbody data-attr-body></tbody></table></section>`;
        let code = 'T0001';
        globalThis.fetch = vi.fn(async (url) => ok(url.startsWith('/api/transects') ? fc(code) : { data: { transects: 1 }, geoserver: null }));
        const { initAdminMap } = await import('../../resources/js/admin-map');
        if (!document.querySelector('#admin-map.leaflet-container')) initAdminMap();
        await settle();
        expect(document.querySelector('[data-attr-body] td').textContent).toBe('T0001');

        code = EVIL;
        fetch.mockClear();
        document.dispatchEvent(new CustomEvent(IMPORTED_EVENT));
        await settle();
        const urls = fetch.mock.calls.map(([u]) => u);
        expect(urls).toEqual([expect.stringMatching(/^\/api\/status\?_=\d+$/), expect.stringMatching(/^\/api\/transects\?_=\d+$/)]);
        expect(document.querySelector('[data-attr-body] td').textContent).toBe(EVIL);
        expect(document.querySelector('[data-attr-body] img')).toBeNull();
        delete globalThis.fetch;
    });
});
