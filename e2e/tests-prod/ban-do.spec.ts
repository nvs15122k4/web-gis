import fs from 'node:fs';
import { test, expect, Page } from '@playwright/test';
import { getJson, openDeployedMap } from './helpers';

/*
 * Chức năng bản đồ ở chế độ production: KHÔNG có GeoServer, mọi lớp vẽ từ GeoJSON của API.
 * Thay cho các test trong tests/ gắn với 10 transect mẫu T01–T10 hoặc với WMS (mã test tương ứng ghi trong ngoặc).
 * Tên và số liệu lấy từ API lúc chạy, không ghi cứng.
 */
const tab = (page: Page, name: string) => page.click(`[role=tab][data-tab="${name}"]`);
const show = (page: Page, id: number) => page.evaluate((i) => { void (window as any).__webgis.showTransect(i); }, id);
const hash = (page: Page) => page.evaluate(() => location.hash);
const yearsOnMap = (page: Page) => page.evaluate(() => {
    const { map, layers } = (window as any).__webgis;
    return [...layers.years].filter(([, l]: any) => map.hasLayer(l) && l.getLayers().length > 0).map(([y]: any) => y).sort();
});

test.describe('Production: bản đồ GeoJSON', () => {
    test('PM01 (02, L02) mọi năm bật sẵn; tắt rồi bật một năm không ảnh hưởng năm khác', async ({ page, request }) => {
        const years: number[] = (await getJson(request, '/api/summary')).shorelines.years;
        const off = years[Math.floor(years.length / 2)];
        await openDeployedMap(page);
        await expect.poll(() => yearsOnMap(page)).toEqual(years);
        await page.locator(`.tick[data-year="${off}"]`).click();
        await expect(page.locator(`#year-${off}`)).not.toBeChecked();
        await expect.poll(() => yearsOnMap(page)).toEqual(years.filter((y) => y !== off));
        await page.locator(`.tick[data-year="${off}"]`).click();
        await expect.poll(() => yearsOnMap(page)).toEqual(years);
    });

    test('PM02 (03, L04, J03) so sánh năm đầu và cuối: hai màu khác nhau, không mất khi chọn transect, "bỏ" thì gỡ cả hai', async ({ page, request }) => {
        const { shorelines: { years }, transects: { max_erosion } } = await getJson(request, '/api/summary');
        await openDeployedMap(page);
        await tab(page, 'layers');
        await page.selectOption('#compare-a', String(years[0]));
        await page.selectOption('#compare-b', String(years.at(-1)));
        await page.click('#compare-apply');
        const state = () => page.evaluate(() => {
            const { map, layers } = (window as any).__webgis;
            return ['a', 'b'].map((k) => {
                const l = layers.compare[k];
                return l && map.hasLayer(l) && l.getLayers().length ? { year: l.getLayers()[0].feature.properties.year, color: l.options.style.color } : null;
            });
        });
        await expect.poll(async () => (await state()).map((s) => s?.year)).toEqual([years[0], years.at(-1)]);
        const [a, b] = await state();
        expect(a!.color).not.toBe(b!.color);
        await show(page, max_erosion.id);
        await expect(page.locator('#transect-code')).toHaveText(max_erosion.transect_code);
        expect(await state()).toEqual([a, b]);
        await page.click('#compare-clear');
        expect(await state()).toEqual([null, null]);
    });

    test('PM03 (14) lọc "chỉ có ý nghĩa thống kê": số transect trên bản đồ khớp API, bỏ lọc thì đủ lại', async ({ page, request }) => {
        const { total, significant } = (await getJson(request, '/api/summary')).transects;
        expect(significant).toBeLessThan(total);
        await openDeployedMap(page);
        await tab(page, 'layers');
        await page.locator('#layer-transects').check();
        const drawn = () => page.evaluate(() => (window as any).__webgis.layers.transects.getLayers().length);
        await expect.poll(drawn).toBe(total);
        await page.locator('#only-significant').check();
        await expect.poll(drawn).toBe(significant);
        await page.locator('#only-significant').uncheck();
        await expect.poll(drawn).toBe(total);
    });

    test('PM04 (04, U01) bấm chuột vào transect trên bản đồ: popup và thẻ chi tiết đúng mã đó', async ({ page, request }) => {
        const { id } = (await getJson(request, '/api/summary')).transects.max_accretion;
        const f = (await getJson(request, '/api/transects')).features.find((x: any) => x.id === id);
        await openDeployedMap(page);
        await tab(page, 'layers');
        await page.locator('#layer-transects').check();
        await expect.poll(() => page.evaluate(() => (window as any).__webgis.layers.transects.getLayers().length)).toBeGreaterThan(0);
        // Bấm ở 1/4 phía đất của transect để không trúng dải tốc độ, hotspot nằm dọc đường bờ.
        const [[x1, y1], [x2, y2]] = f.geometry.coordinates;
        const [lat, lng] = [y1 + (y2 - y1) * 0.25, x1 + (x2 - x1) * 0.25];
        const pt = await page.evaluate(([la, ln]) => {
            const { map } = (window as any).__webgis;
            map.setView([la, ln], 17, { animate: false });
            const p = map.latLngToContainerPoint([la, ln]);
            const r = map.getContainer().getBoundingClientRect();
            return { x: r.left + p.x, y: r.top + p.y };
        }, [lat, lng]);
        await page.mouse.click(pt.x, pt.y);
        await expect(page.locator('.leaflet-popup-content')).toContainText(f.properties.transect_code);
        await expect(page.locator('#transect-code')).toHaveText(f.properties.transect_code);
    });

    test('PM05 (F05, 15, 15b, J06, U03) thẻ chi tiết khớp API cho transect lùi nhất, bồi nhất và transect ổn định', async ({ page, request }) => {
        const { max_erosion, max_accretion } = (await getJson(request, '/api/summary')).transects;
        const stable = (await getJson(request, '/api/transects?change_class=stable')).features[0];
        await openDeployedMap(page);
        for (const [id, label] of [[max_erosion.id, /Lùi nhẹ|Lùi mạnh/], [max_accretion.id, 'Bồi'], [stable.id, 'Ổn định']] as [number, string | RegExp][]) {
            const { stats: s, transect_code } = await getJson(request, `/api/transects/${id}`);
            const history = await getJson(request, `/api/transects/${id}/history`);
            await show(page, id);
            await expect(page.locator('#transect-code')).toHaveText(transect_code);
            await expect(page.locator('#stat-class')).toHaveText(label);
            await expect(page.locator('#stat-epr')).toHaveText(`${Number(s.epr_m_per_year).toFixed(2)} m/năm`);
            await expect(page.locator('#stat-r2')).toHaveText(Number(s.r_squared).toFixed(3));
            await expect(page.locator('#stat-ci')).toHaveText(`±${Number(s.unc_lrr).toFixed(2)} m/năm`);
            await expect(page.locator('#stat-u')).toContainText(`±${Number(s.u_shoreline_avg).toFixed(1)} m`);
            await expect(page.locator('#stat-sig')).toHaveText(s.is_significant ? /^Có/ : /^Không/);
            await expect(page.locator('#stat-obs')).toHaveText(`${history.length} năm (${history[0].year}–${history.at(-1).year})`);
            await expect(page.locator('#history-chart')).toHaveAttribute('data-points', String(history.length));
        }
    });

    test('PM06 (09) transect thiếu năm: biểu đồ bỏ năm thiếu, không nội suy', async ({ page, request }) => {
        const { shorelines: { years } } = await getJson(request, '/api/summary');
        const yearly = await getJson(request, '/api/yearly-stats');
        const total = (await getJson(request, '/api/summary')).transects.total;
        expect(yearly.some((y: any) => y.transects < total), 'dữ liệu hiện tại có transect thiếu năm').toBe(true);
        // Điểm tốc độ đặt ở năm mới nhất có dữ liệu: transect dừng trước năm cuối là transect thiếu năm cuối.
        const point = (await getJson(request, '/api/rate-points')).features.find((f: any) => f.properties.year < years.at(-1));
        expect(point, 'có transect thiếu năm cuối').toBeDefined();
        const history = await getJson(request, `/api/transects/${point.id}/history`);
        expect(history.length).toBeLessThan(years.length);
        await openDeployedMap(page);
        await show(page, point.id);
        await expect(page.locator('#transect-code')).toHaveText(point.properties.transect_code);
        await expect(page.locator('#history-chart')).toHaveAttribute('data-years', history.map((h: any) => h.year).join(','));
    });

    test('PM07 (J04, J05, U04) chọn transect ghi t vào hash; đóng bằng nút hoặc Escape thì bỏ t', async ({ page, request }) => {
        const { id } = (await getJson(request, '/api/summary')).transects.max_erosion;
        await openDeployedMap(page);
        for (const close of [() => page.click('#inspector-close'), () => page.keyboard.press('Escape')]) {
            await show(page, id);
            await expect(page.locator('#inspector')).toBeVisible();
            await expect.poll(() => hash(page)).toContain(`t=${id}`);
            await close();
            await expect(page.locator('#inspector')).toBeHidden();
            await expect.poll(() => hash(page)).not.toContain('t=');
        }
    });

    test('PM08 (16, U05, U06, T01, T02) liên kết chia sẻ mở đúng khung nhìn và transect, tải lại vẫn giữ, tab khác độc lập', async ({ page, context, request }) => {
        const { id, transect_code } = (await getJson(request, '/api/summary')).transects.max_erosion;
        const view = () => page.evaluate(() => { const m = (window as any).__webgis.map; const c = m.getCenter(); return [m.getZoom(), +c.lat.toFixed(3), +c.lng.toFixed(3)]; });
        await openDeployedMap(page, `#map=16/10.54500/105.29000&t=${id}`);
        await expect(page.locator('#transect-code')).toHaveText(transect_code);
        expect(await view()).toEqual([16, 10.545, 105.29]);
        await page.reload();
        await page.waitForFunction(() => (window as any).__webgis?.map);
        await expect(page.locator('#transect-code')).toHaveText(transect_code);
        expect(await view()).toEqual([16, 10.545, 105.29]);
        const other = await context.newPage();
        await openDeployedMap(other);
        await expect(other.locator('#inspector')).toBeHidden();
        await expect(page.locator('#inspector')).toBeVisible();
    });

    test('PM09 (07, 17, 10) sạt lở tham chiếu: trong khung nhìn thì đủ sự kiện và popup, ngoài thì báo không có', async ({ page, request }) => {
        const events = (await getJson(request, '/api/reference-events')).features;
        await openDeployedMap(page, '#map=11/10.54500/105.29000');
        await tab(page, 'layers');
        await page.locator('#layer-reference').check();
        await expect(page.locator('#reference-status')).toHaveText(`${events.length} sự kiện trong khung nhìn`);
        const popups: string[] = await page.evaluate(() => (window as any).__webgis.layers.reference.getLayers().map((l: any) => {
            l.openPopup();
            return l.getPopup().getElement().textContent;
        }));
        for (const { properties: p } of events) {
            const text = popups.find((t) => t.includes(p.event_date ?? 'Đang cập nhật') && t.includes(p.description));
            expect(text, `popup của sự kiện ${p.id}`).toContain({ dac_biet_nguy_hiem: 'Đặc biệt nguy hiểm', nguy_hiem: 'Nguy hiểm', binh_thuong: 'Bình thường' }[p.danger_level as string]);
        }
        await page.evaluate(() => { (window as any).__webgis.map.setView([10.0, 106.0], 14, { animate: false }); });
        await expect(page.locator('#reference-status')).toContainText('Không có sự kiện tham chiếu');
        expect(await page.evaluate(() => (window as any).__webgis.layers.reference.getLayers().length)).toBe(0);
    });

    test('PM10 (18) đổi sang nền ảnh vệ tinh, nền luôn nằm dưới lớp dữ liệu', async ({ page }) => {
        await openDeployedMap(page);
        await page.locator('.leaflet-control-layers').hover();
        await page.getByLabel('Ảnh vệ tinh (Esri)').check();
        await expect(page.locator('.leaflet-basemap-pane img[src*="World_Imagery"]').first()).toBeAttached();
        const z = await page.evaluate(() => ['.leaflet-basemap-pane', '.leaflet-shorelines-pane'].map((s) => Number(getComputedStyle(document.querySelector(s)!).zIndex)));
        expect(z[0]).toBeLessThan(z[1]);
    });

    test('PM11 (21) khung nhìn đầu ở khu nghiên cứu; đi xa rồi bấm nút về thì trở lại', async ({ page }) => {
        const inArea = () => page.evaluate(() => { const c = (window as any).__webgis.map.getCenter(); return c.lat > 10.4 && c.lat < 10.62 && c.lng > 105.12 && c.lng < 105.42; });
        await openDeployedMap(page);
        await expect.poll(inArea).toBe(true);
        await page.evaluate(() => { (window as any).__webgis.map.setView([16.5, 112.0], 6, { animate: false }); });
        expect(await inArea()).toBe(false);
        await page.locator('.home-control').click();
        await expect.poll(inArea).toBe(true);
    });

    test('PM12 (J01, J02, F07) tải GeoJSON và CSV từ tab chia sẻ: đủ số transect', async ({ page, request }) => {
        const { total } = (await getJson(request, '/api/summary')).transects;
        await openDeployedMap(page);
        await tab(page, 'share');
        const download = async (format: string) => {
            const [dl] = await Promise.all([page.waitForEvent('download'), page.locator(`#panel-share .downloads a[href="/api/export/transects.${format}"]`).click()]);
            return fs.readFileSync((await dl.path())!, 'utf8');
        };
        expect(JSON.parse(await download('geojson')).features).toHaveLength(total);
        expect((await download('csv')).trim().split('\n')).toHaveLength(total + 1);
    });

    test('PM13 (13, F01, 19, N06) số liệu tổng quan và trang Phương pháp khớp API', async ({ page, request }) => {
        const { transects: t } = await getJson(request, '/api/summary');
        await openDeployedMap(page);
        await expect(page.locator('#kpi-transects')).toHaveText(String(t.total));
        await expect(page.locator('#summary-body')).toContainText(`${t.significant}/${t.total} transect`);
        await expect(page.locator('#summary-body')).toContainText(t.max_erosion.transect_code);
        await page.goto('/gioi-thieu');
        await expect(page.locator('td[data-layer="transects"]')).toHaveText(`${t.total} bản ghi`);
    });
});
