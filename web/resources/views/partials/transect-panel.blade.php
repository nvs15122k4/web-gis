<section class="inspector" id="inspector" aria-labelledby="inspector-title" hidden>
    <header class="inspector-head">
        <div>
            <p class="eyebrow">Chi tiết transect</p>
            <h2 id="inspector-title" class="inspector-title"><span id="transect-code">—</span><span class="class-badge" id="stat-class"></span></h2>
        </div>
        <button type="button" class="icon-btn" id="inspector-close" aria-label="Đóng chi tiết transect">
            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg>
        </button>
    </header>
    <div class="inspector-body">
        <div id="transect-detail"><p class="hint">Chọn một transect trên bản đồ.</p></div>
        <h3 class="subhead">Ảnh vệ tinh theo năm</h3>
        <div class="imagery">
            <div class="imagery-years" id="imagery-year" role="group" aria-label="Chọn năm ảnh vệ tinh" aria-controls="imagery-img"></div>
            <div class="imagery-frame">
                <img id="imagery-img" width="216" height="216" alt="" hidden>
                <p id="imagery-empty" class="empty">Chưa có ảnh vệ tinh cho năm này.</p>
            </div>
            <ul class="imagery-legend" aria-label="Chú giải màu giả">
                <li><i style="background:#0a0a8c"></i>Nước</li>
                <li><i style="background:#7fc241"></i>Thực vật</li>
                <li><i style="background:#e060c8"></i>Đất trống</li>
                <li><i style="background:#ff5224"></i>Transect</li>
            </ul>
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
