import { randomUUID } from 'node:crypto';
import { test, expect } from '@playwright/test';
import { getJson, openDeployedMap } from './helpers';

/*
 * Giá trị biên và cận biên trên bản đã triển khai (chỉ đọc). Mỗi biên thử: ngay dưới, đúng biên, ngay trên.
 * Nguồn mong đợi ghi ở từng nhóm; [OBSERVED] = chỉ suy từ hành vi/chú thích mã nguồn, chưa có đặc tả nghiệp vụ.
 */
const EPS = 2e-5; // ~2 m: khung bao của PostGIS (toán tử &&) lưu float32, ở kinh độ 105 nới ra ngoài tới ~0,8e-5 độ

test.describe('Biên: bộ lọc hotspot (đề cương 2.1: đoạn vượt ngưỡng cấu hình)', () => {
    // Đúng ngưỡng thì vẫn hiện: ô lọc ghi "tốc độ lùi TỐI THIỂU".
    test('PB01 API min_rate dưới/đúng/trên tốc độ của hotspot mạnh nhất, và 0', async ({ request }) => {
        const all = (await getJson(request, '/api/erosion-hotspots')).features.map((f: any) => Number(f.properties.severity));
        const top = Math.max(...all);
        for (const rate of [0, top - 0.01, top, top + 0.01]) {
            const got = (await getJson(request, `/api/erosion-hotspots?min_rate=${rate}`)).features.map((f: any) => Number(f.properties.severity));
            expect(got.sort(), `min_rate=${rate}`).toEqual(all.filter((s: number) => s >= rate).sort());
        }
        expect((await getJson(request, `/api/erosion-hotspots?min_rate=${top}`)).features.length).toBeGreaterThan(0);
        expect((await getJson(request, `/api/erosion-hotspots?min_rate=${top + 0.01}`)).features).toHaveLength(0);
    });

    test('PB02 ô lọc trên trang: dưới/đúng/trên biên cho đúng danh sách', async ({ page, request }) => {
        const all = (await getJson(request, '/api/erosion-hotspots')).features.map((f: any) => Number(f.properties.severity));
        const top = Math.max(...all);
        await openDeployedMap(page);
        await page.click('[role=tab][data-tab="hotspots"]');
        for (const rate of [top + 0.01, top, top - 0.01, 0]) {
            const value = rate.toFixed(2);
            const res = page.waitForResponse((r) => r.url().includes(`/api/erosion-hotspots?min_rate=${value}`));
            await page.fill('#min-rate', value);
            await page.click('#apply-filter');
            expect((await res).status()).toBe(200);
            const n = all.filter((s: number) => s >= Number(value)).length;
            await expect(page.locator('#hotspot-count')).toContainText(`${n} đoạn`);
            await expect(page.locator('#hotspot-list li')).toHaveCount(n);
        }
    });
});

test.describe('Biên: phân loại biến động (bảng mức ở /gioi-thieu)', () => {
    test('PB03 mọi transect đúng quy tắc quanh LRR = 0, LRR = −2 và 3 mốc năm giảm liên tiếp', async ({ request }) => {
        const rows = (await getJson(request, '/api/export/transects.geojson')).features.map((f: any) => f.properties);
        expect(rows.length).toBeGreaterThan(0);
        const expected = (p: any) => {
            if (!p.is_significant) return 'stable';
            if (p.lrr_m_per_year > 0) return 'accretion';
            // 3 mốc năm liên tiếp = 2 giai đoạn giảm
            return p.lrr_m_per_year <= -2 && p.consecutive_erosion_periods >= 2 ? 'severe_erosion' : 'mild_erosion';
        };
        const wrong = rows.filter((p: any) => p.change_class !== expected(p))
            .map((p: any) => `${p.transect_code}: ${p.change_class}, LRR ${p.lrr_m_per_year}, ${p.consecutive_erosion_periods} giai đoạn`);
        expect(wrong).toEqual([]);
    });

    test('PB04 mỗi hotspot có tốc độ ≥ 2 m/năm (chỉ gộp từ transect lùi mạnh)', async ({ request }) => {
        const sev = (await getJson(request, '/api/erosion-hotspots')).features.map((f: any) => Number(f.properties.severity));
        expect(sev.length).toBeGreaterThan(0);
        expect(sev.filter((s: number) => s < 2)).toEqual([]);
    });
});

