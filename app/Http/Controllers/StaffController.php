<?php

namespace App\Http\Controllers;

use App\Http\Requests\StaffRequestForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use App\Models\Staff;

class StaffController extends Controller
{
    //Admin
    public function index(Request $request)
    {
        // Lọc theo vai trò (?role=KTV|TX), có / chưa có CCHN (?cchn=1|0), tìm theo tên / SĐT (?q=)
        // "KTV Thuê" / "TX Thuê": tên dùng chung cho Xếp lịch, không phải người thật → ẩn khỏi danh sách (Xếp lịch vẫn chọn được)
        $hired = self::hiredNames();
        $visible = fn () => Staff::query()->whereNotIn('staff_name', $hired);
        $query = $visible();
        if (in_array($request->role, ['KTV', 'TX'], true)) {
            $query->where('staff_role', $request->role);
        }
        if (in_array((string) $request->cchn, ['0', '1'], true)) {
            $query->where('staff_certificate', (int) $request->cchn);
        }
        if ($request->filled('q')) {
            $q = trim((string) $request->q);
            $query->where(fn ($w) => $w->where('staff_name', 'LIKE', "%{$q}%")->orWhere('staff_phone', 'LIKE', "%{$q}%"));
        }
        $getAllStaff = $query->with('user.profile')
            // Kỹ thuật viên trước, tài xế sau; trong nhóm theo tên (tiêu đề nhóm ở trang)
            ->orderByRaw("CASE WHEN staff_role = 'KTV' THEN 0 ELSE 1 END")->orderBy('staff_name')->paginate(50)->withQueryString();
        $counts = [
            'all' => $visible()->count(),
            'KTV' => $visible()->where('staff_role', 'KTV')->count(),
            'TX' => $visible()->where('staff_role', 'TX')->count(),
        ];

        return view('pages.admin.staff.index', compact('getAllStaff', 'counts', 'hired'));
    }

    /** Nhân sự "thuê ngoài" dùng trong Xếp lịch (KTV Thuê, TX Thuê): không cho xóa, đổi tên */
    public static function hiredNames(): array
    {
        return array_values(array_filter([config('schedule.hired_ktv'), config('schedule.hired_driver')]));
    }

    public function create()
    {
        $accounts = self::accountOptions();
        return view('pages.admin.staff.create', compact('accounts'));
    }

    /**
     * Tài khoản đăng nhập để gắn với nhân viên: [id => "Họ tên hồ sơ · tên đăng nhập"]. Tài khoản đã gắn người khác vẫn
     * hiện (chọn lại thì chuyển sang người này), kèm ghi chú đang gắn với ai.
     */
    public static function accountOptions(?int $exceptStaffId = null): array
    {
        $linked = Staff::whereNotNull('user_id')->when($exceptStaffId, fn ($q) => $q->where('id', '!=', $exceptStaffId))
            ->pluck('staff_name', 'user_id');
        // Tài khoản đã khóa (người đã nghỉ) không chọn được; nhân viên đang gắn sẵn thì vẫn hiện để không mất liên kết
        $current = $exceptStaffId ? Staff::whereKey($exceptStaffId)->value('user_id') : null;
        return \App\Models\User::with('profile')->where(fn ($q) => $q->whereNull('locked_at')->when($current, fn ($w) => $w->orWhere('id', $current)))
            ->orderBy('name')->get()->mapWithKeys(function ($u) use ($linked) {
            $full = trim(($u->profile->profile_firstname ?? '') . ' ' . ($u->profile->profile_lastname ?? ''));
            $label = ($full !== '' ? $full . ' · ' : '') . $u->name . ($u->department ? ' (' . $u->department . ')' : '');
            if (isset($linked[$u->id])) {
                $label .= ' — đang gắn với ' . $linked[$u->id];
            }
            return [$u->id => $label];
        })->all();
    }

    /** Lưu tài khoản gắn với nhân viên; một tài khoản chỉ gắn một nhân viên (gắn người mới thì bỏ ở người cũ) */
    private static function linkAccount(Staff $staff, Request $request): void
    {
        $uid = (int) $request->input('user_id');
        $staff->user_id = $uid > 0 && \App\Models\User::whereKey($uid)->exists() ? $uid : null;
        if ($staff->user_id) {
            Staff::where('user_id', $staff->user_id)->when($staff->id, fn ($q) => $q->where('id', '!=', $staff->id))
                ->update(['user_id' => null]);
        }
    }

    public function store(StaffRequestForm $request)
    {
        $data = $request->all();
        $staff = new Staff();
        $staff->staff_name = $data['staff_name'];
        $staff->staff_phone = $data['staff_phone'];
        $staff->staff_gender = $data['staff_gender'];
        $staff->staff_birthday = $data['staff_birthday'];
        $staff->staff_role = $data['staff_role'];
        $staff->staff_certificate = $request->boolean('staff_certificate');
        $staff->staff_certificate_note = $request->filled('staff_certificate_note') ? trim($data['staff_certificate_note']) : null;
        self::linkAccount($staff, $request);
        $staff->save();
        return Redirect::route('staff.index')->with('success', 'Thêm nhân viên thành công');
    }

    public function edit($id)
    {
        $staff = Staff::findOrFail($id);
        $hired = in_array($staff->staff_name, self::hiredNames(), true);
        $accounts = self::accountOptions($staff->id);
        return view('pages.admin.staff.edit', compact('staff', 'hired', 'accounts'));
    }
    public function update(StaffRequestForm $request, $id)
    {
        $data = $request->all();
        $staff = Staff::findOrFail($id);
        // "KTV Thuê" / "TX Thuê" là tên cố định Xếp lịch dùng: giữ nguyên tên và vai trò
        if (in_array($staff->staff_name, self::hiredNames(), true)) {
            $data['staff_name'] = $staff->staff_name;
            $data['staff_role'] = $staff->staff_role;
        }
        $staff->staff_name = $data['staff_name'];
        $staff->staff_phone =  $data['staff_phone'];
        $staff->staff_gender = $data['staff_gender'];
        $staff->staff_birthday = $data['staff_birthday'];
        $staff->staff_role = $data['staff_role'];
        $staff->staff_certificate = $request->boolean('staff_certificate');
        $staff->staff_certificate_note = $request->filled('staff_certificate_note') ? trim($data['staff_certificate_note']) : null;
        // Nhân sự thuê ngoài là tên dùng chung, không gắn tài khoản
        if (!in_array($staff->staff_name, self::hiredNames(), true)) {
            self::linkAccount($staff, $request);
        }
        $staff->save();
        return Redirect::route('staff.index')->with('success', 'Cập nhật thông tin nhân viên thành công');
    }

    public function destroy($id)
    {
        $staff = Staff::findOrFail($id);
        if (in_array($staff->staff_name, self::hiredNames(), true)) {
            return Redirect::route('staff.index')->with('error', '"' . $staff->staff_name . '" là nhân sự thuê ngoài dùng trong Xếp lịch, không xóa được.');
        }
        $name = $staff->staff_name;
        $staff->leaves()->delete();
        $staff->delete();
        return Redirect::route('staff.index')->with('success', 'Đã xóa nhân viên ' . $name . '. Các lịch xe cũ vẫn giữ tên người này.');
    }
    //End Admin

    public function formatDate($date)
    {
        $format = explode("/", $date);
        $day = array_shift($format);
        $year = array_pop($format);
        $month = implode(" ", $format);
        $dateFormat = $year . "-" . $month . "-" . $day;
        return $dateFormat;
    }
}
