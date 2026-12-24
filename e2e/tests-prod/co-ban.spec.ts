import { test, expect } from '@playwright/test';
import { collect, getJson, layerSizes, openDeployedMap } from './helpers';

/* Kiểm tra cơ bản sau khi triển khai (chỉ đọc). Giá trị mong đợi suy từ API hoặc README, không ghi cứng số liệu của một lần nhập. */
test.describe('Production: cơ bản', () => {
    for (const path of ['/', '/gioi-thieu', '/huong-dan', '/quy-trinh-qgis', '/dang-nhap', '/dang-ky']) {
        test(`PC01 ${path}: 200, có h1/tiêu đề, không lỗi console, không 4xx/5xx của ứng dụng`, async ({ page, baseURL }) => {
            const seen = collect(page, baseURL!);
            const res = await page.goto(path, { waitUntil: 'load' });
            expect(res!.status()).toBe(200);
            await expect(page.locator('html')).toHaveAttribute('lang', 'vi');
            await expect(page).toHaveTitle(/\S/);
            await expect(page.locator('header.appbar')).toBeVisible();
            expect(seen.badResponses).toEqual([]);
            expect(seen.appErrors()).toEqual([]);
        });
    }

    test('PC02 http chuyển sang https; /healthz báo ok; trang lạ 404 không lộ stack trace', async ({ request, baseURL }) => {
        const plain = await request.get(baseURL!.replace('https:', 'http:') + '/healthz', { maxRedirects: 0 });
        expect([301, 308]).toContain(plain.status());
        expect(plain.headers().location).toMatch(/^https:\/\//);
        expect(await getJson(request, '/healthz')).toEqual({ status: 'ok' });
        const missing = await request.get('/khong-co-trang-nay');
        expect(missing.status()).toBe(404);
        expect(await missing.text()).not.toMatch(/Illuminate\\|vendor\/|Stack trace/);
    });

    test('PC03 số bản ghi khớp nhau giữa /api/status, /api/summary, API lớp và file tải GeoJSON/CSV', async ({ request }) => {
        const status = await getJson(request, '/api/status');
        expect(status).toMatchObject({ mysql: true, postgis: true });
        const sizes = await layerSizes(request);
        for (const [k, n] of Object.entries(sizes)) expect(n, `${k} không được rỗng`).toBeGreaterThan(0);
        expect(status.data).toEqual({ shorelines: sizes.shorelines, transects: sizes.transects, hotspots: sizes.hotspots, reference_events: sizes.reference });

        const summary = await getJson(request, '/api/summary');
        expect(summary.transects.total).toBe(sizes.transects);
        expect(Object.values<number>(summary.transects.by_class).reduce((a, b) => a + b, 0)).toBe(sizes.transects);
        for (const [layer, n] of Object.entries(sizes)) {
            const fc = await getJson(request, `/api/export/${layer}.geojson`);
            expect(fc.features, `${layer}.geojson`).toHaveLength(n);
            const csv = await request.get(`/api/export/${layer}.csv`);
            expect(csv.status()).toBe(200);
            expect(csv.headers()['content-type']).toContain('text/csv');
            expect((await csv.body()).subarray(0, 3)).toEqual(Buffer.from([0xef, 0xbb, 0xbf])); // BOM cho Excel
        }
    });

    test('PC04 bản đồ tải xong, chọn transect lùi mạnh nhất: thẻ chi tiết và biểu đồ khớp API', async ({ page, request, baseURL }) => {
        const seen = collect(page, baseURL!);
        await openDeployedMap(page);
        const { id, transect_code } = (await getJson(request, '/api/summary')).transects.max_erosion;
        await page.evaluate((i) => (window as any).__webgis.showTransect(i), id);
        await expect(page.locator('#transect-code')).toHaveText(transect_code);
        const { stats } = await getJson(request, `/api/transects/${id}`);
        await expect(page.locator('#stat-lrr')).toHaveText(`${Number(stats.lrr_m_per_year).toFixed(2)} m/năm`);
        await expect(page.locator('#stat-nsm')).toHaveText(`${Number(stats.nsm_m).toFixed(2)} m`);
        const history = await getJson(request, `/api/transects/${id}/history`);
        await expect(page.locator('#history-chart')).toHaveAttribute('data-years', history.map((h: any) => h.year).join(','));
        expect(seen.badResponses).toEqual([]);
        expect(seen.appErrors()).toEqual([]);
    });

    test('PC05 tìm mã transect: gợi ý có mã đó, chọn thì mở đúng thẻ', async ({ page, request }) => {
        const features = (await getJson(request, '/api/transects')).features;
        const code = features[features.length - 1].properties.transect_code;
        await openDeployedMap(page);
        await page.fill('#map-search input', code);
        await page.locator('#map-search .search-results').getByRole('button', { name: code, exact: true }).click();
        await expect(page.locator('#transect-code')).toHaveText(code);
    });

    for (const path of ['/admin', '/bao-cao', '/yeu-thich']) {
        test(`PC06 khách vào ${path} bị chuyển tới /dang-nhap`, async ({ page }) => {
            await page.goto(path);
            await expect(page).toHaveURL(/\/dang-nhap$/);
            await expect(page.locator('#session-login-form')).toBeVisible();
        });
    }

    // Nếu phân quyền hỏng, các lệnh dưới đây vẫn không đổi dữ liệu: ngưỡng gửi đúng giá trị đang có, nhập là dry_run không kèm file.
    test('PC07 API ghi từ chối khách và token giả (401), ngưỡng và số bản ghi không đổi', async ({ request }) => {
        const before = { t: await getJson(request, '/api/config/thresholds'), n: await layerSizes(request) };
        const cfg = before.t.find((c: any) => c.key === 'min_erosion_rate');
        for (const auth of [{}, { Authorization: 'Bearer 1|token-gia' }] as Record<string, string>[]) {
            const headers = { Accept: 'application/json', ...auth };
            expect((await request.put('/api/admin/config/thresholds/min_erosion_rate', { data: { value: cfg.value }, headers })).status()).toBe(401);
            expect((await request.put('/api/admin/config/layers/transects', { data: {}, headers })).status()).toBe(401);
            expect((await request.post('/api/admin/import', { multipart: { dry_run: '1' }, headers })).status(), 'API nhập GeoJSON (404 = bản mới chưa lên)').toBe(401);
        }
        expect({ t: await getJson(request, '/api/config/thresholds'), n: await layerSizes(request) }).toEqual(before);
    });
});
