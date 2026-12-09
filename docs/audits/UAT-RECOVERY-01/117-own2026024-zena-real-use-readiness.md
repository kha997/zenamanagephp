# 117 — OWN-2026-024: ZENA đã sẵn sàng dùng thật chưa? (đánh giá, 2026-12-09)

**Câu hỏi của Chủ sở hữu (nguyên văn):** "Sau đợt sửa chữa vừa rồi, app đã quản lý được các tình huống thiết kế thực sự chưa? Tôi muốn deploy bản mới lên để bắt đầu sử dụng thật. Trước hết cho zena"

**Cập nhật 2026-12-09:** Chủ sở hữu đã đồng ý QĐ-1 ("Đồng ý QĐ-1"). Nhánh A (M4-a, O-17j, O-17k) đã được đưa vào nhánh của PR #422 (`075a1f306`, `979f384f8`); xem mục "Status reconciliation — 2026-12-09" trong sổ quyết định. Phần còn lại của báo cáo giữ nguyên như lúc viết.

**Tài liệu này là gì:** một bản đánh giá và gói quyết định.
- Nó **không** phê duyệt phát hành, gộp mã (merge) hay Gate 3.
- Nó không thay đổi mã chạy.
- Không ai truy cập hệ thống thật (production) để soạn tài liệu này.

**Cơ sở:** PR #422 (Draft), head `56879fb468d88a7e3e93df4f3efdf47a5eca9442`.
- CI 37/37 đạt.
- Bộ test UAT Recovery trên MySQL 8.0.46 đạt 551/551.
- Nguồn bằng chứng:
  - các báo cáo 113–116 (113 và 114 nằm trên nhánh A, `3c331df31`, chưa vào PR);
  - sổ quyết định `OWNER-DECISION-REGISTER.md`;
  - runbook `docs/runbooks/go-live.md` và `gap-049-*`.

---

## 0. Trả lời ngắn

**Chưa nên dùng thật ngay hôm nay. Nhưng đã rất gần, và đường đi rõ ràng.**

- **Quy trình thiết kế cơ bản đã chạy trọn vẹn trên giao diện**, trong môi trường thử: tạo dự án → chỉ định PM → thêm kiến trúc sư → tạo việc → giao việc → "Việc của tôi" → cập nhật tiến độ → đính kèm bản vẽ PDF (gắn được vào từng công việc) → xuất báo cáo.
  - Việc chặn chéo giữa các công ty đã được kiểm.
  - **Tuy vậy, chưa có người dùng thật nào của ZENA chạy quy trình này.** Mọi lần chạy đều do agent điều khiển trình duyệt, với người dùng giả và cơ sở dữ liệu dùng một lần.
- **Ba lý do chưa phát hành được:**
  1. **Mã đã sửa chưa nằm trên bản chính (main).** Toàn bộ các bản sửa bảo mật và chức năng của đợt này đang ở PR #422, vẫn Draft, MERGE_NO_GO, Gate 3 chưa duyệt. Bản đang chạy trên máy chủ **vẫn còn các lỗ hổng lộ dữ liệu giữa công ty** (LEG-RT-1 và các mục trước đó).
  2. **Còn 3 quyết định Gate 3 anh/chị đã chốt ngày 04/12 nhưng mã chưa vào PR:** M4-a, O-17j, O-17k, nằm trên nhánh A. Đợt 1 của O-8 cũng chưa làm.
  3. **Việc phát hành là Reserved Matter.** Cần một task phát hành riêng được anh/chị duyệt, kèm sao lưu và phương án quay lại, các bước kiểm kê chỉ-đọc trên production, và quyết định về dữ liệu cá nhân thật của nhân viên ZENA.

---

## 1. Các tình huống thiết kế thực tế: cái gì đã chạy, cái gì còn thiếu

### 1.1 Đã chạy trọn vẹn trên giao diện (môi trường thử, người dùng giả)

