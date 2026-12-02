import { test, expect } from '@playwright/test';
import { openMap, openTab } from './helpers';
import { appErrors, loginViaForm } from './helpers-journey';

const VIEWPORTS = [
    { name: '320', width: 320, height: 640, mobile: true },
    { name: '768', width: 768, height: 900, mobile: true },
    { name: '1440', width: 1440, height: 900, mobile: false },
];

for (const vp of VIEWPORTS) {
    test.describe(`Viewport ${vp.name}px`, () => {
        test.use({ viewport: { width: vp.width, height: vp.height } });

        test(`V01 ${vp.name}: bản đồ hiển thị, không tràn ngang, không lỗi console`, { tag: ['@responsive'] }, async ({ page }) => {
            const errors = await openMap(page);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
            const box = await page.locator('#map').boundingBox();
            expect(box!.width).toBeGreaterThan(vp.width * 0.4);
            expect(box!.height).toBeGreaterThan(200);
            expect(appErrors(errors)).toEqual([]);
        });

        test(`V02 ${vp.name}: tab và sidebar dùng được, chọn transect mở chi tiết`, { tag: ['@responsive'] }, async ({ page }) => {
            await openMap(page);
            if (vp.width < 600) {
                await page.click('#sidebar-toggle');
                await expect(page.locator('#sidebar')).not.toHaveClass(/collapsed/);
            }
            await openTab(page, 'hotspots');
            await expect(page.locator('#panel-hotspots')).toBeVisible();
            const t = await page.request.get('/api/transects').then((r) => r.json());
            await page.evaluate((id) => (window as any).__webgis.showTransect(id), t.features[0].properties.id);
            await expect(page.locator('#inspector')).toBeVisible();
            // thẻ chi tiết trượt vào bằng hoạt ảnh (panel-in-*): đợi hoạt ảnh xong rồi mới đo vị trí cuối
            await expect.poll(async () => { const b = await page.locator('#inspector').boundingBox(); return b!.x + b!.width; }).toBeLessThanOrEqual(vp.width + 1);
            const ins = await page.locator('#inspector').boundingBox();
            expect(ins!.x).toBeGreaterThanOrEqual(-1);
        });

        test(`V03 ${vp.name}: trang giới thiệu và quản trị không tràn ngang`, { tag: ['@responsive'] }, async ({ page }) => {
            await loginViaForm(page);
            for (const p of ['/gioi-thieu', '/admin']) {
                await page.goto(p);
                // Khi tràn, báo luôn các phần tử vượt khung (không nằm trong vùng tự cuộn) để lỗi CI chỉ thẳng thủ phạm.
                const over = await page.evaluate(() => {
                    const iw = window.innerWidth;
                    const scrolls = (e: Element) => { for (let a = e.parentElement; a && a !== document.body; a = a.parentElement) { if (getComputedStyle(a).overflowX !== 'visible') return true; } return false; };
                    const bad = [...document.querySelectorAll('body *')].filter((e) => e.getBoundingClientRect().right > iw + 1 && !scrolls(e)).slice(0, 8)
                        .map((e) => `${e.tagName.toLowerCase()}.${String((e as HTMLElement).className)} right=${Math.round(e.getBoundingClientRect().right)}`);
                    return { ok: document.documentElement.scrollWidth <= iw, sw: document.documentElement.scrollWidth, iw, bad };
                });
                expect(over.ok, `${p} scrollWidth=${over.sw} > ${over.iw}; tràn: ${over.bad.join(' | ')}`).toBe(true);
            }
        });

        test(`V04 ${vp.name}: sidebar ${vp.width >= 1000 ? 'mở sẵn' : 'tuỳ thiết bị'} và nút điều hướng nằm trong màn hình`, { tag: ['@responsive'] }, async ({ page }) => {
            await openMap(page);
            if (vp.width >= 1000) await expect(page.locator('#sidebar')).not.toHaveClass(/collapsed/);
            const nav = await page.locator('.topnav a').first().boundingBox();
            expect(nav!.x + nav!.width).toBeLessThanOrEqual(vp.width + 1);
        });
    });
}