test.describe('Biên: năm của đường bờ', () => {
    test('PB05 năm đầu/cuối trả đúng 1 đường bờ; năm liền trước/sau trả rỗng', async ({ request }) => {
        const years: number[] = (await getJson(request, '/api/summary')).shorelines.years;
        const [first, last] = [Math.min(...years), Math.max(...years)];
        for (const [year, want] of [[first - 1, []], [first, [first]], [last, [last]], [last + 1, []]] as [number, number[]][]) {
            const fc = await getJson(request, `/api/shorelines?tolerance=0.01&year=${year}`);
            expect(fc.features.map((f: any) => f.properties.year), `year=${year}`).toEqual(want);
        }
    });

    // Tham số sai là lỗi của người gọi: không được báo 5xx "dữ liệu đang cập nhật" như khi mất CSDL.
    for (const year of ['2018.5', '2147483647', '2147483648', '99999999999', '-1']) {
        test(`PB06 year=${year} không gây lỗi máy chủ`, async ({ request }) => {
            const res = await request.get(`/api/shorelines?tolerance=0.01&year=${year}`);
            expect(res.status(), await res.text()).toBeLessThan(500);
        });
    }

    test('PB07 thống kê năm đầu không có biến động; các năm sau cộng 3 nhóm không vượt số transect', async ({ request }) => {
        const rows = await getJson(request, '/api/yearly-stats');
        const { transects: { total }, shorelines: { years } } = await getJson(request, '/api/summary');
        expect(rows.map((r: any) => r.year)).toEqual(years);
        expect(rows[0]).toMatchObject({ cumulative_m: 0, mean_delta_m: null, eroding: 0, accreting: 0, stable: 0 });
        for (const r of rows.slice(1)) {
            expect(r.eroding + r.accreting + r.stable, `năm ${r.year}`).toBeLessThanOrEqual(r.transects);
            expect(r.transects).toBeLessThanOrEqual(total);
        }
    });
});

