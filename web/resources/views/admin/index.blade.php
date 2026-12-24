<!DOCTYPE html>
<html lang="vi">
<head>
    @include('partials.head', ['title' => 'Quản trị — WebGIS Sông Hậu', 'description' => 'Quản trị ngưỡng hiển thị hotspot, cấu hình lớp bản đồ mặc định và nhập dữ liệu GeoJSON.'])
    @vite(['resources/css/app.css', 'resources/js/admin.js', 'resources/js/admin-map.js'])
    <script>window.WEBGIS = @json(['geoserver' => $geoserver, 'years' => $years, 'vietmapKey' => $vietmapKey]);</script>
</head>
<body class="page">
@include('partials.nav')
<main class="admin admin-split" id="main-content" tabindex="-1">
    <aside class="admin-side" aria-label="Quản trị">
        <h1>Quản trị</h1>
        <a class="jump-map" href="#admin-main">Xuống bản đồ và bảng thuộc tính ↓</a>
        <p class="lead">Các chỉ số NSM, EPR, LRR, R² được tính sẵn bằng QGIS/Python; web không tính lại. Trang công khai chỉ đọc. Tài khoản admin chỉnh ngưỡng hiển thị hotspot, cấu hình lớp bản đồ mặc định và nhập file GeoJSON do pipeline xuất; quy trình dựng dữ liệu xem ở trang <a href="/quy-trinh-qgis">Quy trình QGIS</a>.</p>
        <p id="admin-message" role="status"></p>

        <section id="admin-panel">
            <div class="admin-user"><span>Đăng nhập: <strong id="admin-user">{{ auth()->user()->email }} ({{ auth()->user()->role }})</strong></span></div>
            <h2 class="section-title">Ngưỡng hiển thị</h2>
            <div id="thresholds"></div>
            <h2 class="section-title">Quản lý lớp bản đồ</h2>
            <p class="hint">Đặt trạng thái mặc định của lớp trên bản đồ công khai: bật/tắt, độ trong suốt, thứ tự chồng lớp (trên cùng nằm trên).</p>
            <ol id="layer-admin" class="layer-admin"></ol>
        </section>

        <section id="import-panel" aria-labelledby="import-title">
            <h2 class="section-title" id="import-title">Nhập dữ liệu</h2>
            <p class="hint">Chọn file GeoJSON (EPSG:4326) do QGIS/Python xuất; lớp nào không chọn thì giữ nguyên. Tổng dung lượng tối đa 4 MB mỗi lần.</p>
            <form id="import-form" class="import-form" novalidate>
                <fieldset id="import-fields">
                    <legend class="sr-only">File GeoJSON theo lớp</legend>
                    @foreach ([
                        ['baseline', 'Baseline', 'Đường cơ sở để đo khoảng cách. Thay hình học của baseline duy nhất.', false],
                        ['shorelines', 'Đường bờ', 'Cần <code>year</code>, <code>water_index</code>. Cập nhật theo năm và chỉ số nước.', false],
                        ['transects', 'Transect', 'Cần <code>transect_code</code> và <code>d2018</code>… hoặc <code>distances</code>. Cập nhật theo mã transect; năm không có trong file sẽ bị xoá khỏi transect đó.', false],
                        ['hotspots', 'Hotspot', 'Cần <code>severity</code> (m/năm).', true],
                        ['reference', 'Sạt lở tham chiếu', 'Cần <code>description</code>.', true],
                    ] as [$key, $label, $hint, $replaces])
                        <div class="import-field">
                            <label for="import-{{ $key }}">{{ $label }}</label>
                            <p class="hint" id="import-{{ $key }}-hint">{!! $hint !!}@if ($replaces) <strong class="import-replace">Thay toàn bộ lớp.</strong>@endif</p>
                            <input type="file" id="import-{{ $key }}" name="{{ $key }}" accept=".geojson,.json" aria-describedby="import-{{ $key }}-hint import-{{ $key }}-error">
                            <p class="field-error" id="import-{{ $key }}-error" hidden></p>
                        </div>
                    @endforeach
                </fieldset>
                <p class="note">Hotspot và Sạt lở tham chiếu không có mã để đối chiếu: nhập file mới là <strong>xoá hết dữ liệu cũ của lớp đó</strong>.</p>
                <p id="import-error" class="import-error" role="alert"></p>
                <div id="import-status" role="status">
                    <p id="import-status-text"></p>
                    <dl id="import-counts" class="status-grid"></dl>
                </div>
                <div class="btn-row">
                    <button type="submit" class="btn" id="import-check">Kiểm tra</button>
                    <button type="button" class="btn btn-primary" id="import-run" disabled>Nhập</button>
                    <button type="reset" class="btn btn-ghost" id="import-clear">Bỏ chọn file</button>
                </div>
                <p class="hint">Bấm Kiểm tra để xem trước số đối tượng (chưa ghi gì); đạt thì nút Nhập mới mở.</p>
            </form>
        </section>

        <h2 class="section-title">Dữ liệu trong hệ thống</h2>
        <dl class="status-grid" id="admin-status"><dt>Trạng thái</dt><dd>Đang cập nhật</dd></dl>
        <p class="hint">Chọn một dòng trong bảng để phóng tới transect trên bản đồ; bấm transect trên bản đồ để chọn dòng tương ứng.</p>
    </aside>
    <div class="admin-main" id="admin-main">
        <div id="admin-map" role="application" aria-label="Bản đồ transect"></div>
        @include('partials.attr-table')
    </div>
</main>
</body>
</html>
