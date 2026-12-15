<?php

namespace App\Support;

use App\Http\Middleware\PageAccess;
use App\Models\User;
use App\Services\Claude\AssistantAccess;

/**
 * Menu trang quản trị (sidebar + lối tắt ở trang chào), chia nhóm.
 * Mục nào hiện theo đúng quyền ở server (PageAccess / config), nên link nào thấy là vào được.
 * Admin: gom các trợ lý AI thành 1 mục "Trợ lý AI" (trong trang có ô chuyển phòng ban);
 * tài khoản khác: mỗi trợ lý được dùng là 1 mục.
 */
class AdminMenu
{
    /**
     * @return array<int, array{title: string, items: array<int, array{label: string, icon: string, url: string, active: bool, hint: ?string}>}>
     */
    /** Tên tab trình duyệt khi trang không tự đặt: tên mục menu đang chọn + " - Medicen" */
    public static function pageTitle(?User $user): string
    {
        try {
            foreach (self::sections($user) as $section) {
                foreach ($section['items'] as $it) {
                    if (!empty($it['active'])) {
                        return $it['label'] . ' - Medicen';
                    }
                }
            }
        } catch (\Throwable) {
            // tên tab không được làm hỏng trang
        }

        return 'Medicen';
    }

    public static function sections(?User $user): array
    {
        if (!$user) {
            return [];
        }
        $admin = AssistantAccess::isAdmin($user);
        $fullAdmin = AssistantAccess::isFullAdmin($user);
        $can = fn (string ...$groups) => PageAccess::allows($user, $groups);
        $name = (string) $user->name;
        $dept = (string) $user->department;

        $subAdmin = AssistantAccess::isSubAdmin($user);
        $item = fn (string $label, string $icon, string $route, array $params = [], ?string $active = null, ?string $hint = null) => [
            'label' => $label, 'icon' => $icon, 'route' => $route, 'url' => route($route, $params), 'hint' => $hint,
            'active' => request()->routeIs($active ?? $route) && (!$params || collect($params)->every(fn ($v, $k) => (string) request()->route($k) === (string) $v || request()->query($k) == $v)),
        ];

        $sections = [];

        // Tổng quan
        $sections[] = ['title' => 'Tổng quan', 'items' => array_filter([
            $item('Trang chủ', 'fas fa-home', 'admin.home'),
            $can('director') ? $item('Tổng quan điều hành', 'fas fa-tachometer-alt', 'director.index', [], null, 'Tiền đang có, khoản phải chi, X-quang tháng này, cảnh báo') : null,
            $can('dashboard') ? $item('Thống kê doanh thu', 'fas fa-chart-line', 'dashboard.index', [], null, 'Doanh thu theo ngày, tháng, đơn vị') : null,
            $can('kpi') ? $item('Tính KPI', 'fas fa-bullseye', 'statistics.index', [], null, 'Điểm hiệu suất nhân viên') : null,
        ])];

        // Kinh doanh
        $sections[] = ['title' => 'Kinh doanh', 'items' => array_filter([
            $can('orders') ? $item('Đơn hàng', 'fas fa-clipboard-list', 'order.index', [], 'order.*', 'Lên đơn, sửa đơn, nhóm đi chung') : null,
            ($admin || in_array($dept, config('profit.user_departments', []), true)) ? $item('Tính lợi nhuận X-Quang', 'fas fa-calculator', 'profit.index', [], 'profit.*', 'Lãi / lỗ trước khi chốt đơn') : null,
            $can('units') ? $item('Đơn vị (khách hàng)', 'fas fa-building', 'unit.index', [], 'unit.*', 'Danh sách đơn vị thuê xe') : null,
            $can('sales_log') ? $item('Nhật ký trao đổi khách', 'far fa-comments', 'sales_logs.index', [], 'sales_logs.*', 'Chat Zalo, cuộc gọi với khách; việc cần nhắc') : null,
            (!$fullAdmin && $can('debt_sales')) ? $item('Công nợ (Sales)', 'fas fa-file-invoice-dollar', 'accountant_sales.index', [], null, 'Xem công nợ khách') : null,
        ])];

        // Lịch xe
        $sections[] = ['title' => 'Lịch xe', 'items' => array_filter([
            ($admin || in_array($dept, config('schedule.user_departments', []), true)) ? $item('Xếp lịch xe', 'fas fa-shuttle-van', 'dispatch.index', [], 'dispatch.*', 'Xếp xe, tài xế, KTV; chấm công') : null,
            in_array($name, ['Admin', 'Sale'], true) ? $item('Lịch xe Sales', 'far fa-calendar-alt', 'schedules.sales.index') : null,
            // KTV (phòng Kỹ thuật / tài khoản Technician) cũng có mục này để từ trang quản trị quay về lịch của mình
            ($admin || in_array($name, ['Sale', 'SubAdmin', 'Technician'], true) || in_array($dept, array_merge(config('schedule.user_departments', []), ['ky_thuat']), true)) ? $item('Lịch xe KTV', 'fas fa-calendar-check', 'schedules.technicians.index', [], 'schedules.technicians.*', 'Lịch chụp, nhập số ca, tổng hợp số ca tháng') : null,
            // Lịch Kết quả: cùng điều kiện với middleware schedules.role.results (tài khoản Admin, Office)
            in_array($name, ['Admin', 'Office'], true) ? $item('Lịch Kết quả', 'fas fa-file-medical', 'schedules.results.index', [], null, 'Cập nhật số ca, kết quả, file trả khách') : null,
            $can('result_archive') ? $item('Lưu trữ kết quả', 'fas fa-archive', 'results-archive.index', [], 'results-archive.*', 'Bảng tổng các năm, so sánh kết quả cũ') : null,
            $can('result_archive') ? $item('Biên bản bàn giao', 'fas fa-file-signature', 'results-handover.index', [], 'results-handover.*', 'Thống kê X-quang tháng gửi đơn vị') : null,
            $can('result_archive') ? $item('Mẫu kết quả', 'fas fa-file-word', 'results-templates.index', [], 'results-templates.*', 'Mẫu phiếu, bảng tổng, chữ ký bác sĩ') : null,
        ])];

        // Kế toán
        $sections[] = ['title' => 'Kế toán', 'items' => array_filter([
            $can('debt_accountant') ? $item('Công nợ', 'fas fa-wallet', 'accountant.index', [], 'accountant.*', 'Doanh thu, thanh toán, hoàn thành đơn') : null,
            (!$admin && $can('debt_result')) ? $item('Công nợ (Kết quả)', 'fas fa-wallet', 'accountant_result.index') : null,
            $can('debt_accountant') ? $item('Báo cáo thu chi', 'fas fa-receipt', 'reports.index', [], 'reports.*', 'Kế hoạch thu chi theo tháng') : null,
            $can('debt_accountant') ? $item('Phân tích tài chính', 'fas fa-chart-pie', 'finance.index', [], 'finance.*', 'Tiền kẹt, lãi ước tính, dòng tiền 13 tuần') : null,
            $can('debt_accountant') ? $item('Công nợ CT', 'fas fa-x-ray', 'ct.index', [], 'ct.*', 'Máy CT tại bệnh viện hợp tác') : null,
            $can('debt_accountant') ? $item('Sổ VCB chú Lộc', 'fas fa-university', 'vcb.index', [], 'vcb.*', 'Tiền công ty qua TK VCB chú') : null,
            $can('debt_accountant') ? $item('Đồng bộ MISA', 'fas fa-sync-alt', 'misa.index', [], 'misa.*', 'Công nợ MISA, đẩy phiếu thu sang AMIS') : null,
            $can('debt_accountant') ? $item('Dữ liệu kế toán', 'fas fa-database', 'accounting.index', [], 'accounting.*', 'Sổ sách MISA, BCTC, hợp đồng') : null,
            $can('debt_accountant') ? $item('Kiến thức thuế', 'fas fa-balance-scale', 'tax.index', [], 'tax.*', 'Quy định thuế đã học, cảnh báo thuế') : null,
        ])];

        // Hành chính
        $sections[] = ['title' => 'Hành chính', 'items' => array_filter([
            $can('customer_contracts') ? $item('Hợp đồng', 'fas fa-file-signature', 'contracts.index', [], 'contracts.*', 'Hợp đồng khách hàng, giá theo hợp đồng') : null,
            \App\Services\Claude\AssistantAccess::isFullAdmin($user) ? $item('Nhật ký hoạt động', 'fas fa-history', 'activity.index', [], 'activity.*', 'Ai làm gì, lúc nào; lịch sử từng đơn') : null,
        ])];

        // Website
        $sections[] = ['title' => 'Website', 'items' => array_filter([
            $can('news') ? $item('Tin tức', 'far fa-newspaper', 'news_admin.index', [], 'news_admin.*', 'Viết, đăng bài tin tức trên website') : null,
        ])];

        // Trợ lý AI
        $assistants = AssistantAccess::assistantsFor($user);
        $ai = [];
        if ($admin && count($assistants) > 1) {
            // Admin: 1 mục, vào trang trợ lý (có ô chuyển Sales / Kế toán ở đầu trang)
            $ai[] = $item('Trợ lý AI', 'fas fa-robot', 'assistant.show', ['department' => array_key_first($assistants)], 'assistant.*', implode(', ', array_map(fn ($t) => trim(str_replace('Trợ lý', '', $t)), $assistants)));
            $ai[0]['active'] = request()->routeIs('assistant.*');
        } else {
            foreach ($assistants as $key => $label) {
                $ai[] = $item($label, 'fas fa-robot', 'assistant.show', ['department' => $key], 'assistant.*', 'Hỏi đáp bằng AI');
            }
        }
        if (AssistantAccess::isFullAdmin($user)) {
            $ai[] = $item('Trợ lý học việc', 'fas fa-graduation-cap', 'assistant_learning.index', [], 'assistant_learning.*', 'Tình huống trợ lý chưa làm được, bài học');
            $ai[] = $item('Chi phí AI', 'fas fa-coins', 'ai_cost.index', [], 'ai_cost.*', 'Tiền Anthropic trừ, số dư còn lại, AI dùng vào việc gì');
        }
        $sections[] = ['title' => 'Trợ lý AI', 'items' => $ai];

        // Quản trị
        if ($admin) {
            $sections[] = ['title' => 'Quản trị', 'items' => [
                $item('Nhân viên (TX, KTV)', 'fas fa-id-badge', 'staff.index', [], 'staff.*'),
                $item('Tài khoản', 'fas fa-users-cog', 'accounts.index', [], 'accounts.*'),
                $item('Phân quyền phòng ban', 'fas fa-user-shield', 'user-departments.index', [], 'user-departments.*'),
            ]];
        }

        if ($subAdmin) {
            // SubAdmin loại Admin: chỉ giữ mục có route được phép (config access.subadmin_routes)
            $sections = array_map(fn ($s) => array_merge($s, ['items' => array_filter($s['items'], fn ($i) => $i && \App\Http\Middleware\SubAdminScope::allowsRoute($i['route']))]), $sections);
        }

        return array_values(array_filter(array_map(fn ($s) => array_merge($s, ['items' => array_values($s['items'])]), $sections), fn ($s) => $s['items']));
    }
}