test.describe('Biên: tham số hình học của API [OBSERVED: chú thích trong controller]', () => {
    test('PB08 tolerance: 0 < t ≤ 0,01 thì giản lược; 0, âm và 0,0101 giữ nguyên dữ liệu', async ({ request }) => {
        const year = (await getJson(request, '/api/summary')).shorelines.years[0];
        const size = async (t?: string) => JSON.stringify((await getJson(request, `/api/shorelines?year=${year}${t ? `&tolerance=${t}` : ''}`)).features[0].geometry).length;
        const full = await size();
        for (const t of ['0', '-0.0001', '0.0101']) expect(await size(t), `tolerance=${t}`).toBe(full);
        for (const t of ['0.0001', '0.0099', '0.01']) expect(await size(t), `tolerance=${t}`).toBeLessThan(full);
    });

    for (const path of ['/api/transects', '/api/reference-events']) {
        test(`PB09 ${path}: khung bbox vừa chạm/vừa hụt mép đối tượng`, async ({ request }) => {
            const f = (await getJson(request, path)).features[0];
            const pts: number[][] = f.geometry.coordinates.flat(Infinity).reduce((a: number[][], v: number, i: number) => (i % 2 ? a[a.length - 1].push(v) : a.push([v]), a), []);
            const [xs, ys] = [pts.map((p) => p[0]), pts.map((p) => p[1])];
            const [w, e, s, n] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
            const has = async (b: number[]) => (await getJson(request, `${path}?bbox=${b.map((v) => v.toFixed(6)).join(',')}`)).features.some((x: any) => x.id === f.id);
            const cases: [string, number[], number[]][] = [
                ['tây', [w - 0.01, s, w + EPS, n], [w - 0.01, s, w - EPS, n]],
                ['đông', [e - EPS, s, e + 0.01, n], [e + EPS, s, e + 0.01, n]],
                ['nam', [w, s - 0.01, e, s + EPS], [w, s - 0.01, e, s - EPS]],
                ['bắc', [w, n - EPS, e, n + 0.01], [w, n + EPS, e, n + 0.01]],
            ];
            for (const [side, touch, miss] of cases) {
                expect(await has(touch), `mép ${side}: chạm`).toBe(true);
                expect(await has(miss), `mép ${side}: hụt`).toBe(false);
            }
        });
    }

    test('PB10 bbox 3 hoặc 5 giá trị bị bỏ qua; đúng 4 giá trị mới lọc', async ({ request }) => {
        const n = async (q: string) => (await getJson(request, `/api/transects${q}`)).features.length;
        const all = await n('');
        expect(await n('?bbox=0,0,1')).toBe(all);
        expect(await n('?bbox=0,0,1,1')).toBe(0);
        expect(await n('?bbox=0,0,1,1,1')).toBe(all);
    });

    test('PB11 id transect: nhỏ nhất/lớn nhất 200; 0, lớn nhất + 1, 9 và 10 chữ số, âm, lẻ đều 404', async ({ request }) => {
        const ids: number[] = (await getJson(request, '/api/transects')).features.map((f: any) => f.id);
        const max = Math.max(...ids);
        for (const id of [Math.min(...ids), max]) expect((await getJson(request, `/api/transects/${id}`)).id).toBe(id);
        for (const id of ['0', String(max + 1), '999999999', '1000000000', '-1', '1.5']) {
            for (const tail of ['', '/history']) {
                const res = await request.get(`/api/transects/${id}${tail}`, { headers: { Accept: 'application/json' } });
                expect(res.status(), `/api/transects/${id}${tail}`).toBe(404);
            }
        }
    });
});

test.describe('Biên: giao diện bản đồ', () => {
    test('PB12 liên kết chia sẻ t=0, −1, 1.5, lớn nhất + 1 không mở thẻ; t lớn nhất mở đúng thẻ', async ({ page, request }) => {
        const features = (await getJson(request, '/api/transects')).features;
        const last = features.reduce((a: any, b: any) => (b.id > a.id ? b : a));
        for (const t of ['0', '-1', '1.5', String(last.id + 1)]) {
            await page.goto('about:blank'); // chỉ đổi hash thì trang không tải lại
            await openDeployedMap(page, `#map=15/10.54500/105.29000&t=${t}`);
            await expect(page.locator('#inspector'), `t=${t}`).toBeHidden();
        }
        await page.goto('about:blank');
        await openDeployedMap(page, `#map=15/10.54500/105.29000&t=${last.id}`);
        await expect(page.locator('#transect-code')).toHaveText(last.properties.transect_code);
    });

    test('PB13 mức phóng: dưới 4 bị giữ ở 4 [OBSERVED: MIN_ZOOM]', async ({ page }) => {
        for (const [asked, got] of [[3, 4], [4, 4], [5, 5]]) {
            await page.goto('about:blank');
            await openDeployedMap(page, `#map=${asked}/10.54500/105.29000`);
            expect(await page.evaluate(() => (window as any).__webgis.map.getZoom()), `map=${asked}`).toBe(got);
        }
    });

    test('PB14 tìm toạ độ ở mép phạm vi 4–25°B, 100–120°Đ [OBSERVED: parseCoords]', async ({ page }) => {
        await openDeployedMap(page);
        const input = page.locator('#map-search input');
        const none = page.locator('#map-search .search-results .none');
        const marked = (c: number[]) => page.evaluate(([lat, lng]) => {
            let hit = false;
            (window as any).__webgis.map.eachLayer((l: any) => { if (l.getRadius && l.getLatLng().lat === lat && l.getLatLng().lng === lng) hit = true; });
            return hit;
        }, c);
        const cases: [number, number, boolean][] = [
            [3.99, 105, false], [4, 105, true], [25, 105, true], [25.01, 105, false],
            [10.5, 99.99, false], [10.5, 100, true], [10.5, 120, true], [10.5, 120.01, false],
        ];
        for (const [lat, lng, ok] of cases) {
            await input.fill(`${lat}, ${lng}`);
            await input.press('Enter');
            if (ok) await expect.poll(() => marked([lat, lng]), { message: `${lat}, ${lng}` }).toBe(true);
            else {
                await expect(none, `${lat}, ${lng}`).toHaveText('Không tìm thấy trong dữ liệu.');
                expect(await marked([lat, lng])).toBe(false);
            }
            await input.press('Escape');
            await expect(page.locator('#map-search .search-results')).toBeHidden();
        }
    });
});