test.describe('Điện thoại thật (chạm, nằm ngang)', () => {
    test.describe('360×640 dọc, cảm ứng', () => {
        test.use({ viewport: { width: 360, height: 640 }, hasTouch: true, isMobile: true });

        test('V05 gợi ý lần đầu nằm trên các nút điều khiển bản đồ, không bị thanh công cụ che @responsive', async ({ page }) => {
            await openMap(page);
            const hint = page.locator('#first-hint');
            await expect(hint).toBeVisible();
            const box = (await hint.boundingBox())!;
            const topAt = await page.evaluate(([x, y]) => document.elementFromPoint(x, y)?.closest('#first-hint') !== null, [box.x + 12, box.y + box.height / 2]);
            expect(topAt).toBe(true);
        });

        test('V06 danh sách lớp nền mở ra nằm trên ô tìm kiếm và dòng chọn đủ lớn để chạm @responsive', async ({ page }) => {
            await openMap(page);
            await page.evaluate(() => (document.querySelector('.leaflet-control-layers-toggle') as HTMLElement).click());
            const first = page.locator('.leaflet-control-layers-list label').first();
            await expect(first).toBeVisible();
            const b = (await first.boundingBox())!;
            expect(b.height).toBeGreaterThanOrEqual(40);
            const onTop = await page.evaluate(([x, y]) => !!document.elementFromPoint(x, y)?.closest('.leaflet-control-layers'), [b.x + 20, b.y + b.height / 2]);
            expect(onTop).toBe(true);
        });

        test('V07 ô nhập chữ >= 16px (Safari iOS không tự phóng to khi bấm vào) @responsive', async ({ page }) => {
            await openMap(page);
            const size = await page.locator('#map-search input').evaluate((e) => parseFloat(getComputedStyle(e).fontSize));
            expect(size).toBeGreaterThanOrEqual(16);
        });

        test('V08 nút thao tác nổi và nút thứ tự lớp cỡ chạm >= 40px @responsive', async ({ page }) => {
            await openMap(page);
            for (const id of ['#map-print', '#attr-toggle']) {
                const b = (await page.locator(id).boundingBox())!;
                expect(Math.min(b.width, b.height), id).toBeGreaterThanOrEqual(40);
            }
            await page.click('#sidebar-toggle');
            await openTab(page, 'layers');
            const order = (await page.locator('.order-btns .btn').first().boundingBox())!;
            expect(Math.min(order.width, order.height)).toBeGreaterThanOrEqual(40);
        });
    });

    test.describe('640×360 nằm ngang, cảm ứng', () => {
        test.use({ viewport: { width: 640, height: 360 }, hasTouch: true, isMobile: true });

        test('V09 mọi nút công cụ bên trái nằm trọn trong vùng bản đồ, không bị thước thời gian che @responsive', async ({ page }) => {
            await openMap(page);
            const mapBottom = await page.evaluate(() => document.getElementById('map')!.getBoundingClientRect().bottom);
            const bottoms = await page.locator('.leaflet-top.leaflet-left .tool-btn, .leaflet-top.leaflet-left .leaflet-bar a').evaluateAll((els) => els.map((e) => e.getBoundingClientRect().bottom));
            expect(bottoms.length).toBeGreaterThanOrEqual(8);
            for (const b of bottoms) expect(b).toBeLessThanOrEqual(mapBottom + 1);
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        });
    });
});

test.describe('Hiệu năng cơ bản', () => {
    test('H01 trang bản đồ: DOMContentLoaded < 3s, dữ liệu API chính < 2s mỗi cuộc gọi', { tag: ['@performance'] }, async ({ page }) => {
        const durations: Record<string, number> = {};
        page.on('requestfinished', async (r) => {
            if (r.url().includes('/api/')) durations[new URL(r.url()).pathname] = r.timing().responseEnd;
        });
        await openMap(page);
        const nav = await page.evaluate(() => {
            const n = performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming;
            return { dcl: n.domContentLoadedEventEnd, load: n.loadEventEnd };
        });
        expect(nav.dcl).toBeLessThan(3000);
        expect(nav.load).toBeLessThan(8000);
        for (const [path, ms] of Object.entries(durations)) expect(ms, path).toBeLessThan(2000);
        expect(Object.keys(durations).length).toBeGreaterThan(0);
    });

    test('H02 API chính phản hồi nhanh (< 1.5s) và gọn (< 1MB)', { tag: ['@performance'] }, async ({ request }) => {
        for (const p of ['/api/transects', '/api/summary', '/api/erosion-hotspots', '/api/status', '/api/config/thresholds']) {
            const t0 = Date.now();
            const res = await request.get(p);
            const body = await res.body();
            expect(res.ok(), p).toBe(true);
            expect(Date.now() - t0, p).toBeLessThan(1500);
            expect(body.length, p).toBeLessThan(1_000_000);
        }
    });

    test('H03 số request tải trang hợp lý và không có API gọi lặp', { tag: ['@performance'] }, async ({ page }) => {
        const api: string[] = [];
        page.on('request', (r) => { if (r.url().includes('/api/')) api.push(new URL(r.url()).pathname + new URL(r.url()).search); });
        await openMap(page);
        await expect(page.locator('#hotspot-list li').first()).toBeAttached();
        expect(api.length).toBeLessThan(15);
        expect(api.filter((p) => p === '/api/summary')).toHaveLength(1);
    });
});

test.describe('Nút đóng bảng điều khiển trên điện thoại', () => {
    test('V10 điện thoại: bảng mở ra có nút Đóng riêng, bấm là ẩn bảng', { tag: ['@responsive'] }, async ({ page }) => {
        await page.setViewportSize({ width: 390, height: 844 });
        await openMap(page);
        await page.click('#sidebar-toggle');
        await expect(page.locator('#sidebar')).not.toHaveClass(/collapsed/);
        const close = page.locator('#sidebar-close');
        await expect(close).toBeVisible();
        expect((await close.boundingBox())!.height).toBeGreaterThanOrEqual(40);
        await close.click();
        await expect(page.locator('#sidebar')).toHaveClass(/collapsed/);
        await expect(page.locator('#sidebar-toggle')).toHaveAttribute('aria-expanded', 'false');
    });

    test('V11 máy tính: không hiện nút Đóng của bảng trượt', { tag: ['@responsive'] }, async ({ page }) => {
        await page.setViewportSize({ width: 1440, height: 900 });
        await openMap(page);
        await expect(page.locator('#sidebar-close')).toBeHidden();
    });
});