| Tình huống ở văn phòng thiết kế | Kết quả | Bằng chứng |
|---|---|---|
| Chủ công ty tạo dự án | Chạy | 115 §3 bước 1 |
| Chỉ định PM ngay lúc tạo; có ghi nhật ký kiểm toán | Chạy | 115 bước 2 |
| Thêm kiến trúc sư vào dự án (trang "Thành viên dự án") | Chạy, có kiểm toán | 115 bước 3 |
| PM tạo việc | Chạy | 115 bước 4 |
| PM giao việc (danh sách chỉ hiện PM và thành viên dự án) | Chạy, có kiểm toán | 115 bước 5 |
| Kiến trúc sư thấy việc trong "Hôm nay" và "Việc của tôi" | Chạy | 115 bước 5b |
| Cập nhật trạng thái và % tiến độ | Chạy | 115 bước 6 |
| Đính kèm bản vẽ PDF thật (file xuất từ macOS) | Chạy | 115 bước 7 (UPL-1 đã sửa) |
| Gắn bản vẽ vào **từng công việc**; trang công việc liệt kê tài liệu của việc đó | Chạy (test tự động), có kiểm toán | DOC-TASK-1, `UatRecovery15…` |
| Giao lại việc cho người khác mà không làm sai tỷ lệ phân công | Chạy | 115 H-1 đã sửa; 116 |
| Thay PM, hoặc bổ nhiệm PM cho dự án chưa có PM (Chủ công ty, trong công ty mình) | Chạy (test tự động) | O16-1, `3b147d681` |
| Xuất báo cáo công việc ra CSV | Chạy | 115 bước 8 |
| Công ty khác không xem, sửa hay xóa được dữ liệu của ZENA | Đạt ở mọi đường đã kiểm | 115 bước X; 108–112; LEG-RT-1 |

### 1.2 Còn vướng, hoặc dùng chưa tiện

- **Người tạo dự án không thêm được việc** (F-A kết hợp O-17k), trừ khi được người khác bổ nhiệm làm PM hoặc được thêm làm thành viên.
  - Đây là đúng ý anh/chị: không ai tự cấp quyền cho mình.
  - Hệ quả thực tế ở ZENA: Chủ công ty tạo dự án và chỉ định một PM khác; PM đó tạo và giao việc. Nếu Chủ công ty muốn tự làm việc trong dự án, phải được thêm làm thành viên.
- **Giao người làm ngay lúc tạo việc (O-17j):** bản hiện tại cho phép Chủ công ty làm việc này dù không có quyền giao việc. Bản sửa nằm trên nhánh A, chưa vào PR.
- **Chia tỷ lệ khi áp dụng mẫu có nhiều người phụ trách chính (M4-a):** chia đều, nhưng phần dư rơi vào ai thì chưa cố định. Bản sửa cũng nằm trên nhánh A.
- **Nhiều chức năng API chặn PM và nhân viên theo tên vai trò (O-8),** gồm dashboard API, thông báo API và nhật ký làm việc.
  - Các màn hình web trong quy trình trên dùng mã quyền cụ thể, nên ít bị ảnh hưởng.
  - Nhưng nếu ZENA cần nhật ký làm việc hoặc dashboard API ngay, sẽ vướng.
- **Xuất dữ liệu ra file (OPT-1):** một số chức năng xuất ghi file nhưng không có đường tải về. Riêng xuất CSV ở bước 8 đã chạy.
- **Tên vai trò mặc định trong dự án** có thêm 6 ký tự phía sau. Không ảnh hưởng quyền, chỉ hơi khó đọc.

### 1.3 Chưa bao giờ được chạy trọn vẹn bởi người dùng thật

- **Cả quy trình 8 bước:** mới chạy với người dùng giả và cơ sở dữ liệu SQLite dùng một lần. Chưa chạy trên MySQL thật qua giao diện, cũng chưa chạy trên máy chủ thật.
  - Bộ test tự động có chạy trên MySQL 8.0.46.
  - Ở bước 7 và bước 8, việc chọn file và tải file được làm bằng script, không qua hộp thoại của hệ điều hành.
- **Gắn tài liệu vào công việc qua giao diện:** mới có test tự động, chưa có ai chạy qua trình duyệt.
- **Các luồng ngoài 8 bước chưa được UAT trong đợt này:**
  - duyệt tài liệu nhiều bước (gửi duyệt, duyệt, trả lại, phát hành);
  - phiên bản bản vẽ;
  - nhật ký làm việc với khách hàng;
  - mốc dự án và OPPM;
  - chấm công;
  - CRM và báo giá;
  - thông báo email/Slack.
  - Các luồng này có test riêng từ các GAP trước, nhưng chưa được chạy lại như một quy trình làm việc thật sau các thay đổi về quyền của đợt này.
- **Chưa có ai đăng nhập bằng tài khoản thật,** nhận email mời hoặc đặt lại mật khẩu trên máy chủ thật.

