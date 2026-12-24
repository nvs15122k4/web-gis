<!DOCTYPE html>
<html lang="vi">
<head>
    @include('partials.head', ['title' => 'Phương pháp — WebGIS Sông Hậu', 'description' => 'Cách làm bằng QGIS: ảnh Sentinel-2, giải đoán đường bờ, transect kiểu DSAS và phân loại biến động bờ sông Hậu, xã Bình Mỹ.'])
    @vite(['resources/css/app.css', 'resources/js/back-to-top.js'])
</head>
<body class="page">
@include('partials.nav')
<main id="main-content" tabindex="-1">
<header class="page-head">
    <div class="page-head-inner">
        <p class="eyebrow">Phương pháp và dữ liệu</p>
        <h1>Giới thiệu &amp; phương pháp</h1>
        <div class="lead-group">
        <p class="lead">WebGIS giám sát biến động bờ sông Hậu tại xã Bình Mỹ, tỉnh An Giang, giai đoạn
        {{ $years[0] }}–{{ end($years) }}. Toàn bộ dữ liệu được dựng bằng giao diện QGIS 3.40 từ ảnh vệ tinh Sentinel-2; các chỉ số NSM, EPR, LRR, R²
        được tính sẵn, trang này chỉ hiển thị và không tính lại.</p>
        <p class="lead">Từng bước dựng dữ liệu bằng QGIS (nạp ảnh, MNDWI, đường bờ, transect, thống kê) nằm ở trang riêng
        <a href="/quy-trinh-qgis">Quy trình giải đoán ảnh bằng QGIS</a>.</p>
        </div>
        <dl class="page-stamp" aria-label="Thông tin dữ liệu">
            <div><dt>Ảnh</dt><dd>Sentinel-2 L2A</dd></div>
            <div><dt>Phương pháp</dt><dd>QGIS · DSAS</dd></div>
            <div><dt>Giai đoạn</dt><dd>{{ $years[0] }}–{{ end($years) }}</dd></div>
        </dl>
    </div>
</header>
<div class="doc-layout">
<nav class="doc-toc" aria-label="Mục lục">
    <p class="doc-toc-title">Mục lục</p>
    <a href="/quy-trinh-qgis">Giải đoán ảnh ↗</a>
    <a href="#muc-tieu">Mục tiêu</a>
    <a href="#du-lieu">Dữ liệu</a>
    <a href="#phuong-phap">Phương pháp</a>
    <a href="#phan-loai">Phân loại</a>
    <a href="#bat-dinh">Độ bất định</a>
    <a href="#sat-lo">Sạt lở tham chiếu</a>
    <a href="#han-che">Hạn chế</a>
    <a href="#tai-du-lieu">Tải dữ liệu</a>
    <a href="#tham-khao">Tham khảo</a>
