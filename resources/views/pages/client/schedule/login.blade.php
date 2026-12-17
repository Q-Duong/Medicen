{{-- Đăng nhập trang lịch (Kỹ thuật viên, tài xế, Sales, Kết quả). Giao diện chung: pages.auth.login --}}
@include('pages.auth.login', [
    'action' => route('schedules.login.post'),
    'userField' => 'email',
    'passField' => 'password',
    'heading' => 'Đăng nhập lịch',
    'sub' => 'Xem lịch chụp, lịch xe và cập nhật công việc.',
    'userLabel' => 'Email hoặc tên đăng nhập',
    'back' => [route('home.index'), 'Về trang chủ'],
])
