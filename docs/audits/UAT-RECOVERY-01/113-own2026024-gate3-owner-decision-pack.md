# OWN-2026-024: hồ sơ quyết định của Chủ sở hữu trước Gate 3 (2026-12-04)

**Trạng thái:** đã soạn xong. Tài liệu này không thay đổi mã chạy, chưa được commit và không tự phê duyệt điều gì. **Gate 3 chưa được duyệt.**

**Cơ sở:** PR #422 (Draft), head `502975c80`.
- CI tại đúng head này: 8/8 workflow và 37/37 check đạt.
- Bộ Recovery trên MySQL 8.0.46: 365/365 test, 24 971 assertion, không test nào bị bỏ qua.
- Chủ sở hữu đã chấp nhận bằng chứng CI này ngày 2026-12-04.

**Cách kiểm chứng "hành vi hiện tại":**
1. Đọc mã tại `502975c80`.
2. Liệt kê route bằng `route:list`.
3. Chạy `production:rbac` trên một CSDL SQLite tạm, vứt đi sau khi dùng, để xem vai trò chuẩn nào giữ quyền nào. Không truy cập dữ liệu thật hay production.
4. Dựa vào các test đang xanh trong CI.

Một kịch bản UAT hoàn chỉnh **chưa được chạy** từ đầu đến cuối (xem §4).

**Vai trò chuẩn mà `production:rbac` tạo ra:**
- `super_admin`: Chủ công ty (tenant Owner).
- `Project Manager`: quản lý dự án (PM).
- `Project Member`: nhân viên.
- `Finance` và `site_engineer`.

**Không có** vai trò "System Admin" trong production.

---

## 1. Tóm tắt

| # | Quyết định | Khuyến nghị an toàn | Cần trước Gate 3? |
|---|---|---|---|
| 1 | O-8/O-2: cổng quyền chỉ xét tên vai trò (298 route) | B: chuyển dần từng nhóm route sang mã quyền cụ thể, không mở rộng danh sách tên | **Có**: cần quyết định hướng đi. Việc sửa có thể làm theo đợt |
| 2 | M4-a: chia tỷ lệ khi áp dụng mẫu có nhiều người phụ trách chính | A: xác nhận cách chia đều hiện tại | **Có**: chỉ cần xác nhận |
| 3 | O-17j: giao người làm ngay khi tạo việc mà không có quyền giao việc | A: bắt buộc có quyền `task.assign` | **Có**: lỗ hổng nhỏ, có thật với vai trò Chủ công ty |
| 4 | O-17k: người tạo dự án nhưng không làm PM thì không thêm được việc | A: xác nhận là đúng ý | **Có**: chỉ cần xác nhận, vì ảnh hưởng quy trình UAT |
| 5 | TPL-Q1: danh mục mẫu dự án dùng chung toàn hệ thống | A: giữ chỉ-đọc, gỡ các route sửa/xóa đang hỏng | Không |
| 6 | TPL-Q2: các route mẫu v1 chưa có chức năng | A: gỡ bỏ | Không |
| 7 | CWT-Q1: API mẫu công việc lõi | A: gỡ bỏ, trừ khi nghiệp vụ cần dùng | Không |
| 8 | SEC-Q2: 6 chức năng bảo mật chưa có; báo cáo toàn hệ thống | A: gỡ 6 route; báo cáo toàn hệ thống thiết kế riêng sau | Không |
| 9 | SEC-Q3: sự kiện bảo mật không gắn công ty | A: không tính cho công ty nào | Không |
| 10 | OPT-1: file xuất dữ liệu không ai tải được | A: trả file ngay trong phản hồi, không lưu file | Không |
| 11 | ILOG-Q1: quyền nhật ký làm việc của Chủ công ty | B: chưa cấp thêm quyền, quyết định cùng với O-8 | Không, nhưng nên quyết cùng O-8 |
| 12 | ILOG-Q2: sửa nhật ký đã được khách duyệt | A: bỏ trạng thái "đã duyệt" khi nội dung bị sửa | Không |
| 13 | O16-1: không ai bổ nhiệm hoặc thay PM được sau khi đã tạo dự án | A: chọn một vai trò có quyền bổ nhiệm (cần quyết định cấp quyền) | **Có**, nếu UAT hoặc vận hành cần thay PM |
| 14 | Các quyết định phạm vi còn lại (§2.14) | xem từng mục | xem từng mục |