---

## 2. Các điểm chặn Gate 3 còn mở

| Mục | Anh/chị đã quyết chưa? | Còn cần gì | Loại việc |
|---|---|---|---|
| **M4-a**: chia đều cố định | Đã quyết 04/12 (phương án A) | Đưa nhánh A (`171c7718c`, `3c331df31`) vào PR; chạy lại test và rà soát | **Mã** (đã có sẵn, cần tích hợp) |
| **O-17j**: phải có quyền giao việc mới được giao lúc tạo | Đã quyết 04/12 (A) | Như trên | **Mã** (đã có sẵn, cần tích hợp) |
| **O-17k**: người tạo dự án không tự có quyền tạo việc | Đã quyết 04/12 (A). Hành vi đã đúng; nhánh A thêm test ghim | Như trên | **Mã** (chỉ test và tài liệu) |
| **O-8 / O-2**: cổng quyền theo tên vai trò | Đã quyết hướng đi 04/12 (B: chuyển dần sang mã quyền, bỏ `users.role`) | Làm đợt 1 (nhật ký làm việc, thông báo, dashboard); có kế hoạch cho các đợt sau. Muốn bỏ `users.role` phải có kiểm kê Q11 trên production trước | **Mã**, kèm một bước kiểm kê production |
| **O16-1**: bổ nhiệm và thay PM | Đã quyết và đã vào PR (`3b147d681`) | Không còn việc mã | Xong |
| **F-A**: không tự bổ nhiệm PM lúc tạo | Đã quyết và đã vào PR | Không | Xong |
| **Biên bản quyết định ngày 04/12** | Đã có | Hiện chỉ nằm trên nhánh A. Sổ quyết định trong PR vẫn ghi M4-a là "chờ xác nhận". Tích hợp nhánh A sẽ đồng bộ lại | Tài liệu |
| **Quản trị hồ sơ**: chuyển thư mục UAT-RECOVERY-01 thành hồ sơ quản trị chính thức; S-1/S-2 có Work ID riêng hay không | **Chưa quyết** | Quyết định quản trị trước khi merge (113 §2.14) | **Quyết định của anh/chị** |
| CMP-Q1, BSL-Q1, AUD-1 (Medium, trong một công ty) | Chưa quyết | 113 xếp loại "nên quyết". Có thể để sau lần dùng thật đầu tiên nếu anh/chị chấp nhận | Quyết định, sau đó là mã |
| TPL-Q1/Q2, CWT-Q1, SEC-Q2/Q3, OPT-1, ILOG-Q1/Q2, CST-Q1, G1 | Chưa quyết | 113 xếp loại "không cần trước Gate 3" | Để sau |

**Tóm lại:**
- Các điểm chặn Gate 3 phần lớn **đã có quyết định**; cái còn thiếu là **mã**: tích hợp nhánh A và làm đợt 1 của O-8.
- Chỉ còn **một quyết định quản trị** bắt buộc trước khi merge.

---

## 3. Điều kiện tiên quyết để phát hành