</nav>
<article class="doc">


    <section id="muc-tieu">
        <h2>Mục tiêu</h2>
        <p>Xác định các đoạn bờ có xu hướng lùi bờ mạnh kèm độ bất định, và đối chiếu với các sự kiện sạt lở đã công bố tại
            Bình Mỹ giai đoạn 2019–2020 (ảnh hưởng tuyến Quốc lộ 91). Hệ thống hỗ trợ khoanh vùng ưu tiên khảo sát thực địa,
            không thay thế khảo sát thực địa.</p>
    </section>

    <section id="du-lieu">
        <h2>Dữ liệu</h2>
        <div class="table-wrap"><table>
            <tr><th>Lớp</th><th>Nội dung</th><th>Trạng thái</th></tr>
            <tr><td>Ảnh vệ tinh</td><td>Ảnh trung vị Sentinel-2 L2A mùa khô (tháng 1–3) mỗi năm, che mây theo lớp SCL; xử lý trong QGIS, không phát lên web</td><td>Đã xử lý (QGIS)</td></tr>
            <tr><td>Đường bờ theo năm</td><td>Ranh giới nước–đất trích từ chỉ số nước MNDWI (ngưỡng nước tính trên histogram từng năm)</td><td data-layer="shorelines"></td></tr>
            <tr><td>Transect</td><td>Mặt cắt vuông góc với đường cơ sở (baseline), cách đều nhau dọc bờ</td><td data-layer="transects"></td></tr>
            <tr><td>Hotspot lùi bờ</td><td>Đoạn bờ gộp từ các transect lùi bờ mạnh liên tiếp</td><td data-layer="hotspots"></td></tr>
            <tr><td>Sạt lở tham chiếu</td><td>Sự kiện 2019–2020 từ nguồn công bố chính thức, chỉ dùng để đối chiếu</td><td data-layer="reference_events"></td></tr>
            <tr><td>Ranh giới xã Bình Mỹ</td><td>Ranh giới hành chính từ OpenStreetMap (sau sáp nhập 2025) và vùng nghiên cứu dọc đoạn bờ sông Hậu</td><td>Đã có</td></tr>
        </table></div>
    </section>

    <section id="phuong-phap">
        <h2>Phương pháp phân tích biến động (kiểu DSAS)</h2>
        <ol>
            <li>Dựng một <strong>baseline</strong> song song xu hướng bờ sông và sinh các <strong>transect</strong> vuông góc, cách đều.</li>
            <li>Tại mỗi transect, đo <strong>khoảng cách baseline → đường bờ</strong> cho từng năm. Năm không có composite hợp lệ
                được bỏ trống, không nội suy.</li>
            <li>Tính các chỉ số:
                <dl class="defs">
                    <dt>NSM</dt><dd>Net Shoreline Movement — khoảng dịch chuyển giữa đường bờ năm đầu và năm cuối (m).</dd>
                    <dt>EPR</dt><dd>End Point Rate — NSM chia cho số năm giữa hai thời điểm (m/năm).</dd>
                    <dt>LRR</dt><dd>Linear Regression Rate — hệ số góc hồi quy tuyến tính trên toàn bộ chuỗi năm (m/năm).</dd>
                    <dt>R²</dt><dd>Mức độ phù hợp tuyến tính của chuỗi vị trí đường bờ.</dd>
                </dl>
            </li>
        </ol>
        <p>Quy ước dấu: giá trị <strong>dương = bồi</strong> (bờ tiến ra sông), <strong>âm = lùi bờ</strong>.</p>
    </section>

    <section id="phan-loai">
        <h2>Tiêu chí phân loại mức biến động (Mục 2.5 đề cương)</h2>
        <p>Các tiêu chí dưới đây được chốt trước khi tính và không điều chỉnh theo kết quả. Transect có xu hướng biến động thực sự khi <strong>|LRR| &gt; t × SE(LRR)</strong>, với t là hệ số phân phối Student (hai phía, độ tin cậy 95%, bậc tự do n − 2 của từng transect; chuỗi 9 năm có t = 2,365), tức khoảng tin cậy 95% của LRR không chứa 0.</p>
        <div class="table-wrap"><table>
            <tr><th>Mức</th><th>Điều kiện</th></tr>
            <tr><td><span class="legend-swatch inline" style="background:var(--c-accretion)"></span> Bồi</td><td>Có ý nghĩa thống kê và LRR &gt; 0</td></tr>
            <tr><td><span class="legend-swatch inline" style="background:var(--c-stable)"></span> Ổn định</td><td>|LRR| ≤ t × SE(LRR), chưa đủ cơ sở kết luận biến động</td></tr>
            <tr><td><span class="legend-swatch inline" style="background:var(--c-mild-erosion)"></span> Lùi nhẹ</td><td>Lùi bờ có ý nghĩa thống kê nhưng không đủ cả hai điều kiện "lùi mạnh"</td></tr>
            <tr><td><span class="legend-swatch inline" style="background:var(--c-severe-erosion)"></span> Lùi mạnh</td><td>Lùi bờ có ý nghĩa thống kê, LRR ≤ −2 m/năm (ngưỡng tuyệt đối đặt trước, không phụ thuộc phân phối kết quả; quy ước của đồ án, tham chiếu khoảng phân lớp xói của Luijendijk và cs. 2018 và Nguyen &amp; Khoi 2020)
                <em>và</em> khoảng cách giảm liên tục ở ít nhất 3 mốc năm liên tiếp</td></tr>
        </table></div>
        <p>R² không phải ngưỡng loại trừ. Transect có <strong>R² &lt; 0,3</strong> vẫn giữ nếu có ý nghĩa thống kê, nhưng được ghi chú
            "xu hướng tuyến tính chưa rõ ràng, cần diễn giải thận trọng".</p>
    </section>

    <section id="bat-dinh">
        <h2>Độ bất định</h2>
        <div class="eq-wrap"><math display="block" class="eq-math">
            <msub><mi>U</mi><mi mathvariant="normal">shoreline</mi></msub><mo>=</mo>
            <msqrt><msup><msub><mi>U</mi><mi mathvariant="normal">pixel</mi></msub><mn>2</mn></msup><mo>+</mo><msup><msub><mi>U</mi><mi mathvariant="normal">georef</mi></msub><mn>2</mn></msup><mo>+</mo><msup><msub><mi>U</mi><mi mathvariant="normal">classify</mi></msub><mn>2</mn></msup></msqrt>
        </math></div>
        <div class="eq-wrap"><math display="block" class="eq-math">
            <msub><mi>U</mi><mi mathvariant="normal">EPR</mi></msub><mo>=</mo>
            <mfrac><mrow><mn>1,96</mn><mo>·</mo><msqrt><msup><mrow><mi>U</mi><mo>(</mo><msub><mi>t</mi><mn>1</mn></msub><mo>)</mo></mrow><mn>2</mn></msup><mo>+</mo><msup><mrow><mi>U</mi><mo>(</mo><msub><mi>t</mi><mn>2</mn></msub><mo>)</mo></mrow><mn>2</mn></msup></msqrt></mrow><mrow><mo>|</mo><msub><mi>t</mi><mn>2</mn></msub><mo>−</mo><msub><mi>t</mi><mn>1</mn></msub><mo>|</mo></mrow></mfrac>
        </math></div>
        <p class="formula">Trong đó U<sub>pixel</sub> = 5 m
            (nửa pixel 10 m), U<sub>georef</sub> theo thông số ESA, U<sub>classify</sub> = RMSE so với đường bờ số hóa thủ công (16,73 m năm 2018, 17,82 m năm 2022, 21,69 m năm 2026).
            Mọi thành phần quy về cùng chuẩn 1σ: U<sub>georef</sub> = 12 m ở độ tin cậy 95,5% (2σ) nên dùng 6 m (1σ).
            Độ bất định LRR (95%) = t × SE(LRR); độ bất định EPR (95%) là công thức thứ hai ở trên.
            Năm không có ground truth dùng U<sub>classify</sub> = 21,7 m (giá trị lớn nhất đã đo, làm tròn lên); 
            U<sub>pixel</sub> lấy theo nửa pixel (Vos và cs. 2019), U<sub>georef</sub> theo đặc tả định vị của ESA và Clerc và cs.; công thức gộp từng đường bờ,
            phép quy 12 m (95,5%) về 6 m (1σ) và ngưỡng khử đột biến 50 m là suy luận/giả định của đồ án, không gán cho nguồn. Cách lan truyền sang EPR và khoảng tin cậy của LRR theo DSAS (Himmelstoss và cs. 2021).</p>
    </section>

    <section id="sat-lo">
        <h2>Sạt lở tham chiếu</h2>
        <p>Mức độ sạt lở hiển thị theo cách phân loại của Quyết định 01/2011/QĐ-TTg (Quy chế xử lý sạt lở bờ sông, bờ biển), cũng là
            cách bản đồ sạt lở ĐBSCL của Tổng cục Phòng chống thiên tai sử dụng:</p>
        <ul class="levels">
            <li><span class="dot" style="background:#b71c1c"></span> <strong>Đặc biệt nguy hiểm</strong> — đe dọa trực tiếp, trong thời gian ngắn, tới đê điều, khu dân cư tập trung, công trình hạ tầng quan trọng (quốc lộ…)</li>
            <li><span class="dot" style="background:#ef6c00"></span> <strong>Nguy hiểm</strong> và
                <span class="dot" style="background:#7b3fe4"></span> <strong>Bình thường</strong> — theo tiêu chí tại Điều 4 của Quy chế</li>
            <li><span class="dot" style="background:#9e9e9e"></span> <strong>Chưa phân loại</strong> — đang cập nhật</li>
        </ul>
        <p>Dữ liệu này chỉ dùng để đối chiếu, không dùng để chọn ngưỡng hay hiệu chỉnh kết quả.</p>
        <p><strong>Về độ chính xác vị trí:</strong> nguồn công khai chỉ nêu lý trình Km trên QL91, không có toạ độ. Hai sự kiện
            (01/08/2019 và 27/05/2020) vì vậy dùng chung một vùng cảnh báo dài khoảng 3,3 km, không phải vị trí sạt lở chính xác. Khi có toạ độ thực địa từ cơ quan quản lý, vùng này sẽ được thu hẹp và phần đối chiếu chạy lại.
            Số quyết định (1843/QĐ-UBND năm 2019, 1174/QĐ-UBND năm 2020) được lấy từ báo chí, chưa đối chiếu với bản gốc.</p>
        <p><strong>Kết quả đối chiếu:</strong> trong vùng đệm 100 m quanh vùng cảnh báo có 70 transect, trong đó 21 bồi và 49 ổn định;
            kết quả QGIS <strong>không phát hiện đoạn lùi bờ</strong> có ý nghĩa thống kê nào ở đây, và hotspot duy nhất (T0089) cách vùng cảnh báo khoảng 5,2 km. Đây là một hạn chế của phương pháp (ảnh 10 m, một ảnh mỗi năm,
            sạt lở đột ngột giữa hai năm), không phải bằng chứng kết quả khớp với thực tế.</p>
    </section>

    <section id="han-che">
        <h2>Hạn chế &amp; lưu ý khi sử dụng</h2>
        <h3>Về ý nghĩa của kết quả</h3>
        <ul>
            <li>Kết quả cho biết <strong>có biến động</strong>, không cho biết <strong>nguyên nhân</strong> (dòng chảy, khai thác cát, san lấp, kè…).</li>
            <li>Hệ thống <strong>không dự báo thời điểm hay vị trí sạt lở</strong> và không thay thế khảo sát thuỷ lực, địa chất,
                địa kỹ thuật tại hiện trường.</li>
            <li>Dữ liệu chưa phát hiện đoạn lùi bờ nào quanh vùng sạt lở 2019–2020 (hotspot duy nhất, T0089, cách vùng này hơn 5 km), vì vậy không dùng làm bằng chứng khớp với sự kiện thực tế.
                Chỉ có một transect được xếp lùi bờ mạnh trên tổng số 270.</li>
        </ul>
        <h3>Về dữ liệu ảnh</h3>
        <ul>
            <li>Mỗi năm chỉ có một đường bờ mùa khô, nên không phản ánh biến động theo mùa, triều hay lũ, hoặc sạt lở đột ngột giữa hai năm.</li>
            <li>Số cảnh dùng chênh nhiều giữa các năm (từ 4 cảnh năm 2018 đến 13 cảnh năm 2020), nên chất lượng ảnh trung vị không đồng đều.</li>
            <li>Độ phân giải 10 m: biến động nhỏ hơn độ bất định không được kết luận.</li>
            <li>Khu vực có bãi bồi, bùn, thực vật ven bờ, công trình hay tàu thuyền neo đậu có thể làm sai lệch đường bờ.</li>
        </ul>
        <h3>Về cách làm trong QGIS</h3>
        <ul>
            <li>QGIS 3.40 không có công cụ Otsu: ngưỡng nước được tính riêng trên histogram của ảnh MNDWI rồi nhập vào Raster Calculator; histogram trong QGIS dùng để đối chiếu bằng mắt.</li>
            <li>Baseline và hướng transect được dựng bán thủ công (phía đất xác định bằng mắt), nên tốc độ biến động LRR từng transect chỉ nên đọc theo nhóm biến động, không so tuyệt đối từng mét.
                Ở đầu tuyến (T0001–T0007) giao điểm gần nhất nhảy mạnh giữa các năm.</li>
            <li>Độ chính xác đường bờ được kiểm chứng trên 5 ô mẫu ground truth số hoá (2018, 2022, 2026); U<sub>classify</sub> lấy theo RMSE đường bờ (16,73 – 21,69 m), nên biến động nhỏ hơn cỡ này không được kết luận.
                Phép đo này chạy trên bản đường bờ giải đoán bằng script QGIS trước đó, chưa đo lại trên bản dựng bằng giao diện.</li>
            <li>Bản tính trước đó bằng chuỗi script Python được giữ làm bản đối chiếu (xem trang báo cáo nội bộ), không dùng cho số liệu hiển thị.</li>
        </ul>
        <p class="disclaimer">Thông tin mang tính tham khảo phục vụ nghiên cứu. Không dùng thay cho cảnh báo chính thức của cơ quan chức năng.</p>
    </section>

    <section id="tai-du-lieu">
        <h2>Tải dữ liệu</h2>
        @include('partials.downloads')
        @if (config('services.geoserver.url'))
        @php
            $gs = config('services.geoserver');
            $ows = rtrim($gs['url'], '/').'/'.$gs['workspace'];
            $wfsGet = $ows.'/wfs?'.http_build_query(['service' => 'WFS', 'version' => '1.0.0', 'request' => 'GetFeature', 'outputFormat' => 'application/json']);
        @endphp
        <h3>Dịch vụ OGC (GeoServer)</h3>
        <p>Bản đồ hiển thị bằng <strong>WMS</strong>; dữ liệu vector truy vấn được qua <strong>WFS</strong> (GeoJSON, lọc bằng CQL_FILTER hoặc bbox).</p>
        <ul class="downloads" id="ogc-services">
            <li><span>Năng lực dịch vụ</span><span class="download-links">
                <a class="pill" href="{{ $ows }}/wms?service=WMS&amp;request=GetCapabilities" rel="noopener">WMS</a>
                <a class="pill" href="{{ $ows }}/wfs?service=WFS&amp;request=GetCapabilities" rel="noopener">WFS</a></span></li>
            <li><span>Transect lùi mạnh qua WFS</span><span class="download-links">
                <a class="pill" href="{{ $wfsGet }}&amp;typeName={{ $gs['workspace'] }}:transects&amp;CQL_FILTER=change_class%3D%27severe_erosion%27" rel="noopener">GeoJSON</a></span></li>
            <li><span>Hotspot lùi bờ qua WFS</span><span class="download-links">
                <a class="pill" href="{{ $wfsGet }}&amp;typeName={{ $gs['workspace'] }}:erosion_hotspots" rel="noopener">GeoJSON</a></span></li>
        </ul>
        @endif
    </section>

    <section id="tham-khao">
        <h2>Tham khảo &amp; hệ thống tương tự</h2>
        <ul>
            <li><a href="https://knowledge.dea.ga.gov.au/data/product/dea-coastlines/" rel="noopener">Digital Earth Australia Coastlines</a> — đường bờ hằng năm, điểm tốc độ biến động có kiểm định ý nghĩa, biểu đồ theo điểm.</li>
            <li><a href="https://marine.usgs.gov/coastalchangehazardsportal/" rel="noopener">USGS Coastal Change Hazards Portal</a> — tốc độ biến động theo transect (DSAS), tải dữ liệu, chia sẻ liên kết.</li>
            <li><a href="https://shorelinemonitor.deltares.nl/" rel="noopener">Deltares ShorelineMonitor</a> — biến động bờ toàn cầu, màu đỏ (xói) / xanh (bồi).</li>
            <li>Bản đồ trực tuyến sạt lở bờ sông, bờ biển ĐBSCL — Tổng cục Phòng chống thiên tai (2018).</li>
            <li>Himmelstoss, Henderson, Kratzmann &amp; Farris (2021), <em>Digital Shoreline Analysis System (DSAS) version 5.1 User Guide</em>, USGS Open-File Report 2021-1091, doi:10.3133/ofr20211091.</li>
            <li>Luijendijk và cs. (2018), <em>The State of the World's Beaches</em>, Scientific Reports 8:6641, doi:10.1038/s41598-018-24630-6.</li>
            <li>Nguyen &amp; Khoi (2020), Science &amp; Technology Development Journal 2(SI2):SI53–SI62, doi:10.32508/stdjet.v2isi2.444.</li>
            <li>Vos và cs. (2019), CoastSat, Environmental Modelling &amp; Software 122:104528, doi:10.1016/j.envsoft.2019.104528.</li>
            <li>Clerc và cs., đánh giá định vị Sentinel-2 (CE95 &lt; 12,5 m); ESA, đặc tả sản phẩm Sentinel-2 L1C (định vị tuyệt đối &lt; 12 m ở 95,5%).</li>
        </ul>
    </section>
