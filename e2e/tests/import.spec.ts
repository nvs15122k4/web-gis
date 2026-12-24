import { test, expect, APIRequestContext, Page } from '@playwright/test';
import { SLOT } from '../env';
import { VIEWER, loginViaForm, sessionLogin, tokenOf } from './helpers-journey';

/*
 * Nhập GeoJSON ở /admin, chạy với backend và PostGIS thật (không giả lập API).
 *
 * Các test này GHI vào webgis_spatial_e2e, nơi những spec khác đọc dữ liệu cố định, nên:
 *  - file nhập dựng từ chính dữ liệu cố định (đọc qua API), chỉ khác vài giá trị có dấu hiệu nhận biết;
 *  - afterEach nạp lại bản gốc và so lại toàn bộ, kể cả khi test fail;
 *  - chỉ chạy khi không có gì chạy song song: xem điều kiện skip bên dưới.
 */
const LAYERS = ['baseline', 'shorelines', 'transects', 'hotspots', 'reference'] as const;
type Layer = (typeof LAYERS)[number];
type Feature = { type: 'Feature'; id?: number; geometry: any; properties: Record<string, any> };
type State = Record<Exclude<Layer, 'baseline'>, Feature[]>;

const MARK = 'E2E-NHAP-THU'; // chỉ xuất hiện trong dữ liệu do spec này nhập
const BASELINE: Feature = { type: 'Feature', geometry: { type: 'LineString', coordinates: [[105.2, 10.558], [105.2, 10.598]] }, properties: {} };

const clone = <T>(v: T): T => structuredClone(v);
const geojson = (features: Feature[], extra = {}) => JSON.stringify({ type: 'FeatureCollection', ...extra, features });
const upload = (content: string, name: string) => ({ name, mimeType: 'application/geo+json', buffer: Buffer.from(content) });

/** Đọc mọi lớp qua API; tham số _ khác nhau mỗi lần để không nhận bản trong bộ nhớ đệm HTTP (max-age=60). */
async function readState(request: APIRequestContext): Promise<State> {
    let n = 0;
    const get = async (path: string) => {
        const res = await request.get(`${path}?_=${Date.now()}-${n++}`, { headers: { 'Cache-Control': 'no-cache' } });
        expect(res.status(), path).toBe(200);
        return res.json();
    };
    const layer = async (name: string) => (await get(`/api/export/${name}.geojson`)).features as Feature[];
    const state: State = {
        shorelines: await layer('shorelines'),
        transects: await layer('transects'),
        hotspots: await layer('hotspots'),
        reference: await layer('reference'),
    };
    for (const t of state.transects) {
        const history: { year: number; distance_m: number }[] = await get(`/api/transects/${t.id}/history`);
        t.properties.distances = Object.fromEntries(history.map((h) => [h.year, h.distance_m]));
    }
    return state;
}

/** Hotspot và sạt lở tham chiếu bị thay toàn bộ nên ID đổi sau khi khôi phục; hai lớp kia phải giữ nguyên ID. */
function ignoreReplacedIds(state: State): State {
    const out = clone(state);
    for (const f of [...out.hotspots, ...out.reference]) {
        delete f.id;
        delete f.properties.id;
    }
    return out;
}

/** Feature của API thành nội dung file nhập (transect: thống kê lồng trong stats như pipeline xuất). */
function toFile(layer: Exclude<Layer, 'baseline'>, features: Feature[]): string {
    return geojson(features.map(({ geometry, properties }) => {
        const { id, ...p } = properties;
        if (layer !== 'transects') return { type: 'Feature', geometry, properties: p };
        const { transect_code, distances, ...stats } = p;
        return { type: 'Feature', geometry, properties: { transect_code, distances, stats } };
    }));
}

async function postImport(request: APIRequestContext, files: Partial<Record<Layer, string>>, dryRun: '0' | '1', token?: string) {
    const parts = Object.entries(files).map(([layer, content]) => [layer, upload(content!, `${layer}.geojson`)]);
    return request.post('/api/admin/import', {
        multipart: { ...Object.fromEntries(parts), dry_run: dryRun },
        headers: { Accept: 'application/json', ...(token ? { Authorization: `Bearer ${token}` } : {}) },
    });
}

const choose = (page: Page, layer: Layer, content: string, name = `${layer}.geojson`) =>
    page.setInputFiles(`#import-${layer}`, upload(content, name));