| # | Điều kiện | Hiện trạng |
|---|---|---|
| R1 | Có **task phát hành riêng**, được chấp nhận trong `docs/roadmap/TASKS.yaml`/backlog, và được anh/chị duyệt Reserved Matter | Chưa có |
| R2 | PR #422 qua Gate 3 và được **merge vào main**. Workflow `production.yml` chỉ deploy commit đã có trên main | Chưa: Draft, MERGE_NO_GO |
| R3 | **Sao lưu ngay trước khi deploy** (`scripts/deploy/backup.sh`), cùng phương án quay lại. RB-1: chỉ cho phép tiến tới, không tự quay về bản cũ còn lỗ hổng | Có runbook (`gap-049-backup-restore.md`, `gap-049-migration-safety.md`); cần chạy và ghi bằng chứng trong task phát hành |
| R4 | Phân loại migration của PR #422: có migration "breaking" không, có cần bật bảo trì không | Chưa làm cho PR này |
| R5 | **H0**: 12 truy vấn chỉ-đọc, cộng Q11 (G3). Chạy trên production **trước** `production:rbac`, để không khóa nhầm Chủ công ty | Đã soạn (`evidence/o17h-h0-g3-amendment.sql`), chưa chạy |
| R6 | Chạy **`production:rbac`** trên production (xem trước bằng `--dry-run`) | Chưa chạy |
| R7 | **Kiểm kê chỉ-đọc trên production:**<br>• O-18: Member còn giữ 5 quyền đã rút hay không<br>• TNT-HDR-1: người dùng không có công ty<br>• M4: tỷ lệ phân công trống<br>• RB-1: `.previous-release`<br>• TPL-INV: mẫu công việc không có công ty<br>• O16-1 Q10: dự án chưa có PM<br>• L-1: ai giữ `auth.bulk.manage` mà không có `project.create` | Đã soạn, chưa chạy. Mỗi mục cần anh/chị cho phép truy cập dữ liệu production |
| R8 | **LEG-RT-1** và các lỗ hổng trước đó: bản đang chạy vẫn còn lỗ hổng cho tới khi bản sửa được phát hành | Sửa xong trong PR #422; chưa phát hành |
| R9 | `APP_DEBUG=false` trên production (DBG-1), MySQL cố định phiên bản, sao lưu dùng `--single-transaction` | Phải kiểm trong task phát hành |
| R10 | **Lập công ty ZENA và tài khoản người dùng thật** (`production:bootstrap`, `production:user`): họ tên, email thật của nhân viên | Cần anh/chị đồng ý mục đích xử lý dữ liệu cá nhân, và việc gửi email thật (mời, đặt lại mật khẩu) |
| R11 | Kiểm tra sau khi lên (runbook §8), rồi chạy lại 8 bước bằng tài khoản thật của ZENA | Chưa làm |

---

## 4. Lộ trình đề xuất để ZENA bắt đầu dùng thật

Ký hiệu: **[QĐ]** = quyết định của anh/chị (Reserved Matter hoặc quyết định quản trị); **[KT]** = việc kỹ thuật, agent tự làm theo quy trình rà soát.

1. **[QĐ-1]** Cho phép đưa nhánh A (M4-a, O-17j, O-17k, biên bản 04/12) vào PR #422.
2. **[KT]** Tích hợp nhánh A, giải xung đột, chạy MySQL Recovery và SQLite, rà soát độc lập. Chỉ đẩy lên khi anh/chị đồng ý.
3. **[KT]** Làm đợt 1 của O-8: nhật ký làm việc, thông báo, dashboard chuyển sang mã quyền cụ thể. Không mở thêm quyền mới; nếu cần cấp quyền thì dừng lại xin anh/chị.
4. **[KT]** Chạy thử lại toàn bộ quy trình thiết kế trên **MySQL**, qua trình duyệt, ở môi trường staging, với người dùng giả. Gồm 8 bước, gắn tài liệu vào công việc, thay PM, duyệt tài liệu và nhật ký làm việc.
5. **[QĐ-2]** Quyết định quản trị hồ sơ (UAT-RECOVERY-01 thành hồ sơ chính thức; Work ID cho S-1/S-2), và chấp nhận để CMP-Q1/BSL-Q1/AUD-1 sang sau.
6. **[QĐ-3]** Duyệt **Gate 3** và cho **merge PR #422 vào main**.
7. **[KT]** Soạn **task phát hành**: phân loại migration, kế hoạch sao lưu và quay lại, danh sách kiểm tra `APP_DEBUG`, thứ tự H0 → `production:rbac` → kiểm kê.
8. **[QĐ-4]** Duyệt phát hành (Reserved Matter) và cho phép các truy vấn **chỉ-đọc** trên production (H0, Q11, kiểm kê R7).
9. **[KT, người được anh/chị giao thực hiện trên máy chủ]** Sao lưu → deploy commit trên main → H0 → `production:rbac --dry-run` → `production:rbac` → kiểm kê → kiểm tra sau khi lên.
10. **[QĐ-5]** Duyệt lập công ty ZENA và tài khoản nhân viên thật: dữ liệu cá nhân và email thật.
11. **[KT]** Một buổi dùng thử có hướng dẫn với 1 dự án thật nhỏ của ZENA (PM và 1–2 kiến trúc sư). Ghi nhận vướng mắc rồi mới mở rộng.

### 4.1 Gói quyết định

**QĐ-1: Đưa nhánh A vào PR #422**
- **Khuyến nghị:** đồng ý.
- **Lợi ích:** ba quyết định anh/chị đã chốt (M4-a, O-17j, O-17k) có hiệu lực trong mã, và sổ quyết định khớp với thực tế.
- **Chi phí:** khoảng một buổi tích hợp, chạy test và rà soát độc lập.
- **Rủi ro:** thấp. Có thể xung đột với các thay đổi sau ngày 04/12; sẽ giải quyết và rà soát lại.
- **Ảnh hưởng production:** không, chỉ trong PR Draft.
- **Quay lại:** được; bỏ các commit đó khỏi PR trước khi merge.

