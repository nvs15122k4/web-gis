import { test, expect, devices, Page } from '@playwright/test';
import { collect, getJson, openDeployedMap } from './helpers';

/*
 * Độ bền lúc trình diễn (chỉ đọc): nhiều người cùng vào, API lỗi/chậm, dịch vụ nền bên ngoài chết, thao tác bừa.
 * Lỗi của API được giả lập trong trình duyệt (page.route), không đụng máy chủ thật.
 */
const API = /\/api\//;
const BOOT = ['/', '/api/summary', '/api/status', '/api/transects', '/api/erosion-hotspots', '/api/yearly-stats',
    '/api/rate-points', '/api/config/layers', '/api/config/thresholds', '/yeu-thich/ma', '/api/shorelines?tolerance=0.01'];

/** Lỗi JavaScript không được bắt (khác với dòng console do fetch thất bại). */
function crashes(page: Page) {
    const list: string[] = [];
    page.on('pageerror', (e) => list.push(e.message));
    return list;
}

test.describe('Tải đồng thời', () => {
    test.describe.configure({ mode: 'serial' });
    test.setTimeout(180_000);

    // bust = true thêm tham số ngẫu nhiên nên CDN không đỡ được: mọi yêu cầu tới hàm PHP và Supabase.
    for (const [users, bust] of [[10, false], [30, false], [60, false], [10, true], [30, true], [60, true]] as const) {
        test(`PL01 ${users} người gọi song song mỗi đường dẫn${bust ? ', bỏ qua cache CDN' : ''}: đều 200`, async ({ playwright, baseURL }) => {
            // Mỗi người một hũ cookie riêng như trình duyệt thật; dùng chung thì cookie phiên dồn lại quá 32 KB (494).
            const people = await Promise.all(Array.from({ length: users }, () => playwright.request.newContext({ baseURL })));
            const failed: string[] = [];
            const times: number[] = [];
            for (const path of BOOT) {
                await Promise.all(Array.from({ length: users }, async (_, i) => {
                    const url = bust ? `${path}${path.includes('?') ? '&' : '?'}_=${Date.now()}-${i}` : path;
                    const t = Date.now();
                    const res = await people[i].get(url, { timeout: 30_000 }).catch((e) => e as Error);
                    times.push(Date.now() - t);
                    if (res instanceof Error) failed.push(`${path}: ${res.message.split('\n')[0]}`);
                    else if (res.status() !== 200) failed.push(`${res.status()} ${path}`);
                }));
            }
            await Promise.all(people.map((p) => p.dispose()));
            times.sort((a, b) => a - b);
            const at = (q: number) => times[Math.floor((times.length - 1) * q)];
            console.log(`PL01 users=${users} bust=${bust} n=${times.length} p50=${at(0.5)}ms p95=${at(0.95)}ms max=${at(1)}ms lỗi=${failed.length}`);
            expect(failed).toEqual([]);
            expect(at(0.95), 'p95 (ms)').toBeLessThan(10_000);
        });
    }

    test('PL02 20 người mở bản đồ cùng lúc: ai cũng thấy dữ liệu', async ({ browser, baseURL }) => {
        const out = await Promise.all(Array.from({ length: 20 }, async () => {
            const context = await browser.newContext({ baseURL: baseURL! });
            const page = await context.newPage();
            const seen = collect(page, baseURL!);
            const t = Date.now();
            try {
                await page.goto('/', { timeout: 60_000 });
                await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/, { timeout: 60_000 });
                return { ms: Date.now() - t, bad: seen.badResponses };
            } finally {
                await context.close();
            }
        }));
        console.log(`PL02 chậm nhất ${Math.max(...out.map((o) => o.ms))}ms`);
        expect(out.flatMap((o) => o.bad)).toEqual([]);
    });
});