---

## 2. Chi tiết từng quyết định

### 2.1 O-8 / O-2: cổng quyền "rbac không tham số"

**Hành vi hiện tại (đã kiểm chứng):**
- 298 route chỉ được bảo vệ bằng một kiểm tra: người dùng đã đăng nhập **và** có một trong 12 tên vai trò cố định (`super_admin`, `admin`, `project_manager`, `team_member`, `client`, `viewer`, `designer`, `site_engineer`, `qc_engineer`, `qc_inspector`, `procurement`, `finance`). Ngoài ra có 101 route dùng kiểm tra này kèm một mã quyền cụ thể.
- Tên vai trò được so khớp theo hai nguồn: vai trò được gán, **hoặc** cột cũ `users.role` (O-2). Nguồn: `RoleBasedAccessControlMiddleware::handleGeneralAccess`, `User::hasAnyRole`.
- Hệ quả:
  - Các vai trò chuẩn "Project Manager", "Project Member" và "Finance" **bị từ chối**, vì tên không khớp danh sách.
  - Một tài khoản cũ có chữ `admin` trong `users.role` thì **đi qua** mà không cần quyền nào.
- Ranh giới giữa các công ty vẫn được giữ ở tầng dưới. Ví dụ: TPL-1 đã sửa route `api/templates/{id}`.
- Các nhóm route bị ảnh hưởng nhiều nhất: dashboard v1 (58), tích hợp bên thứ ba (11), thông báo (18), nhật ký làm việc (7), ticket hỗ trợ (4), bản vẽ (6) và API công việc cũ `api/tasks` / `api/task-assignments`.

**Tác động kinh doanh:**
- PM và nhân viên được tạo theo chuẩn không dùng được nhiều chức năng API, như dashboard, thông báo và nhật ký làm việc.
- Ngược lại, tài khoản cũ có thể vào các chức năng này mà không được cấp quyền.
- Giao diện web `app/*` của kịch bản UAT phần lớn đã dùng mã quyền cụ thể, nên ít bị ảnh hưởng.

**Các phương án:**
- **A:** thêm "Project Manager", "Project Member" và "Finance" vào danh sách tên.
  - Ưu điểm: nhanh.
  - Nhược điểm: mở 298 route cho mọi nhân viên mà không xét quyền từng chức năng.
- **B:** gán cho từng nhóm route một mã quyền cụ thể (O-8′) và ngừng đọc cột `users.role` (O-2). Làm theo đợt.
  - Trong lúc chờ: giữ nguyên hiện trạng, không mở rộng.

**Khuyến nghị:** **B**.
- Đợt 1 là các route mà UAT và vận hành hằng ngày cần: nhật ký làm việc, thông báo, dashboard.
- Trước khi bỏ `users.role`, cần dữ liệu kiểm kê Q11 (G3) để không khóa nhầm người dùng.

**Ảnh hưởng bảo mật:**
- A làm tăng diện truy cập trong phạm vi một công ty.
- B đóng đường vào bằng tên vai trò và cột cũ.
- Rủi ro của B là chặn nhầm người dùng hợp lệ. Cách giảm rủi ro: chạy kiểm kê trước, rồi làm từng đợt.

**Test bị ảnh hưởng:**
- Đang cách ly (đang đỏ có chủ đích):
  - `UatRecovery01IdentityRbacTest::test_D2_user_with_only_seeded_project_manager_role_passes_api_gate`
  - `UatRecovery01IdentityRbacTest::test_D2_no_seeded_user_can_create_users_through_canonical_api`
- `UatRecovery01QuarantineGuardTest` (danh sách cách ly).
- `UatRecovery04cTaskCreateVerificationTest::test_authorised_creator_succeeds_on_the_legacy_gate_route` và `::test_legacy_role_only_creators_are_denied_and_no_task_is_created`.
- `UatRecovery09dIlog1InteractionLogIsolationTest` (cổng của nhật ký làm việc).
- `UatRecovery07dO17hH3Test`.
- Các test dashboard và thông báo trong nhóm route được đổi.