**QĐ-2: Quản trị hồ sơ và các mục để sau**
- **Khuyến nghị:**
  - giữ UAT-RECOVERY-01 làm hồ sơ bằng chứng, dưới Work ID OWN-2026-024;
  - không tách Work ID riêng cho S-1/S-2;
  - để CMP-Q1, BSL-Q1 và AUD-1 sang sau lần dùng thật đầu tiên.
- **Lợi ích:** mở được đường merge mà không phải soạn thêm hồ sơ.
- **Chi phí:** một ghi chép trong sổ quyết định.
- **Rủi ro:** CMP-Q1 và BSL-Q1 là quyền rộng **trong nội bộ ZENA** (không lộ ra công ty khác). Chấp nhận được khi chỉ có nhân viên ZENA dùng.
- **Ảnh hưởng production:** không.
- **Quay lại:** được; có thể mở lại các mục này bất cứ lúc nào.

**QĐ-3: Duyệt Gate 3 và merge PR #422 vào main**
- **Khuyến nghị:** duyệt sau khi bước 1–5 xong và CI xanh.
- **Lợi ích:** toàn bộ bản sửa bảo mật và chức năng đợt này vào bản chính, sẵn sàng phát hành.
- **Chi phí:** không thêm.
- **Rủi ro:** PR rất lớn. Đã có bằng chứng CI, MySQL và nhiều vòng rà soát độc lập, nhưng vẫn có thể còn lỗi chưa phát hiện.
- **Ảnh hưởng production:** chưa, vì merge không tự deploy.
- **Quay lại:** được; revert trên main trước khi phát hành.

**QĐ-4: Duyệt phát hành và các truy vấn chỉ-đọc trên production**
- **Khuyến nghị:** đồng ý, theo đúng thứ tự: sao lưu → deploy → H0 → `production:rbac` → kiểm kê.
- **Lợi ích:** đóng các lỗ hổng đang có trên bản chạy thật, gồm LEG-RT-1, và đưa chức năng mới lên.
- **Chi phí:** một buổi làm việc trên máy chủ, cần người có quyền truy cập máy chủ.
- **Rủi ro:** trung bình.
  - `production:rbac` có thể khóa nhầm tài khoản cũ; H0 chạy trước để phát hiện việc này.
  - Migration có thể lỗi; đã có sao lưu ngay trước đó.
- **Ảnh hưởng production:** **có**. Đây là thay đổi trên hệ thống thật.
- **Quay lại:** quay lại bằng bản sao lưu dữ liệu. Về mã thì chỉ đi tiếp, không tự quay về bản cũ (RB-1), vì bản cũ còn lỗ hổng. Vì hiện chưa có người dùng thật, rủi ro mất dữ liệu thấp.

**QĐ-5: Lập công ty ZENA và tài khoản nhân viên thật**
- **Khuyến nghị:** đồng ý, với số người tối thiểu cho buổi dùng thử: Chủ công ty, 1 PM, 1–2 kiến trúc sư. Mục đích: quản lý dự án thiết kế của ZENA.
- **Lợi ích:** bắt đầu dùng thật, nhận phản hồi sớm.
- **Chi phí:** thu thập họ tên và email nhân viên, và gửi email mời thật.
- **Rủi ro:** thấp. Chỉ dữ liệu nội bộ ZENA, sau khi các lỗ hổng đã được vá.
- **Ảnh hưởng production:** có, tạo dữ liệu thật.
- **Quay lại:** được; vô hiệu hóa tài khoản và xóa dữ liệu thử theo yêu cầu.

---

## 5. Giới hạn của bản đánh giá này

- Không truy cập production. Không biết chính xác production đang chạy commit nào. Chủ sở hữu cho biết đã deploy nhưng chưa ai dùng (LEG-RT-1).
- Các báo cáo 113 và 114 được đọc từ nhánh A (`3c331df31`), chưa vào PR.
- Các luồng nghiệp vụ ngoài 8 bước được đánh giá từ test và tài liệu, không chạy lại trong đợt này.
- Khối lượng công việc ước tính chỉ mang tính định hướng.