const runButton = (page: Page) => page.getByRole('button', { name: 'Nhập', exact: true });

/** Bấm Kiểm tra và chờ đạt: nút Nhập mở. */
async function checkOk(page: Page) {
    await page.click('#import-check');
    await expect(page.locator('#import-status-text')).toContainText('Kiểm tra đạt, chưa ghi gì');
    await expect(runButton(page)).toBeEnabled();
}

/** Ghi lại các lần gửi tới API nhập trên trang này. */
function countImports(page: Page) {
    const calls: string[] = [];
    page.on('request', (r) => { if (r.url().endsWith('/api/admin/import')) calls.push(r.method()); });
    return calls;
}

test.describe('Nhập dữ liệu GeoJSON', () => {
    // Slot chạy cạnh phiên khác trên cùng PostGIS; nhiều worker thì spec khác đọc đúng lúc dữ liệu đang bị thay.
    test.skip(!!SLOT, 'E2E_SLOT dùng chung PostGIS với phiên khác nên không được ghi dữ liệu không gian.');

    let original: State;

    test.beforeAll(async ({ request }) => {
        test.skip(test.info().config.workers > 1, 'Spec này sửa dữ liệu dùng chung: chạy với --workers=1.');
        original = await readState(request);
        // Chặn việc lấy dữ liệu còn sót của lần chạy hỏng làm bản gốc.
        const sizes = Object.fromEntries(Object.entries(original).map(([k, v]) => [k, v.length]));
        expect(sizes).toEqual({ shorelines: 8, transects: 10, hotspots: 2, reference: 2 });
        expect(JSON.stringify(original)).not.toContain(MARK);
    });

    test.afterEach(async ({ request }) => {
        if (!original) return;
        const now = await readState(request);
        if (JSON.stringify(ignoreReplacedIds(now)) === JSON.stringify(ignoreReplacedIds(original))) return;
        const files = Object.fromEntries(Object.entries(original).map(([k, v]) => [k, toFile(k as keyof State, v)]));
        const res = await postImport(request, files, '0', await tokenOf(request));
        expect(res.status(), await res.text()).toBe(200);
        const restored = await readState(request);
        expect(ignoreReplacedIds(restored)).toEqual(ignoreReplacedIds(original));
        original = restored; // ID mới của hai lớp thay toàn bộ, để test sau vẫn so được cả ID
    });

    test('NL01 khách: /admin chuyển tới /dang-nhap, không có form nhập; API 401', { tag: ['@negative', '@security'] }, async ({ page, request }) => {
        await page.goto('/admin');
        await expect(page).toHaveURL(/\/dang-nhap$/);
        await expect(page.locator('#import-form')).toHaveCount(0);
        const res = await postImport(request, { hotspots: toFile('hotspots', original.hotspots.slice(0, 1)) }, '0');
        expect(res.status()).toBe(401);
        expect(await readState(request)).toEqual(original);
    });

    test('NL02 viewer: /admin trả 403, không có form nhập; API 403', { tag: ['@negative', '@security'] }, async ({ page, request }) => {
        await sessionLogin(page, VIEWER);
        await expect(page).not.toHaveURL(/\/dang-nhap$/);
        const nav = await page.goto('/admin');
        expect(nav!.status()).toBe(403);
        await expect(page.locator('#import-form')).toHaveCount(0);
        const file = toFile('hotspots', original.hotspots.slice(0, 1));
        const res = await postImport(request, { hotspots: file }, '0', await tokenOf(request, VIEWER));
        expect(res.status()).toBe(403);
        expect(await readState(request)).toEqual(original);
    });

    test('NL03 Kiểm tra cả 5 lớp: hiện số đối tượng, mở nút Nhập, không ghi gì', { tag: ['@sanity', '@happy'] }, async ({ page, request }) => {
        await loginViaForm(page);
        await expect(runButton(page)).toBeDisabled();

        // Mỗi lớp đều khác bản gốc: nếu lần kiểm tra lỡ ghi thì so sánh bên dưới phát hiện được.
        const changed = clone(original);
        changed.shorelines[0].properties.source_image_date = '2018-04-01';
        changed.transects[2].properties.lrr_m_per_year = 7.77;
        changed.hotspots[0].properties.notes = MARK;
        changed.reference[0].properties.description = MARK;
        await choose(page, 'baseline', geojson([BASELINE]));
        await choose(page, 'shorelines', toFile('shorelines', changed.shorelines));
        await choose(page, 'transects', toFile('transects', changed.transects));
        await choose(page, 'hotspots', toFile('hotspots', changed.hotspots.slice(0, 1)));
        await choose(page, 'reference', toFile('reference', changed.reference));
        await expect(runButton(page)).toBeDisabled(); // mới chọn file, chưa kiểm tra

        await checkOk(page);
        await expect(page.locator('#import-counts dt')).toHaveText(['Baseline', 'Đường bờ', 'Transect', 'Hotspot', 'Sạt lở tham chiếu']);
        await expect(page.locator('#import-counts dd')).toHaveText(['1', '8', '10', '1', '2']);
        await expect(page.locator('#import-error')).toBeEmpty();
        expect(await readState(request)).toEqual(original);
    });

    test('NL04 Nhập thật: ghi vào CSDL, giữ ID, bảng thuộc tính tự cập nhật không cần tải lại', { tag: ['@sanity', '@happy', '@regression'] }, async ({ page, request }) => {
        await loginViaForm(page);
        const lrr = page.locator('#attr-table tbody tr', { hasText: 'T03' }).locator('td').nth(3);
        await expect(lrr).toHaveText(Number(original.transects[2].properties.lrr_m_per_year).toFixed(2));

        const changed = clone(original);
        expect(changed.transects[2].properties.transect_code).toBe('T03');
        changed.transects[2].properties.lrr_m_per_year = 7.77;
        changed.transects[2].properties.distances[2026] = 812.34;
        changed.shorelines[7].properties.source_image_date = '2026-04-01';
        await choose(page, 'transects', toFile('transects', changed.transects));
        await choose(page, 'shorelines', toFile('shorelines', changed.shorelines));
        await checkOk(page);
        await runButton(page).click(); // hai lớp này cập nhật theo mã nên không hỏi xác nhận

        await expect(page.locator('#import-status-text')).toContainText('Đã nhập xong');
        await expect(page.locator('#import-counts dd')).toHaveText(['8', '10']);
        await expect(lrr).toHaveText('7.77');
        await expect(runButton(page)).toBeDisabled();
        await expect(page.locator('#import-transects')).toHaveValue('');
        expect(await readState(request)).toEqual(changed); // đúng các giá trị đã sửa, mọi thứ khác (kể cả ID) giữ nguyên
    });

    const invalid: { title: string; content: () => string; error: RegExp }[] = [
        {
            title: 'thiếu transect_code',
            content: () => toFile('transects', original.transects).replace('"transect_code":"T02"', '"transect_code":null'),
            error: /^hong\.geojson, đối tượng 2: thiếu transect_code\.$/,
        },
        { title: 'không phải JSON', content: () => '{"type": "FeatureCollection", ', error: /^hong\.geojson: không phải JSON hợp lệ\.$/ },
        {
            title: 'sai hệ toạ độ',
            content: () => geojson(original.transects, { crs: { type: 'name', properties: { name: 'urn:ogc:def:crs:EPSG::32648' } } }),
            error: /^hong\.geojson: hệ toạ độ phải là EPSG:4326/,
        },
    ];
    for (const [i, { title, content, error }] of invalid.entries()) {
        test(`NL05.${i + 1} file lỗi (${title}): báo dưới đúng ô, nút Nhập vẫn khoá, không ghi gì`, { tag: ['@negative'] }, async ({ page, request }) => {
            const good = clone(original.shorelines);
            good[7].properties.source_image_date = '2026-04-01';
            await loginViaForm(page);
            await choose(page, 'shorelines', toFile('shorelines', good));
            await choose(page, 'transects', content(), 'hong.geojson');
            await page.click('#import-check');

            await expect(page.locator('#import-transects-error')).toBeVisible();
            await expect(page.locator('#import-transects-error')).toHaveText(error);
            await expect(page.locator('#import-transects')).toHaveAttribute('aria-invalid', 'true');
            for (const other of LAYERS.filter((l) => l !== 'transects')) {
                await expect(page.locator(`#import-${other}-error`)).toBeHidden();
            }
            await expect(page.locator('#import-error')).toContainText('File có lỗi: Transect.');
            await expect(page.locator('#import-counts')).toBeEmpty();
            await expect(runButton(page)).toBeDisabled();

            // Bỏ qua giao diện, đòi ghi thật: file đường bờ hợp lệ đi kèm cũng không được ghi.
            const res = await postImport(request, { shorelines: toFile('shorelines', good), transects: content() }, '0', await tokenOf(request));
            expect(res.status()).toBe(422);
            expect(Object.keys((await res.json()).errors)).toEqual(['transects']);
            expect(await readState(request)).toEqual(original);
        });
    }

    const replaced = [
        { layer: 'hotspots', label: 'Hotspot', field: 'notes' },
        { layer: 'reference', label: 'Sạt lở tham chiếu', field: 'description' },
    ] as const;
    for (const [i, { layer, label, field }] of replaced.entries()) {
        /** Một đối tượng cũ + hai bản đánh dấu = 3 dòng, khác số dòng gốc (2) để thấy số liệu trên trang đổi. */
        const replacement = () => {
            const features = [original[layer][0], original[layer][0], original[layer][1]].map(clone);
            features.forEach((f, k) => { f.properties[field] = `${MARK} ${k + 1}`; });
            return features;
        };

        test(`NL06.${i + 1} ${label}: huỷ ở hộp xác nhận thì không gửi và không ghi gì`, { tag: ['@negative'] }, async ({ page, request }) => {
            await loginViaForm(page);
            await choose(page, layer, toFile(layer, replacement()));
            await checkOk(page);
            const calls = countImports(page);
            const dialogs: string[] = [];
            page.on('dialog', async (d) => {
                dialogs.push(`${d.type()}: ${d.message()}`);
                await d.dismiss();
            });
            await runButton(page).click();

            await expect.poll(() => dialogs.length).toBe(1);
            expect(dialogs[0]).toContain(`confirm: Toàn bộ dữ liệu hiện có của lớp ${label} sẽ bị xoá`);
            await expect(runButton(page)).toBeEnabled(); // kết quả kiểm tra còn hiệu lực
            await expect(page.locator('#import-status-text')).toContainText('chưa ghi gì');
            expect(await readState(request)).toEqual(original);
            expect(calls).toEqual([]);
        });

        test(`NL07.${i + 1} ${label}: đồng ý thì thay toàn bộ lớp, số liệu trên trang cập nhật`, { tag: ['@happy', '@regression'] }, async ({ page, request }) => {
            await loginViaForm(page);
            const total = page.locator('#admin-status').getByText(label, { exact: true }).locator('xpath=following-sibling::dd[1]');
            await expect(total).toHaveText('2');
            const features = replacement();
            await choose(page, layer, toFile(layer, features));
            await checkOk(page);
            const dialogs: string[] = [];
            page.on('dialog', async (d) => {
                dialogs.push(d.type());
                await d.accept();
            });
            await runButton(page).click();

            await expect(page.locator('#import-status-text')).toContainText('Đã nhập xong');
            expect(dialogs).toEqual(['confirm']);
            await expect(page.locator('#import-counts dd')).toHaveText(['3']);
            await expect(total).toHaveText('3');

            const after = await readState(request);
            expect(after[layer].map((f) => f.properties[field]).sort()).toEqual([1, 2, 3].map((k) => `${MARK} ${k}`));
            expect({ ...after, [layer]: [] }).toEqual({ ...original, [layer]: [] }); // lớp khác không bị đụng tới
        });
    }

    test('NL08 đổi hoặc bỏ file sau khi kiểm tra: nút Nhập khoá lại tới khi kiểm tra lần nữa', { tag: ['@edge'] }, async ({ page, request }) => {
        await loginViaForm(page);
        await choose(page, 'transects', toFile('transects', original.transects));
        await checkOk(page);

        await choose(page, 'transects', toFile('transects', original.transects.slice(0, 4)), 'khac.geojson');
        await expect(runButton(page)).toBeDisabled();
        await expect(page.locator('#import-counts')).toBeEmpty();
        await expect(page.locator('#import-status-text')).toBeEmpty();
        await checkOk(page);
        await expect(page.locator('#import-counts dd')).toHaveText(['4']);

        await choose(page, 'shorelines', toFile('shorelines', original.shorelines)); // thêm lớp khác cũng phải kiểm tra lại
        await expect(runButton(page)).toBeDisabled();
        await checkOk(page);

        await page.click('#import-clear');
        await expect(page.locator('#import-transects')).toHaveValue('');
        await expect(runButton(page)).toBeDisabled();
        expect(await readState(request)).toEqual(original);
    });
});
