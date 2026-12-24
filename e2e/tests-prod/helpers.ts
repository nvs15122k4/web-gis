import { APIRequestContext, Page, expect } from '@playwright/test';

export async function getJson(request: APIRequestContext, path: string) {
    const res = await request.get(path, { headers: { Accept: 'application/json' } });
    expect(res.status(), path).toBe(200);
    return res.json();
}

export async function layerSizes(request: APIRequestContext) {
    const n = async (p: string) => (await getJson(request, p)).features.length as number;
    return {
        shorelines: await n('/api/shorelines?tolerance=0.01'),
        transects: await n('/api/transects'),
        hotspots: await n('/api/erosion-hotspots'),
        reference: await n('/api/reference-events'),
    };
}

/** Gom lỗi console và phản hồi >= 400 của chính ứng dụng; lỗi tile nền của bên thứ ba được bỏ qua. */
export function collect(page: Page, baseURL: string) {
    const origin = new URL(baseURL).origin;
    const badResponses: string[] = [];
    const errors: string[] = [];
    page.on('response', (r) => { if (r.status() >= 400 && new URL(r.url()).origin === origin) badResponses.push(`${r.status()} ${r.url()}`); });
    page.on('console', (m) => { if (m.type() === 'error' && (!m.location().url || new URL(m.location().url).origin === origin)) errors.push(m.text()); });
    page.on('pageerror', (e) => errors.push(e.message));
    return { badResponses, appErrors: () => errors };
}

/** Mở bản đồ và chờ danh sách hotspot tải xong (dấu hiệu dữ liệu đã về). */
export async function openDeployedMap(page: Page, hash = '') {
    await page.goto(`/${hash}`);
    await page.waitForFunction(() => (window as any).__webgis?.map);
    await expect(page.locator('#hotspot-count')).toHaveText(/\d+ đoạn/);
}
