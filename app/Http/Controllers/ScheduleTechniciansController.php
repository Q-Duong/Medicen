<?php

namespace App\Http\Controllers;

use App\Models\CarKTV;
use App\Services\Schedule\ActualCases;
use App\Services\Schedule\Timekeeping;
use App\Services\Claude\AssistantAccess;
use App\Models\Staff;
use Illuminate\Http\Request;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\PerformanceAnalysis;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

class ScheduleTechniciansController extends Controller
{
	public function index()
	{
		$date = Carbon::now()->startOfMonth();
		$currentYear     = $date->year;
		$currentMonth    = $date->format('F');
		$currentMonthNum = $date->month;
		$dayInMonth      = $date->daysInMonth;

		$firstDayOfThisMonth = $date->toDateString();
		$lastDayOfThisMonth  = $date->copy()->endOfMonth()->toDateString();

		$rawOrders = Order::getScheduleTechnologist($firstDayOfThisMonth, $lastDayOfThisMonth);

		$filteredOrders = $rawOrders->filter(function ($order) {
			return $order->status_id != 0 && $order->order_surcharge == 0;
		});

		$scheduleData = $filteredOrders->groupBy('car_name')
			->map(function ($ordersByCar) {
				return $ordersByCar->groupBy(function ($item) {
					return Carbon::parse($item->ord_start_day)->format('Y-m-d');
				})->map(function ($ordersByDate) {
					return $ordersByDate->values()->map(function ($order, $index) {
						$order->stt = $index + 1;
						return $order;
					});
				});
			});

		$technicianData = $filteredOrders
			->flatMap(function ($order) {
				return [$order->car_ktv_name_1, $order->car_ktv_name_2];
			})
			->filter()
			->unique()
			->values();

		$months = [];
		for ($m = 1; $m <= 12; $m++) {
			$months[] = date('F', mktime(0, 0, 0, $m, 1, date('Y')));
		}

		$ktvStats = $this->ktvStats($date, null);

		return view('pages.client.schedule.technicians.index', compact(
			'ktvStats',
			'scheduleData',
			'technicianData',
			'months',
			'currentMonth',
			'currentMonthNum',
			'currentYear',
			'dayInMonth',
		));
	}

	public function select(Request $request)
	{
		$monthNum = Carbon::parse('1 ' . $request->month)->month;
		$date = Carbon::createFromDate($request->year, $monthNum, 1);
		$currentYear     = $date->year;
		$currentMonth    = $date->format('F');
		$currentMonthNum = $date->month;
		$dayInMonth      = $date->daysInMonth;

		$firstDayOfThisMonth = $date->copy()->startOfMonth()->toDateString();
		$lastDayOfThisMonth  = $date->copy()->endOfMonth()->toDateString();

		$rawOrders = Order::getScheduleTechnologist($firstDayOfThisMonth, $lastDayOfThisMonth);

		$filteredOrders = $rawOrders->filter(function ($order) {
			return $order->status_id != 0 && $order->order_surcharge == 0;
		});

		$scheduleData = $filteredOrders->groupBy('car_name')
			->map(function ($ordersByCar) {
				return $ordersByCar->groupBy(function ($item) {
					return Carbon::parse($item->ord_start_day)->format('Y-m-d');
				})->map(function ($ordersByDate) {
					return $ordersByDate->values()->map(function ($order, $index) {
						$order->stt = $index + 1;
						return $order;
					});
				});
			});

		$technicianData = $filteredOrders
			->flatMap(function ($order) {
				return [$order->car_ktv_name_1, $order->car_ktv_name_2];
			})
			->filter()
			->unique()
			->values();
			
		$view = view('pages.client.schedule.technicians.render', compact(
			'scheduleData',
			'currentMonth',
			'currentMonthNum',
			'currentYear',
			'dayInMonth',
		))->render();

		return response()->json(array('success' => true, 'html' => $view, 'technicianData' => $technicianData, 'day' => $dayInMonth,
			'stats' => $this->ktvStats($date, null)));
	}

	public function selectTechnician(Request $request)
	{
		$monthNum = Carbon::parse('1 ' . $request->month)->month;
		$date = Carbon::createFromDate($request->year, $monthNum, 1);
		$currentYear     = $date->year;
		$currentMonth    = $date->format('F');
		$currentMonthNum = $date->month;
		$dayInMonth      = $date->daysInMonth;

		$firstDayOfThisMonth = $date->copy()->startOfMonth()->toDateString();
		$lastDayOfThisMonth  = $date->copy()->endOfMonth()->toDateString();
		if ($request->param == 'all') {
			$rawOrders = Order::getScheduleTechnologist($firstDayOfThisMonth, $lastDayOfThisMonth);
		} else {
			$rawOrders = Order::getScheduleTechnicianSearch($firstDayOfThisMonth, $lastDayOfThisMonth, $request->param);
		}

		$filteredOrders = $rawOrders->filter(function ($order) {
			return $order->status_id != 0 && $order->order_surcharge == 0;
		});

		$scheduleData = $filteredOrders->groupBy('car_name')
			->map(function ($ordersByCar) {
				return $ordersByCar->groupBy(function ($item) {
					return Carbon::parse($item->ord_start_day)->format('Y-m-d');
				})->map(function ($ordersByDate) {
					return $ordersByDate->values()->map(function ($order, $index) {
						$order->stt = $index + 1;
						return $order;
					});
				});
			});

		$html = view('pages.client.schedule.technicians.render', compact(
			'scheduleData',
			'currentMonth',
			'currentMonthNum',
			'currentYear',
			'dayInMonth',
		))->render();

		return response()->json(array('success' => true, 'html' => $html, 'day' => $dayInMonth,
			'stats' => $this->ktvStats($date, $request->param == 'all' ? null : (string) $request->param)));
	}