test.describe('Biên: đăng nhập, đăng ký (không tạo tài khoản, không gửi email)', () => {
    // Nguồn: "khoá 60 giây sau 5 lần sai". Email ngẫu nhiên không tồn tại nên không khoá nhầm ai.
    test('PB15 đăng nhập sai: lần 1–5 trả 401, lần 6 bị khoá 429', async ({ request }) => {
        const email = `e2e-pb15-${randomUUID()}@example.invalid`;
        const codes: number[] = [];
        for (let i = 0; i < 6; i++) codes.push((await request.post('/api/auth/login', { data: { email, password: 'sai' }, headers: { Accept: 'application/json' } })).status());
        expect(codes).toEqual([401, 401, 401, 401, 401, 429]);
    });

    // Mỗi yêu cầu luôn có ít nhất một trường sai nên không bao giờ tới bước gửi mã. [OBSERVED: quy tắc trong RegisterController]
    test('PB16 đăng ký: tên 100/101, mật khẩu 8/7, email 190/191 ký tự', async ({ page }) => {
        await page.goto('/dang-ky');
        const _token = await page.locator('input[name=_token]').first().inputValue();
        const email = (n: number) => `${'a'.repeat(64)}@${'b'.repeat(61)}.${'c'.repeat(n - 130)}.vn`;
        expect([email(190).length, email(191).length]).toEqual([190, 191]);
        const errors = async (form: Record<string, string>) => {
            const res = await page.request.post('/dang-ky', { form: { _token, ...form }, headers: { Accept: 'application/json' } });
            expect(res.status()).toBe(422);
            return Object.keys((await res.json()).errors).sort();
        };
        expect(await errors({ name: 'n'.repeat(100), email: email(191), password: 'abcdefg1', password_confirmation: 'abcdefg1' })).toEqual(['email']);
        expect(await errors({ name: 'n'.repeat(101), email: email(190), password: 'abcdef1', password_confirmation: 'abcdef1' })).toEqual(['name', 'password']);
    });

    test('PB17 mã OTP 5 và 7 chữ số bị từ chối; 6 chữ số qua bước kiểm định dạng', async ({ page }) => {
        await page.goto('/dang-ky');
        const _token = await page.locator('input[name=_token]').first().inputValue();
        const send = (code: string) => page.request.post('/xac-nhan-email', { form: { _token, code }, headers: { Accept: 'application/json' }, maxRedirects: 0 });
        for (const code of ['12345', '1234567']) {
            const res = await send(code);
            expect(res.status(), code).toBe(422);
            expect(Object.keys((await res.json()).errors)).toEqual(['code']);
        }
        const ok = await send('123456'); // chưa đăng ký nên không có gì để xác nhận: quay về /dang-ky
        expect(ok.status()).toBe(302);
        expect(ok.headers().location).toMatch(/\/dang-ky$/);
    });
});