test.describe('API hỏng hoặc chậm (giả lập)', () => {
    /** Phản hồi khi CSDL có bảng nhưng chưa có dữ liệu, đúng cấu trúc từng controller. */
    const emptyBody = (path: string) => {
        if (path === '/api/summary') return { transects: { total: 0, significant: 0, by_class: { accretion: 0, stable: 0, mild_erosion: 0, severe_erosion: 0 }, max_erosion: null, max_accretion: null }, shorelines: { years: [], count: 0 }, hotspots: { count: 0, length_m: 0 }, reference_events: { count: 0, by_level: {} } };
        if (path === '/api/status') return { mysql: true, postgis: true, geoserver: null, data: { shorelines: 0, transects: 0, hotspots: 0, reference_events: 0 } };
        if (/yearly-stats|config\//.test(path)) return [];
        return { type: 'FeatureCollection', features: [] };
    };
    const faults: [string, (r: import('@playwright/test').Route) => Promise<void>][] = [
        ['503 đang cập nhật', (r) => r.fulfill({ status: 503, json: { message: 'Dữ liệu đang cập nhật.' } })],
        ['500 trang HTML', (r) => r.fulfill({ status: 500, contentType: 'text/html', body: '<h1>Server Error</h1>' })],
        ['mất mạng', (r) => r.abort('internetdisconnected')],
        ['CSDL rỗng', (r) => r.fulfill({ json: emptyBody(new URL(r.request().url()).pathname) })],
    ];
    for (const [name, fault] of faults) {
        test(`PF01 mọi API ${name}: trang vẫn dựng, đổi tab được, không sập JavaScript`, async ({ page }) => {
            const errors = crashes(page);
            await page.route(API, fault);
            await page.goto('/');
            await page.waitForFunction(() => (window as any).__webgis?.map);
            for (const tab of ['layers', 'hotspots', 'share']) {
                await page.click(`[role=tab][data-tab="${tab}"]`);
                await expect(page.locator(`[role=tab][data-tab="${tab}"]`)).toHaveAttribute('aria-selected', 'true');
            }
            await page.waitForTimeout(1500);
            expect(errors).toEqual([]);
        });
    }

    test('PF02 API chậm 8 giây: trang dùng được ngay, dữ liệu về sau đó', async ({ page }) => {
        const errors = crashes(page);
        await page.route(API, async (r) => { await new Promise((ok) => setTimeout(ok, 8000)); await r.continue(); });
        await page.goto('/');
        await page.waitForFunction(() => (window as any).__webgis?.map, null, { timeout: 7000 });
        await page.click('[role=tab][data-tab="hotspots"]');
        await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/, { timeout: 30_000 });
        expect(errors).toEqual([]);
    });

    test('PF03 API lỗi một lần rồi khỏi: tải lại trang là có dữ liệu', async ({ page }) => {
        await page.route(API, (r) => r.fulfill({ status: 503, json: {} }));
        await page.goto('/');
        await page.waitForFunction(() => (window as any).__webgis?.map);
        await page.unroute(API);
        await page.reload();
        await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/);
    });

    test('PF04 mọi dịch vụ bên ngoài bị chặn (Vietmap, OSM, Esri, font): dữ liệu vẫn hiện', async ({ page, baseURL }) => {
        const errors = crashes(page);
        await page.route((u) => u.origin !== new URL(baseURL!).origin && u.protocol.startsWith('http'), (r) => r.abort());
        await openDeployedMap(page);
        await expect.poll(() => page.locator('.leaflet-shorelines-pane path').count()).toBeGreaterThan(0);
        expect(errors).toEqual([]);
    });
});