	public function update(Request $request)
	{
		// Ghi số ca thực tế + KPI phần 2: logic nằm ở App\Services\Schedule\ActualCases (trang Xếp lịch xe dùng chung)
		$order = Order::findOrFail($request->id);
		if ($order->isClosed()) {
			return response()->json(['success' => false, 'message' => Order::closedMessage($order->id)], 422);
		}
		app(ActualCases::class)->save($order, $request->all(), Auth::user());

		return response()->json(['success' => true]);
	}

	/**
	 * Tổng hợp tháng của KTV và tài xế (cùng cách tính trang Chấm công, App\Services\Schedule\Timekeeping):
	 * KTV: đã chụp = số ca KTV nhập sau khi chụp, dự kiến = số ca trên đơn chưa nhập;
	 * tài xế: số ca = số ca × hệ số bộ phận của đơn đã cập nhật, dự kiến = đơn chưa cập nhật, ca phụ KTV;
	 * cả hai: ở lại đêm = cộng orders.overnight, công tác trên 250km = cộng car_ktvs.work_over_250.
	 * Bỏ đơn mới (status 0) giống lịch đang hiện; bỏ KTV Thuê / TX Thuê khỏi danh sách.
	 * Ai thấy gì: chỉ Admin đầy đủ quyền thấy hết, cả tài xế (chọn một KTV thì chỉ KTV đó); tài khoản có họ tên
	 * trong hồ sơ trùng một KTV ở danh sách Nhân viên chỉ thấy số KTV của mình; tài khoản khác không thấy.
	 * Trả về HTML khối .accountant (nút "Tổng hợp" trên thanh lọc mở ra).
	 */
	private function ktvStats(Carbon $month, ?string $ktv): string
	{
		$timekeeping = app(Timekeeping::class);
		$orders = $timekeeping->orders($month)->filter(fn ($o) => (int) $o->status_id !== 0)->values();
		$summary = $timekeeping->month($month, $orders)->keyBy(fn ($r) => self::nameKey($r['nhan_vien']));
		$hired = fn ($n) => str_contains(self::nameKey($n), 'thuê');
		$ktvNames = $orders->flatMap(fn ($o) => [trim((string) $o->car_ktv_name_1), trim((string) $o->car_ktv_name_2)])
			->filter()->reject($hired)->unique()->sort()->values();
		$driverNames = $orders->map(fn ($o) => trim((string) $o->car_driver_name))
			->filter()->reject($hired)->unique()->sort()->values();

		$user = Auth::user();
		$single = true;
		if (!AssistantAccess::isFullAdmin($user)) {
			$own = $this->ownKtvName($user);
			if ($own === null) {
				return '';
			}
			[$ktvNames, $driverNames] = [collect([$own]), collect()];
		} elseif ($ktv !== null) {
			[$ktvNames, $driverNames] = [collect([trim($ktv)]), collect()];
		} else {
			$single = false;
		}

		// Đơn đã qua ngày chụp mà KTV chưa nhập số ca thực tế (chấm công sẽ thiếu): nhắc từng KTV (KTV 1 hoặc KTV 2)
		$missing = [];
		foreach ($timekeeping->missingActual($month, $orders) as $o) {
			foreach (array_unique(array_filter([trim((string) $o->car_ktv_name_1), trim((string) $o->car_ktv_name_2)])) as $n) {
				$missing[self::nameKey($n)][] = ['id' => $o->id, 'day' => Carbon::parse($o->ord_start_day)->format('d/m'), 'unit' => $o->unit];
			}
		}
		$row = fn ($name) => $summary->get(self::nameKey($name), [
			'nhan_vien' => $name, 'tong_so_ca' => 0, 'so_ca_ktv' => 0, 'so_ca_tx_phu_ktv' => 0,
			'o_lai_dem' => 0, 'cong_tac_tren_250' => 0, 'du_kien' => 0,
		]) + ['missing' => $missing[self::nameKey($name)] ?? []];

		return view('pages.client.schedule.technicians.stats', [
			'ktvRows' => $ktvNames->map($row)->values(),
			'driverRows' => $driverNames->map($row)->values(),
			'single' => $single,
		])->render();
	}

	/** Tên KTV trên lịch của tài khoản đang đăng nhập: họ tên trong hồ sơ trùng một KTV ở danh sách Nhân viên (staffs) */
	private function ownKtvName($user): ?string
	{
		// Trang Nhân viên đã gắn tài khoản cho KTV: dùng luôn, khỏi so họ tên
		$linked = $user ? Staff::where('user_id', $user->id)->where('staff_role', 'KTV')->value('staff_name') : null;
		if ($linked !== null) {
			return trim($linked);
		}
		$profile = $user?->profile;
		if (!$profile) {
			return null;
		}
		$candidates = [
			self::nameKey($profile->profile_firstname . ' ' . $profile->profile_lastname),
			self::nameKey($profile->profile_lastname . ' ' . $profile->profile_firstname),
		];
		$match = Staff::where('staff_role', 'KTV')->pluck('staff_name')
			->first(fn ($n) => in_array(self::nameKey($n), $candidates, true));

		return $match !== null ? trim($match) : null;
	}

	/** So tên không phân biệt hoa thường / khoảng trắng / cách gõ dấu */
	private static function nameKey(?string $name): string
	{
		$name = (string) $name;
		if (class_exists(\Normalizer::class)) {
			$name = \Normalizer::normalize($name, \Normalizer::FORM_C) ?: $name;
		}

		return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
	}
}
