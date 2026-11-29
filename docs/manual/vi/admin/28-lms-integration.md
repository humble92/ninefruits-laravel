# 28. Tích hợp LMS

Menu: **Tích hợp LMS > Nền tảng LMS**, **Liên kết khóa học**, **Nhật ký đồng bộ** (quyền `Quản lý nền tảng LMS, liên kết và đồng bộ`; mặc định: Cán bộ đào tạo, ngoài Quản trị hệ thống và Cán bộ quản lý sinh viên). Giảng viên dùng các liên kết LMS trong **Giảng dạy của tôi** và trong chi tiết lớp học phần, và **Tải điểm từ LMS** trên màn hình nhập điểm. Việc tải điểm tuân theo cùng điều kiện như nhập điểm (giảng viên trong khung thời gian nhập điểm, cán bộ trong phạm vi quản lý `Điểm` của mình).

Thông tin chi tiết dành cho nhà phát triển có trong [hướng dẫn tích hợp LMS](../../../lms-integration-guide.md).

## Dữ liệu nào đi đâu

| SIS → LMS | Thời điểm |
|---|---|
| Lớp học phần (tạo khóa học) + giảng viên | Khi lớp học phần được **công bố**, và bằng `lms:sync` |
| Lượt đăng ký đã xác nhận → ghi danh | Ngay khi đăng ký, chuyển lên từ danh sách chờ hoặc cán bộ đăng ký |
| Hủy đăng ký hoặc rút học phần → hủy ghi danh | Ngay lập tức |
| Đối soát toàn bộ | Hằng ngày lúc 02:30 (`lms:reconcile`) |

| LMS → SIS | Thời điểm |
|---|---|
| Điểm cuối kỳ (bản nháp) | Khi giảng viên nhấn **Tải điểm từ LMS** trên màn hình nhập điểm. Việc lưu và nộp do giảng viên thực hiện |

Điểm chính thức không được gửi sang LMS. Tài liệu học tập, bài tập và bài kiểm tra nằm trong LMS.

## Nền tảng

**Nền tảng LMS** có các mục sau.

- Mã, tên, trình kết nối, URL gốc.
- Thông tin xác thực: khóa/giá trị. Được lưu dưới dạng mã hóa; nếu để trống khi chỉnh sửa thì giá trị cũ được giữ nguyên.
- Tùy chọn: khóa/giá trị. Là các thiết lập của trình kết nối.
- Đang hoạt động, đồng bộ danh sách lớp, lấy điểm cuối kỳ.

| Trình kết nối | Thông tin xác thực | Tùy chọn bắt buộc |
|---|---|---|
| **Không có (chỉ ghi lại)** | Không có | Không có |
| **Moodle** | `token` (token dịch vụ web) | Không có (`category_id` và các tùy chọn khác là không bắt buộc) |
| **Open edX** | `client_id`, `client_secret` | `org`, `studio_url` |
| **D2L Brightspace** | `client_id`, `private_key` (khóa riêng RSA dạng PEM), `key_id` không bắt buộc | `course_template_id`, `user_role_id`, `role_instructor`, `role_student` |
| **Blackboard Learn** | `key`, `secret` | Không có (nên điền `data_source_id`) |
| **Canvas LMS** | `token` (token truy cập của quản trị viên) | Không có (nên điền `account_id`) |

