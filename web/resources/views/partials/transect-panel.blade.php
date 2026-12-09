<section class="inspector" id="inspector" aria-labelledby="inspector-title" hidden>
    <header class="inspector-head">
        <div>
            <p class="eyebrow">Chi tiết transect</p>
            <h2 id="inspector-title" class="inspector-title"><span id="transect-code">—</span><span class="class-badge" id="stat-class"></span></h2>
        </div>
        <div class="inspector-actions">
            <button type="button" class="icon-btn" id="bookmark-toggle" aria-pressed="false" aria-label="Lưu vào yêu thích" title="Lưu vào yêu thích">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3.5l2.6 5.4 5.9.8-4.3 4.1 1 5.9L12 16.9 6.8 19.7l1-5.9-4.3-4.1 5.9-.8z"/></svg>
            </button>
            <button type="button" class="icon-btn" id="inspector-close" aria-label="Đóng chi tiết transect">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
            </button>
        </div>
    </header>
    <div class="inspector-body">
        <div id="transect-detail"><p class="hint">Chọn một transect trên bản đồ.</p></div>
        <h3 class="subhead">Ảnh vệ tinh theo năm</h3>
        <div class="imagery">
            <div class="imagery-modes" id="imagery-mode" role="group" aria-label="Kiểu hiển thị ảnh" aria-controls="imagery-img">
                <button type="button" class="year-pill" value="true" aria-pressed="true">Màu thật</button>
                <button type="button" class="year-pill" value="false" aria-pressed="false">Màu giả</button>
            </div>
            <div class="imagery-years" id="imagery-year" role="group" aria-label="Chọn năm ảnh vệ tinh" aria-controls="imagery-img"></div>
            <div class="imagery-frame">
                <img id="imagery-img" width="216" height="216" alt="" hidden>
                <p id="imagery-empty" class="empty">Chưa có ảnh vệ tinh cho năm này.</p>
            </div>
            <ul class="imagery-legend" id="imagery-legend" aria-label="Chú giải màu thật"></ul>
        </div>
        <p class="hint chart-note" id="imagery-caption"></p>
        <h3 class="subhead">Lịch sử vị trí đường bờ</h3>
        <div class="chart-box">
            <canvas id="history-chart"></canvas>
            <p id="chart-empty" class="empty">Chọn một transect để xem biểu đồ.</p>
        </div>
        <p class="hint chart-note">Nét đứt: nối qua năm thiếu dữ liệu, không nội suy.</p>
    </div>
</section>
