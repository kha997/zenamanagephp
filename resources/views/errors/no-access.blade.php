<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chưa có quyền truy cập - ZenaManage</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; margin: 0; background: #f3f4f6; color: #1f2937; display: flex; align-items: center; justify-content: center; min-height: 100vh; }
        .card { text-align: center; padding: 2rem; margin: 1rem; background: #ffffff; border-radius: 0.75rem; box-shadow: 0 10px 25px rgba(15,23,42,0.1); max-width: 28rem; }
        h1 { font-size: 1.5rem; font-weight: 700; margin: 0 0 1rem; }
        p { margin: 0 0 1.5rem; color: #4b5563; line-height: 1.5; }
        a { color: #1d4ed8; }
        button { padding: 0.75rem 1.5rem; background: #2563eb; color: #ffffff; border: none; border-radius: 6px; font-size: 1rem; font-weight: 500; cursor: pointer; }
        button:hover { background: #1d4ed8; }
    </style>
</head>
<body>
    <main class="card">
        <h1>Chưa có quyền truy cập</h1>
        <p>Tài khoản của bạn chưa được cấp quyền mở trang này. Nếu cần sử dụng, vui lòng liên hệ quản trị viên của công ty để được cấp vai trò phù hợp.</p>
        <p><a href="{{ route('app.today') }}">Về trang Hôm nay</a></p>
        <form method="POST" action="{{ route('logout.post') }}">
            @csrf
            <button type="submit">Đăng xuất</button>
        </form>
    </main>
</body>
</html>
