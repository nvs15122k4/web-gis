import { defineConfig, devices } from '@playwright/test';

/**
 * Kiểm tra bản đã triển khai, CHỈ ĐỌC: không webServer, không nạp seeder, không đăng nhập.
 *   E2E_PROD_URL=https://<tên-miền> npx playwright test -c playwright.prod.config.ts [--project=prod|hien-co]
 *
 * - prod: tests-prod/ — test cơ bản và giá trị biên viết riêng cho dữ liệu thật.
 * - hien-co: những test trong tests/ không ghi dữ liệu và không cần tài khoản seed (admin@webgis.test chỉ có ở CSDL e2e).
 *   Danh sách cho phép là tường minh: test mới thêm vào tests/ không tự động chạy trên production.
 */
const url = process.env.E2E_PROD_URL;
if (!url) throw new Error('[BLOCKED] Chưa đặt E2E_PROD_URL (URL bản đã triển khai).');

const READ_ONLY = [
    /(a11y).*Y0[2-8] |a11y.*Y01 \/(gioi-thieu)?:|a11y.*Y1[013] /,
    /coverage.*(N0[1-4]|N06|M0[1-5]|L0[1-5]|F0[1-7]|A0[1-3]|P0[1-3]|R0[2456]) |coverage.*N05 \/(gioi-thieu)?:/,
    /features\.spec/,
    /guide-report.*GR01 /,
    /journeys\.spec/,
    /methodology\.spec/,
    /resilience.*(E0\d|E10|E1[2-6]|C0[45]) /,
    /responsive.*(V01|V02|V04|V05|V06|V07|V08|V09|V10|V11|H0[1-3]) /,
    /webgis\.spec.*(0\d|10|11) /,
];

/** Gắn với 10 transect mẫu T01–T10 hoặc GeoServer (production không có): bản tương đương ở tests-prod/ban-do.spec.ts. */
const FIXTURE_ONLY = [
    /coverage.*(N06|L02|L04|F01|F05|F07|A02) /,
    /features\.spec.* (13|14|15|15b|15c|16|17|18|19|21) /,
    /journeys.*(J0[1-6]|U01|U0[3-6]|T0[12]) /,
    /methodology.*M0[34] /,
    /resilience.*E14 /,
    /webgis\.spec.* (0[2-9]|10) /,
];

export default defineConfig({
    outputDir: 'test-results-prod',
    fullyParallel: true,
    workers: 4, // vừa phải để không dồn tải lên Supabase/Vercel
    retries: 0, // lỗi là lỗi: không để retry che kết quả không ổn định
    timeout: 45_000,
    expect: { timeout: 10_000 },
    reporter: [['list'], ['json', { outputFile: process.env.E2E_PROD_JSON ?? 'test-results-prod/ket-qua.json' }]],
    use: {
        ...devices['Desktop Chrome'],
        baseURL: url,
        locale: 'vi-VN',
        timezoneId: 'Asia/Ho_Chi_Minh',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'prod', testDir: './tests-prod' },
        { name: 'hien-co', testDir: './tests', grep: READ_ONLY, grepInvert: FIXTURE_ONLY },
    ],
});