test.describe('Người dùng thao tác bừa', () => {
    test('PU00 phản hồi của transect chọn trước về muộn: không đè lên transect chọn sau', async ({ page, request }) => {
        const [first, second] = (await getJson(request, '/api/transects')).features;
        await openDeployedMap(page);
        await page.route(new RegExp(`/api/transects/${first.id}(/history)?$`), async (r) => { await new Promise((ok) => setTimeout(ok, 3000)); await r.continue(); });
        const late = page.waitForResponse((r) => r.url().endsWith(`/api/transects/${first.id}/history`));
        await page.evaluate(([a, b]) => { const show = (window as any).__webgis.showTransect; void show(a); void show(b); }, [first.id, second.id]);
        await expect(page.locator('#transect-code')).toHaveText(second.properties.transect_code);
        await late;
        await page.waitForTimeout(1000);
        await expect(page.locator('#transect-code')).toHaveText(second.properties.transect_code);
    });

    test('PU06 nhập ngưỡng và bấm Lọc khi ngưỡng mặc định chưa về: lọc đúng số đã nhập, không bị ghi đè', async ({ page }) => {
        let release = () => {};
        const held = new Promise<void>((ok) => { release = ok; });
        await page.route('**/api/config/thresholds', async (r) => { await held; await r.continue(); });
        await page.goto('/');
        await page.waitForFunction(() => (window as any).__webgis?.map);
        await page.click('[role=tab][data-tab="hotspots"]');
        await page.fill('#min-rate', '3');
        await page.click('#apply-filter');
        await expect(page.locator('#hotspot-count')).toContainText('từ 3 m/năm');
        const late = page.waitForResponse('**/api/config/thresholds');
        release();
        await late;
        await page.waitForTimeout(500);
        await expect(page.locator('#min-rate')).toHaveValue('3');
        await expect(page.locator('#hotspot-count')).toContainText('từ 3 m/năm');
    });

    test('PU01 liên kết chia sẻ hỏng: bản đồ vẫn mở', async ({ page }) => {
        const errors = crashes(page);
        for (const hash of ['#map=abc', '#map=//', '#map=999/999/999', '#map=-5/-91/-181', '#map=15/NaN/NaN&t=abc',
            '#t=99999999999999999999', '#%E0%A4%A', '#<img src=x onerror=alert(1)>', `#map=${'9'.repeat(5000)}`]) {
            await page.goto('about:blank');
            await openDeployedMap(page, hash);
            const center = await page.evaluate(() => (window as any).__webgis.map.getCenter());
            expect(Number.isFinite(center.lat) && Number.isFinite(center.lng), hash.slice(0, 40)).toBe(true);
        }
        expect(errors).toEqual([]);
    });

    test('PU02 localStorage chứa rác hoặc bị chặn: bản đồ vẫn mở', async ({ page, browser, baseURL }) => {
        const errors = crashes(page);
        await openDeployedMap(page);
        await page.evaluate(() => { for (const k of ['webgis_basemap', ...Object.keys(localStorage)]) localStorage.setItem(k, '{rác'); });
        await page.reload();
        await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/);
        const context = await browser.newContext({ baseURL: baseURL! });
        await context.addInitScript(() => Object.defineProperty(window, 'localStorage', { get() { throw new DOMException('chặn', 'SecurityError'); } }));
        const blocked = await context.newPage();
        const blockedErrors = crashes(blocked);
        await openDeployedMap(blocked);
        await context.close();
        expect([...errors, ...blockedErrors]).toEqual([]);
    });

    test('PU03 bấm liên tục tab, năm, lớp; bấm transect dồn dập: thẻ đúng transect cuối', async ({ page, request, baseURL }) => {
        const seen = collect(page, baseURL!);
        const features = (await getJson(request, '/api/transects')).features.slice(0, 25);
        await openDeployedMap(page);
        for (let i = 0; i < 30; i++) await page.click(`[role=tab][data-tab="${['layers', 'hotspots', 'share'][i % 3]}"]`);
        await page.click('[role=tab][data-tab="layers"]');
        for (let i = 0; i < 20; i++) {
            await page.locator('.tick').nth(i % 3).click();
            await page.locator('#layer-transects').click();
        }
        await page.evaluate((ids) => { for (const id of ids) void (window as any).__webgis.showTransect(id); }, features.map((f: any) => f.id));
        await expect(page.locator('#transect-code')).toHaveText(features.at(-1).properties.transect_code);
        expect(seen.badResponses).toEqual([]);
        expect(seen.appErrors()).toEqual([]);
    });

    test('PU04 ô tìm kiếm với chuỗi độc hại, rất dài, ký tự lạ: không chạy mã, không sập', async ({ page }) => {
        const errors = crashes(page);
        let dialogs = 0;
        page.on('dialog', (d) => { dialogs++; void d.dismiss(); });
        await openDeployedMap(page);
        const input = page.locator('#map-search input');
        for (const q of ['<img src=x onerror=alert(1)>', "'; DROP TABLE transects;--", '.*+?^${}()|[]\\', 'a'.repeat(5000), '🌊🌊🌊', '   ', '999999, 999999']) {
            await input.fill(q);
            await input.press('Enter');
            await input.press('Escape');
        }
        expect(dialogs).toBe(0);
        expect(errors).toEqual([]);
    });

    for (const [name, device] of [['iPhone SE', devices['iPhone SE']], ['Pixel 7 ngang', devices['Pixel 7 landscape']], ['iPad', devices['iPad (gen 7)']]] as const) {
        test(`PU05 ${name}: các trang không tràn ngang, bản đồ có dữ liệu`, async ({ browser, baseURL }) => {
            const { defaultBrowserType: _, ...opts } = device;
            const context = await browser.newContext({ ...opts, baseURL: baseURL! });
            const page = await context.newPage();
            const errors = crashes(page);
            for (const path of ['/gioi-thieu', '/huong-dan', '/dang-nhap', '/dang-ky', '/']) {
                await page.goto(path);
                expect(await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth), path).toBeLessThanOrEqual(0);
            }
            await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/);
            expect(errors).toEqual([]);
            await context.close();
        });
    }
});

test.describe('Máy chủ với đầu vào kỳ quặc', () => {
    test('PS01 tham số sai kiểu hoặc quá dài không gây 5xx', async ({ request }) => {
        const bad: string[] = [];
        for (const q of ['shorelines?year[a][b]=1', 'shorelines?tolerance[]=1', 'shorelines?year=%00', 'transects?bbox[]=1', 'transects?bbox=NaN,NaN,NaN,NaN',
            'transects?bbox=1e999,0,1,1', 'transects?change_class[]=x', 'transects?change_class=%00', 'erosion-hotspots?min_rate[]=1', 'erosion-hotspots?min_rate=1e999',
            `reference-events?bbox=${'a'.repeat(3000)}`, 'rate-points?bbox[]=1']) {
            const res = await request.get(`/api/${q}`);
            if (res.status() >= 500) bad.push(`${res.status()} ${q.slice(0, 60)}`);
        }
        expect(bad).toEqual([]);
    });

    test('PS02 không lộ file cấu hình, mã nguồn, log', async ({ request }) => {
        for (const path of ['/.env', '/.git/config', '/composer.json', '/vendor/autoload.php', '/storage/logs/laravel.log', '/api/index.php']) {
            expect((await request.get(path)).status(), path).toBe(404);
        }
    });
});