</article>
</div>
</main>
<script type="module">
    // Điền trạng thái từng lớp từ /api/status.
    const cells = document.querySelectorAll('[data-layer]');
    fetch('/api/status', { headers: { Accept: 'application/json' } })
        .then((r) => r.json())
        .catch(() => ({ data: {} }))
        .then((s) => cells.forEach((td) => {
            const n = s.data?.[td.dataset.layer];
            td.textContent = n ? `${n} bản ghi` : 'Đang cập nhật';
            td.className = n ? '' : 'updating';
        }));
</script>
<script>
    // Đánh dấu mục đang đọc trong mục lục.
    (() => {
        const links = [...document.querySelectorAll('.doc-toc a')];
        if (!links.length || !('IntersectionObserver' in window)) return;
        const byId = new Map(links.map((a) => [a.getAttribute('href').slice(1), a]));
        const io = new IntersectionObserver((es) => es.forEach((e) => {
            if (!e.isIntersecting) return;
            links.forEach((a) => a.classList.remove('is-current'));
            byId.get(e.target.id)?.classList.add('is-current');
        }), { rootMargin: '0px 0px -70% 0px' });
        byId.forEach((_, id) => document.getElementById(id) && io.observe(document.getElementById(id)));
    })();
</script>
@include('partials.back-to-top')
</body>
</html>