- **Không có (chỉ ghi lại)**: không gọi gì cả và ghi lại những gì sẽ được gửi. Dùng để kiểm tra luồng xử lý hoặc để trình diễn trước khi tích hợp. Nền tảng `DEMO` trong dữ liệu demo dùng trình kết nối này.
- Các trình kết nối khác gọi trực tiếp REST API của LMS tương ứng. Khóa học được tạo với mã `{học kỳ}-{học phần}-{lớp học phần}`. Người dùng được tìm trước trong các tài khoản hiện có theo email của cơ sở đào tạo, và chỉ được tạo mới khi không tìm thấy.
- Những việc cần chuẩn bị trong từng LMS (tài khoản dịch vụ, quyền, cấp token) và danh sách đầy đủ các tùy chọn có ở mục 4 của [hướng dẫn tích hợp LMS](../../../lms-integration-guide.md). Tùy chọn vai trò được viết bằng dấu gạch dưới, như `role_student`.
- **D2L Brightspace** xác thực bằng chữ ký với khóa riêng. Dán nguyên nội dung tệp PEM vào `private_key`. Dù nội dung bị dồn thành một dòng, hệ thống vẫn khôi phục các dấu xuống dòng. Khi đăng ký ứng dụng trong Brightspace, nhập `https://{địa chỉ của hệ thống này}/lms/{mã nền tảng}/jwks.json` làm JWKS URL. Địa chỉ này chỉ mở được sau khi nền tảng đã được lưu.
- Bật **Đang hoạt động** sẽ khiến việc công bố lớp học phần và thay đổi đăng ký được chuyển đi ngay từ thời điểm đó và đưa nền tảng vào lần đối soát hằng đêm. Nên thử **Đồng bộ lại** với một lớp học phần trên một phiên bản thử nghiệm trước rồi mới bật.

## Liên kết khóa học và nhật ký đồng bộ

- **Liên kết khóa học**: lớp học phần nào được liên kết với khóa học nào trên nền tảng (id, URL), trạng thái (Chờ xử lý/Đã liên kết/Thất bại), lần đồng bộ gần nhất và lỗi. **Đồng bộ lại** gửi lại lớp học phần, giảng viên và danh sách lớp.
- **Nhật ký đồng bộ**: kết quả và thông điệp theo từng bước (khóa học, thêm và xóa thành viên, lấy điểm, đối soát). Xem tại đây để tìm nguyên nhân thất bại.
- Lệnh: `lms:sync {platform} --term={term}` (gửi toàn bộ, `--dry-run`), `lms:reconcile` (đối soát).

## Cổng thông tin

- Liên kết khóa học trên nền tảng được hiển thị trong chi tiết học phần cho sinh viên và giảng viên, và trong danh sách **Giảng dạy của tôi** của giảng viên (chỉ các lớp học phần đã liên kết).
- Nhập điểm: khi nền tảng bật **Lấy điểm cuối kỳ** và lớp học phần đã được liên kết, nút **Tải điểm từ LMS** sẽ xuất hiện. Nút này chỉ điền vào cột điểm số và không lưu.

## Câu hỏi thường gặp

- **Một sinh viên bị thiếu trong LMS.** Sinh viên cần có tài khoản (người dùng) để được đồng bộ. Nếu chưa có, hãy mời sinh viên ([chương 14](14-merge-and-invitations.md)); lần đối soát tiếp theo sẽ thêm sinh viên.
- **Một lần đồng bộ vẫn ở trạng thái thất bại.** Đọc thông điệp trong nhật ký đồng bộ.
  - Nếu là `Credential [...] is missing` hoặc `Option [...] is missing`, hãy điền thông tin xác thực hoặc tùy chọn đó.
  - Nếu là `HTTP 401` hoặc `403`, token đã hết hạn hoặc không đủ quyền.
  - Sau khi sửa giá trị, nhấn **Đồng bộ lại**.
- **Đã hủy đăng ký của sinh viên nhưng sinh viên vẫn còn trong Canvas.** Theo mặc định, Canvas "kết thúc" (conclude) việc ghi danh và giữ lại điểm. Sinh viên đã kết thúc sẽ không còn trong danh sách lớp của khóa học. Để xóa hẳn, hãy dùng tùy chọn `unenroll_task=delete`.
- **Chúng tôi đã chuyển sang nền tảng khác.** Tạo nền tảng mới và tắt Đang hoạt động của nền tảng cũ. Liên kết được tạo riêng cho từng nền tảng.
