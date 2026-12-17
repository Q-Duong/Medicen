{{-- Đăng nhập trang quản trị. Giao diện chung: pages.auth.login --}}
@include('pages.auth.login', [
    'action' => route('login'),
    'userField' => 'account_username',
    'passField' => 'account_password',
    'heading' => 'Đăng nhập',
    'sub' => 'Vào trang quản trị Medicen.',
    'userLabel' => 'Email',
    'back' => [route('home.index'), 'Về trang chủ'],
])