**Cần trước Gate 3:** **Có** quyết định hướng đi. Đây là mục mức High trong ma trận Gate 3 (107 §8.2 #4). Có thể duyệt Gate 3 khi đợt 1 xong và các đợt sau đã có kế hoạch.

### 2.2 M4-a: chia tỷ lệ khi áp dụng mẫu có nhiều người phụ trách chính

**Hành vi hiện tại (đã kiểm chứng):**
- Khi một mẫu công việc có nhiều người phụ trách chính, hệ thống chia đều 100 %. Phần dư dồn cho người đầu tiên, nên tổng luôn đúng 100 %.
- Người kiểm tra và người theo dõi được ghi 0 %.
- Không bao giờ ghi giá trị trống, và không bao giờ vượt 100 %.

**Tác động kinh doanh:** tỷ lệ này ảnh hưởng đến phân bổ khối lượng và thù lao. Cách chia đều có thể không khớp thực tế, ví dụ người chính 70 % và người phụ 30 %.

**Các phương án:**
- **A:** xác nhận cách chia đều; PM chỉnh tay sau nếu cần.
- **B:** mẫu phải ghi sẵn tỷ lệ cho từng người; thiếu thì từ chối áp dụng.

**Khuyến nghị:** **A**. Đây là cách duy nhất hiện có mà không ghi giá trị trống và không vượt 100 %.

**Ảnh hưởng bảo mật:** không có. Đây là quy tắc nghiệp vụ.

**Test bị ảnh hưởng:** `UatRecovery06O17TaskCreationAuthorityTest::test_template_with_several_primary_assignees_records_shares_totalling_exactly_100`. Nếu chọn B thì `UatRecovery08cNullShareSafetyTest` cũng cần thêm test.

**Cần trước Gate 3:** **Có**, chỉ cần xác nhận.

### 2.3 O-17j: giao người làm ngay khi tạo việc

**Hành vi hiện tại (đã kiểm chứng):**
- Khi tạo việc, người tạo có thể ghi luôn người làm (`assignee_id`). Hệ thống chỉ kiểm tra người làm có thuộc dự án hay không. **Không** kiểm tra người tạo có quyền giao việc (`task.assign`) hay không.
- Báo cáo 99 trước đây ghi rằng điều này "không có tác động". **Điều đó nay không còn đúng:** vai trò Chủ công ty (`super_admin`) có quyền tạo việc nhưng **không có** quyền giao việc. Vì vậy, khi là PM hoặc thành viên của dự án, Chủ công ty có thể giao việc lúc tạo, dù không được giao việc theo đường thông thường.

**Tác động kinh doanh:** quyền giao việc không nhất quán, nhưng chỉ trong phạm vi một công ty và một dự án.

**Các phương án:**
- **A:** bắt buộc có `task.assign` khi ghi người làm lúc tạo việc; thiếu quyền thì trả lỗi 403 và không tạo gì.
- **B:** coi việc tạo kèm người làm là hợp lệ và giữ nguyên.

**Khuyến nghị:** **A**. Không cấp thêm quyền cho ai. Chủ công ty muốn giao việc thì để PM giao.

**Ảnh hưởng bảo mật:** A đóng một đường vòng nhỏ của quyền giao việc. Rủi ro thấp; ảnh hưởng duy nhất là Chủ công ty không còn giao việc được lúc tạo.

**Test bị ảnh hưởng:**
- `UatRecovery06O17TaskCreationAuthorityTest::test_eligible_assignee_and_same_project_parent_and_dependency_are_accepted`
- `UatRecovery06O17TaskCreationAuthorityTest::test_foreign_or_ineligible_assignee_watcher_parent_and_dependency_are_rejected_with_422`
- Cần thêm một test RED mới: người có `task.create` nhưng không có `task.assign` thì không ghi được người làm.

**Cần trước Gate 3:** **Có**. Việc sửa nhỏ và có bằng chứng thật.

### 2.4 O-17k: người tạo dự án nhưng không làm PM

**Hành vi hiện tại (đã kiểm chứng):**
- Muốn tạo việc thì phải là PM của dự án hoặc thành viên đang hoạt động của dự án (`TaskCreationAuthority`).
- Vì vậy, Chủ công ty tạo dự án và chỉ định người khác làm PM thì **không** thêm việc được, cho đến khi tự thêm mình làm thành viên.

**Tác động kinh doanh:** trong UAT, PM là người tạo việc, nên quy trình chuẩn vẫn chạy.

**Các phương án:**
- **A:** xác nhận đây là đúng ý.
- **B:** tự động thêm người tạo dự án làm thành viên.

**Khuyến nghị:** **A**. B tự cấp quyền ngầm, trái nguyên tắc "không có ngoại lệ ẩn".

**Ảnh hưởng bảo mật:** A giữ nguyên tắc quyền tối thiểu. B mở rộng quyền cho người tạo dự án.

**Test bị ảnh hưởng:**
- `UatRecovery04bTaskSurfaceTest::test_creator_pm_can_then_manage_tasks_of_the_project_and_another_pm_cannot`
- `UatRecovery06O17TaskCreationAuthorityTest::test_pm_of_another_project_is_denied`
- `UatRecovery06O17TaskCreationAuthorityTest::test_project_without_pm_accepts_only_participants`
- `UatRecovery06O17TaskCreationAuthorityTest::test_active_participant_holding_task_create_is_authorised`

**Cần trước Gate 3:** **Có**, chỉ cần xác nhận.

### 2.5 TPL-Q1: danh mục mẫu dự án dùng chung (`project_templates`)

**Hành vi hiện tại:**
- Đây là danh mục mẫu được tạo sẵn và dùng chung cho cả hệ thống. Mọi người đã đăng nhập đều đọc được, nhưng danh mục không chứa dữ liệu riêng của công ty nào.
- Các chức năng tạo, áp dụng, sửa và xóa đều **không chạy được**. Nguyên nhân là lỗi thiếu khai báo trong mã, và route sửa/xóa bị route khác che mất.

**Tác động kinh doanh:** không mất dữ liệu. Tuy vậy, công ty không có mẫu dự án riêng.

**Các phương án:**
- **A:** giữ danh mục chỉ-đọc dùng chung và gỡ các route sửa/xóa.
- **B:** làm mẫu dự án riêng cho từng công ty. Việc này cần thêm cột công ty, giống TPL-1.

**Khuyến nghị:** **A**.

**Ảnh hưởng bảo mật:** nếu ai đó "sửa lỗi" để các route sửa/xóa chạy lại mà không thêm cột công ty, lỗi trở thành **Critical** (sửa được dữ liệu chung của mọi công ty). Phương án A loại bỏ hẳn rủi ro này.

**Test bị ảnh hưởng:**
- `S64ProjectTemplateDocumentationCoverageInvariantTest`
- `UnreachableLegacyTemplateControllersRemovedTest`
- Cần thêm một test ghim (pin) cho các route bị gỡ.

**Cần trước Gate 3:** Không, vì hiện không route nào trong nhóm này ghi được dữ liệu. Nên quyết trước khi phát hành.

### 2.6 TPL-Q2: các route mẫu v1 chưa có chức năng

**Hành vi hiện tại:**
- Gồm: nhân bản, xuất, tạo và kích hoạt phiên bản, áp dụng, xem trước, kiểm tra, tìm kiếm, thống kê, nhập.
- Các route này đều trả lỗi, không bao giờ trả 200 và không ghi gì. Điều này đã được test ghim.

**Các phương án:**
- **A:** gỡ bỏ.
- **B:** làm đầy đủ, có gắn công ty.

**Khuyến nghị:** **A**.

**Ảnh hưởng bảo mật:** A thu nhỏ bề mặt tấn công. B phải theo đúng ranh giới công ty như TPL-1.

**Test bị ảnh hưởng:**
- `UatRecovery09lTpl1SecQ1TenantIsolationTest::test_template_routes_without_an_implementation_never_answer_200_nor_write`
- `TemplateControllerTest`

**Cần trước Gate 3:** Không.

### 2.7 CWT-Q1: API mẫu công việc lõi

**Hành vi hiện tại:**
- Từ đợt CWT-1, API này đã gắn ranh giới công ty: đọc, sửa, xóa, sao chép và áp dụng đều chỉ trong công ty mình.
- Tuy nhiên, mẫu tạo mới không ghi công ty, nên người tạo **không nhìn thấy** mẫu vừa tạo. Nói cách khác, API an toàn nhưng chức năng tạo hỏng.

**Tác động kinh doanh:** nếu không ai dùng API này thì không có tác động.

**Các phương án:**
- **A:** gỡ API.
- **B:** sửa chức năng tạo để ghi công ty của người tạo.

**Khuyến nghị:** **A**, trừ khi có quy trình nghiệp vụ cụ thể cần dùng. Kịch bản UAT không cần.

**Ảnh hưởng bảo mật:** cả hai phương án đều an toàn nếu B lấy công ty từ người đăng nhập, không lấy từ nội dung yêu cầu.

**Test bị ảnh hưởng:** `UatRecovery09fCwt1CoreWorkTemplateIsolationTest`, gồm `test_every_routed_core_template_action_is_covered_here` và `test_the_owning_company_keeps_the_writes_that_worked_before`.

**Cần trước Gate 3:** Không.

### 2.8 SEC-Q2: chức năng bảo mật chưa có và báo cáo toàn hệ thống

**Hành vi hiện tại:**
- Sáu chức năng (dòng thời gian, đăng nhập thất bại, hoạt động đáng ngờ, trạng thái người dùng, khuyến nghị, cảnh báo) gọi tới phần mã không tồn tại. Chúng kiểm tra công ty rồi mới báo lỗi, không bao giờ trả 200.
- Không có báo cáo bảo mật toàn hệ thống.

**Các phương án:**
- **A:** gỡ sáu route; báo cáo toàn hệ thống để sau, thiết kế riêng cho Platform Operator với một quyền riêng.
- **B:** làm sáu chức năng, giới hạn theo công ty.

**Khuyến nghị:** **A** ngay. Làm B khi có nhu cầu thật.

**Ảnh hưởng bảo mật:** A thu nhỏ bề mặt tấn công. Báo cáo toàn hệ thống là quyền cấp nền tảng, cần quyết định cấp quyền riêng.

**Test bị ảnh hưởng:** `UatRecovery09lTpl1SecQ1TenantIsolationTest::test_security_endpoints_without_an_implementation_never_answer_200`.

**Cần trước Gate 3:** Không.

### 2.9 SEC-Q3: sự kiện bảo mật không gắn công ty

**Hành vi hiện tại:** các sự kiện xảy ra trước khi biết người dùng là ai (ví dụ đăng nhập sai) được ghi mà không có công ty. Hiện chúng không được tính vào báo cáo của công ty nào.

**Tác động kinh doanh:** Chủ công ty không thấy các lần đăng nhập sai nhắm vào tài khoản của công ty mình.

**Các phương án:**
- **A:** giữ như hiện nay; chỉ báo cáo toàn hệ thống (SEC-Q2) mới thấy.
- **B:** gán sự kiện cho công ty bằng cách đối chiếu email.

**Khuyến nghị:** **A**.

**Ảnh hưởng bảo mật:** B có thể để lộ việc một email có tồn tại trong hệ thống hay không, và có thể gán nhầm công ty.

**Test bị ảnh hưởng:** `UatRecovery09lTpl1SecQ1TenantIsolationTest::test_events_without_a_company_are_not_counted_for_any_company`.

**Cần trước Gate 3:** Không.

### 2.10 OPT-1: xuất dữ liệu công việc và dự án ra file

**Hành vi hiện tại:**
- Các chức năng xuất CSV/JSON ghi file theo đúng công ty, nhưng không có đường tải về (`download_url` trống). Người dùng không lấy được file.
- File cũng không có thời hạn lưu trữ.
- Riêng báo cáo trong `operator/reports/export` trả file trực tiếp và đã chạy được.

**Các phương án:**
- **A:** trả file ngay trong phản hồi, không lưu file và không cần quyền mới.
- **B:** thêm đường tải có xác thực. Cần quyết định một quyền mới.
- **C:** ngừng ghi file.

**Khuyến nghị:** **A**, làm thành một task riêng.

**Ảnh hưởng bảo mật:** A không để lại file trên máy chủ. B mở thêm một đường tải cần bảo vệ.

**Test bị ảnh hưởng:**
- `UatRecovery09kBlk2ExportDownloadClosureTest::test_legacy_download_paths_never_answer_200`
- `UatRecovery09kBlk2ExportDownloadClosureTest::test_bulk_export_download_url_serves_exactly_the_written_file_and_hides_server_paths`
- `LegacyCsvExportSafetyTest`

**Cần trước Gate 3:** Không.

### 2.11 ILOG-Q1: quyền nhật ký làm việc của Chủ công ty

**Hành vi hiện tại (đã kiểm chứng):**
- Theo bộ quyền chuẩn, PM có quyền tạo, đọc và duyệt nhật ký làm việc; nhân viên có quyền tạo và đọc.
- Chủ công ty **không có** mã quyền nhật ký nào. Tuy vậy, Chủ công ty vẫn đi qua cổng tên vai trò (O-8), nên đọc và tạo được, nhưng chỉ sửa được nhật ký do mình tạo.

**Các phương án:**
- **A:** cấp cho Chủ công ty quyền đọc và duyệt nhật ký.
- **B:** chưa cấp thêm quyền; quyết định cùng với O-8.

**Khuyến nghị:** **B**. Mọi việc cấp quyền đều do Chủ sở hữu quyết, và nên gắn với cách đổi cổng quyền ở O-8.

**Ảnh hưởng bảo mật:** cả hai phương án đều không vượt ranh giới công ty. ILOG-1 đã sửa phần này.

**Test bị ảnh hưởng:** `UatRecovery09dIlog1InteractionLogIsolationTest::test_only_the_creator_or_an_approver_changes_or_deletes_a_log` và `::test_the_owning_company_keeps_everything_that_worked_before`.

**Cần trước Gate 3:** Không, nhưng nên quyết cùng O-8.

### 2.12 ILOG-Q2: sửa nhật ký đã được khách duyệt

**Hành vi hiện tại (đã kiểm chứng):** khi nội dung một nhật ký đã duyệt bị sửa, trạng thái "đã duyệt" vẫn giữ nguyên (`InteractionLogService::updateLog`). Hệ thống chỉ bỏ trạng thái duyệt khi nhật ký được chuyển sang chế độ "khách hàng xem được".

**Tác động kinh doanh:** khách hàng có thể thấy một nội dung được ghi "đã duyệt" trong khi chưa bao giờ duyệt nội dung đó.

**Các phương án:**
- **A:** bỏ trạng thái "đã duyệt" khi nội dung bị sửa.
- **B:** giữ nguyên.

**Khuyến nghị:** **A**.

**Ảnh hưởng bảo mật:** A bảo đảm tính toàn vẹn của hồ sơ gửi khách hàng.

**Test bị ảnh hưởng:** `UatRecovery09dIlog1InteractionLogIsolationTest::test_only_the_creator_or_an_approver_changes_or_deletes_a_log`; cần thêm một test mới.

**Cần trước Gate 3:** Không.

### 2.13 O16-1: bổ nhiệm và thay PM trong production

**Hành vi hiện tại (đã kiểm chứng):**
- Người tạo dự án có thể chỉ định PM đầu tiên ngay lúc tạo.
- Sau đó, muốn bổ nhiệm, thay hoặc bỏ PM thì cần quyền `project.assign_manager`. Quyền này chỉ được cấp cho vai trò "System Admin", mà production **không có** vai trò đó. Kết quả: dự án tạo ra mà chưa có PM sẽ không bao giờ có PM, và PM nghỉ việc thì không ai thay được.
- Riêng PM đương nhiệm có thể tự bàn giao cho người khác.

**Các phương án:**
- **A:** cấp `project.assign_manager` cho Chủ công ty.
- **B:** tạo vai trò "System Admin" trong production theo quy trình riêng.
- **C:** giữ nguyên; bắt buộc chỉ định PM lúc tạo dự án.

**Khuyến nghị:** **A**. Cấp cho Chủ công ty, giới hạn trong công ty mình và có ghi nhật ký. Quy tắc O-16a vẫn giữ: không ai tự bổ nhiệm chính mình. Đây là quyết định cấp quyền, nên chỉ Chủ sở hữu mới quyết được.

**Ảnh hưởng bảo mật:** A mở thêm một quyền trong phạm vi công ty, đã có kiểm toán. B tạo thêm một vai trò quyền cao.

**Test bị ảnh hưởng:**
- `UatRecovery04dPmAssignmentTest`, gồm `test_O16_a_holder_cannot_self_appoint_as_pm_but_can_appoint_someone_else` và `test_the_creator_names_the_first_pm_at_creation_and_it_is_audited_cross_tenant_pm_rejected`.
- `UatRecovery05O18PermissionBaselineTest` (danh sách quyền theo vai trò).

**Cần trước Gate 3:** **Có**, nếu UAT hoặc vận hành cần thay PM. Nếu không, UAT phải chỉ định PM ngay lúc tạo dự án.

### 2.14 Các quyết định phạm vi còn lại

| ID | Nội dung (hành vi hiện tại) | Khuyến nghị | Trước Gate 3? |
|---|---|---|---|
| CST-Q1 | API lưu trữ đám mây không có ranh giới công ty. Mọi thao tác đều hỏng và đã có test ghim (`UatRecovery09kBlk2…::test_cloud_storage_routes_stay_dead_and_touch_nothing`) | Gỡ bỏ. Sẽ thành Critical nếu sửa mà không có tiền tố công ty | Không |
| CMP-Q1 | Ai có quyền tạo/sửa hạng mục thì sửa được hạng mục của **mọi dự án** trong công ty mình, không cần là thành viên dự án. `api/components` cũ trả lỗi 501 | Áp quy tắc "PM hoặc thành viên dự án" như O-17; gỡ `api/components` cũ | Nên quyết; Medium, trong một công ty |
| BSL-Q1 | Nút "chốt baseline" trên web chỉ cần quyền sửa dự án, không cần `baseline.create`. Nhiều chức năng API baseline hỏng (109 §7) | Bắt buộc `baseline.create`; gỡ các chức năng API hỏng (đổi test `ProjectBaselineTest`) | Nên quyết; Medium, trong một công ty |
| G1 | 33 khả năng chưa có mã quyền; chưa gắn chính sách nào; có test tripwire | Duyệt danh sách mã quyền trước khi gắn | Không, đã được tripwire chặn |
| O-14 | Quyền quản trị "quản lý mọi công việc" | Để sau UAT | Không |
| O-18 (hội tụ) | Môi trường đã chạy seed nhiều lần còn giữ 5 quyền đã bị rút khỏi Member | Kiểm kê trước, rồi rút quyền có chạy thử và kiểm toán | Chỉ trước phát hành |
| AUD-1 | Chưa ghi kiểm toán khi gán vai trò thường, tạo vai trò, tạo quyền, sửa/xóa tài liệu | Bổ sung kiểm toán | Nên làm; Medium |
| Quản trị | Chuyển `docs/audits/UAT-RECOVERY-01` thành hồ sơ quản trị chính thức; S-1/S-2 có Work ID riêng hay không | Quyết định quản trị của Chủ sở hữu | Có, trước khi merge |

---

## 3. Tách hai loại điều kiện

### 3.1 Lỗi bảo mật trong mã cần xử lý ở môi trường phát triển

Hiện **không có** lỗi vượt ranh giới công ty nào còn mở mà đã biết và đi tới được. Đó là kết luận của các rà soát 108–112 và rà soát độc lập TPL-1/SEC-Q1.

Các mục còn mở, đều trong phạm vi một công ty:

| Mục | Mức | Ghi chú |
|---|---|---|
| O-8/O-2: cổng theo tên vai trò | High (cần quyết định) | §2.1 |
| O-17j | Low–Medium | §2.3; có bằng chứng thật với Chủ công ty |
| AUD-1: thiếu kiểm toán | Medium | §2.14 |
| CMP-Q1, BSL-Q1 | Medium | §2.14 |
| Ticket hỗ trợ xét quyền theo tên vai trò; RBAC-CLI-1 (chỉ ở dòng lệnh) | Medium | 107 §8.2 |
| DBG-1: route debug che route thật khi `APP_DEBUG` bật | Medium (môi trường) | Production phải có `APP_DEBUG=false` |
| Các mục Low: bulk, import, file xuất không có thời hạn, TPL-L1, SEC-I1 | Low | Gate3 matrix |

### 3.2 Kiểm kê production: chỉ đọc, cần ủy quyền riêng, chưa chạy

| Mục | Mục đích |
|---|---|
| H0 (12 truy vấn) và Q11 (G3) | Tránh khóa nhầm Chủ công ty khi gỡ đường đi tắt; Q11 phục vụ O-2 |
| O16-1 (H0 Q10) | Đếm số dự án chưa có PM |
| O-18 | Xác nhận 5 quyền đã rút khỏi Member còn tồn tại hay không |
| M4 | Báo cáo `task-assignments:shares`: tỷ lệ trống, trùng lặp, vượt 100 % |
| TNT-HDR-1 | Người dùng không có công ty nhưng có vai trò, và truy cập dùng `X-Tenant-ID` |
| TPL-INV | Số mẫu công việc mà người tạo không có công ty (sau migration sẽ không ai truy cập được) |
| RB-1 | Nội dung `.previous-release` |

**Điều kiện chỉ áp dụng khi phát hành:**
- task phát hành riêng và phê duyệt Reserved Matter;
- quyết định có chạy `production:rbac` hay không, và chạy lúc nào;
- `APP_DEBUG=false`;
- cố định phiên bản ảnh MySQL bằng digest;
- sao lưu dùng `--single-transaction`.

---

## 4. Kịch bản UAT tối thiểu

**Điều kiện:**
- Chạy trên môi trường UAT/staging với dữ liệu giả lập, không dùng production.
- Môi trường đã có 1 công ty (qua `production:bootstrap`) và bộ quyền chuẩn.
- Có 3 người dùng giả lập: Chủ công ty (`super_admin`), PM (`Project Manager`), nhân viên (`Project Member`).
- Có thêm 1 người dùng ở công ty B để kiểm tra ranh giới công ty.

**Mức kiểm chứng:**
- Đã kiểm tra: route và quyền đọc từ mã, cùng các test liên quan đang xanh.
- **Chưa** chạy toàn bộ chuỗi một lần từ đầu đến cuối.

| Bước | Ai | Route (web) | Quyền cần | Hiện trạng |
|---|---|---|---|---|
| 1. Tạo dự án | Chủ công ty | `POST app/projects` | `project.create` | Có quyền |
| 2. Bổ nhiệm PM | Chủ công ty | **Ngay lúc tạo dự án** (trường PM) | `project.create` | Được: PM thuộc công ty và có ghi kiểm toán. **Thay PM sau đó: không ai làm được (O16-1)** |
| 3. Thêm nhân viên vào dự án | Chủ công ty | `POST api/v1/rbac/roles` (scope = project), rồi `POST api/v1/rbac/assignments/projects/{p}/users/{u}/roles` | `role.create`, `role.assign` | **Chỉ làm được qua API, chưa có giao diện (O-17g). Cần chạy thử trước UAT** |
| 4. Tạo việc | PM | `POST app/tasks` | `task.create` + là PM | Có quyền |
| 5. Giao việc cho nhân viên | PM | Ghi `assignee_id` lúc tạo, hoặc `POST api/v1/task-assignments` (100 %) | `task.assign` | Có quyền; nhân viên phải đã ở bước 3, nếu không sẽ báo lỗi 422 |
| 6. Cập nhật tiến độ | Nhân viên | `PUT app/tasks/{task}` | `task.update` + là người được giao | Có quyền (`test_assignees_still_update_their_own_task`) |
| 7. Đính kèm tài liệu | Nhân viên | `POST app/documents` | `document.create` | Có quyền |
| 8. Tạo báo cáo | Chủ công ty | `GET operator/reports`, `POST operator/reports/export` | `report.view`, `report.export` | Có quyền; báo cáo lọc theo công ty và trả file trực tiếp. **PM và nhân viên không có quyền xem báo cáo** |

**Kiểm tra âm cho mỗi bước:** người dùng công ty B thử mở dự án, việc, tài liệu và báo cáo của công ty A. Kết quả mong đợi: hệ thống trả "không tìm thấy" hoặc "không có quyền", và không ghi gì.

**Ba điểm vướng của kịch bản:**
1. Thêm nhân viên vào dự án chỉ làm được qua API.
2. Thay PM không làm được (O16-1).
3. Nếu Chủ công ty tự tạo việc mà không phải PM hay thành viên dự án thì bị từ chối (O-17k).

**Khuyến nghị:** chạy thử toàn bộ kịch bản tự động trên môi trường cục bộ với 2 công ty giả lập trước buổi UAT. Việc này cần một task riêng.

---

## 5. Đối chiếu sổ quyết định

`OWNER-DECISION-REGISTER.md` có thêm mục "Status reconciliation — 2026-12-04 (PR #422 head `502975c80`)". Mục này:
- đối chiếu các dòng ghi "uncommitted" với commit thực tế đã đẩy: O-17 → `4c717349c`, H1–H4 → `454545b41`, TPL-1/SEC-Q1 → `b3273a47c` và `36940f769`;
- ghi nhận SEC-Q1 đã được quyết định;
- giữ nguyên các dòng lịch sử.

Theo chỉ đạo, thay đổi này **chưa được commit**.
