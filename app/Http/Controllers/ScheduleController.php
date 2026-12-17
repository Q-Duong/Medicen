<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;

class ScheduleController extends Controller
{
	/** Đăng xuất từ các trang lịch (nút tài khoản trên header): về trang đăng nhập lịch */
	public function logout(Request $request)
	{
		Auth::logout();
		$request->session()->invalidate();
		$request->session()->regenerateToken();

		return Redirect::route('schedules.login');
	}

	public function showLogin()
	{
		// Đã đăng nhập (kể cả nhờ Ghi nhớ đăng nhập): vào thẳng trang lịch của mình
		if (Auth::check() && !Auth::user()->isLocked()) {
			return Redirect::route(self::homeRoute(Auth::user()));
		}

		return view('pages.client.schedule.login');
	}

	private static function homeRoute($user): string
	{
		return match ($user->name) {
			'Admin', 'Office' => 'schedules.results.index',
			'Sale' => 'schedules.sales.index',
			'Technician' => 'schedules.technicians.index',
			default => 'admin.home',
		};
	}

	public function login(Request $request)
	{
		$data = $request->all();
		$remember = $request->boolean('remember');
		if (Auth::attempt([
			'email' => $data['email'] ?? '',
			'password' => $data['password'] ?? '',
		], $remember)) {
			if (Auth::user()->isLocked()) {
				Auth::logout();
				return Redirect::route('schedules.login')->withInput($request->only('email', 'remember'))->with('error', 'Tài khoản này đã bị khóa. Liên hệ Admin nếu cần mở lại.');
			}
			\App\Http\Controllers\Auth\LoginController::rememberChoice($request, (string) $data['email'], $remember);

			return Redirect::route(self::homeRoute(Auth::user()));
		} else {
			return Redirect::route('schedules.login')->withInput($request->only('email', 'remember'))->with('error', 'Email hoặc mật khẩu không đúng. Vui lòng nhập lại.');
		}
	}

	//Drivers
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

		$driverData = $filteredOrders
			->flatMap(function ($order) {
				return [$order->car_driver_name];
			})
			->filter()
			->unique()
			->values();

		$months = [];
		for ($m = 1; $m <= 12; $m++) {
			$months[] = date('F', mktime(0, 0, 0, $m, 1, date('Y')));
		}

		return view('pages.client.schedule.drivers.index', compact(
			'scheduleData',
			'driverData',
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

		$driverData = $filteredOrders
			->flatMap(function ($order) {
				return [$order->car_driver_name];
			})
			->filter()
			->unique()
			->values();

		$view = view('pages.client.schedule.drivers.render', compact(
			'scheduleData',
			'currentMonth',
			'currentMonthNum',
			'currentYear',
			'dayInMonth',
		))->render();

		return response()->json(array('success' => true, 'html' => $view, 'driverData' => $driverData, 'day' => $dayInMonth));
	}

	public function selectDriver(Request $request)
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
			$rawOrders = Order::getScheduleDriverSearch($firstDayOfThisMonth, $lastDayOfThisMonth, $request->param);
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

		$html = view('pages.client.schedule.drivers.render', compact(
			'scheduleData',
			'currentMonth',
			'currentMonthNum',
			'currentYear',
			'dayInMonth',
		))->render();

		return response()->json(array('success' => true, 'html' => $html, 'day' => $dayInMonth));
	}

	public function calculateStatistics($statistics)
	{
		$stats = [
			'statistic_complete' => 0,
			'statistic_cas'      => 0,
			'statistic_ultrasound' => 0,
			'statistic_bone'     => 0,
			'statistic_mammogram' => 0,
			'statistic_35'       => 0,
			'statistic_8'        => 0,
			'statistic_10'       => 0,
			'statistic_N'        => 0,
			'statistic_T'        => 0,
			'statistic_G'        => 0,
			'statistic_A'        => 0,
			'statistic_K'        => 0,
		];

		$xray1Position = ['Phổi (1 Tư thế)', 'Cột sống thắt lưng (1 Tư thế)', 'Cột sống cổ (1 Tư thế)', 'Vai (1 Tư thế)', 'Gối (1 Tư thế)', 'Nhũ Ảnh', 'Khác'];
		$xray2Position = ['Phổi (2 Tư thế)', 'Cột sống thắt lưng (2 Tư thế)', 'Cột sống cổ (2 Tư thế)', 'Vai (2 Tư thế)', 'Gối (2 Tư thế)', 'Cổ tay (2 Tư thế)', 'Khuỷu tay (2 Tư thế)', 'Bàn tay (2 Tư thế)'];
		$ultraSound    = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];

		foreach ($statistics as $statistic) {
			if (in_array($statistic->status_id, [2, 3, 4]) && !in_array($statistic->ord_select, $ultraSound)) {
				$stats['statistic_cas'] += $statistic->order_quantity;
				$stats['statistic_35']  += $statistic->accountant_35X43;
				$stats['statistic_8']   += $statistic->accountant_8X10;
				$stats['statistic_10']  += $statistic->accountant_10X12;

				switch ($statistic->accountant_doctor_read) {
					case 'Nhân':
						$stats['statistic_N'] += $statistic->order_quantity;
						break;
					case 'Trung':
						$stats['statistic_T'] += $statistic->order_quantity;
						break;
					case 'Giang':
						$stats['statistic_G'] += $statistic->order_quantity;
						break;
					case 'Ân':
						$stats['statistic_A'] += $statistic->order_quantity;
						break;
					default:
						$stats['statistic_K'] += $statistic->order_quantity;
						break;
				}

				$multiplier = 0;
				if (in_array($statistic->ord_select, $xray1Position)) {
					$multiplier = 1;
				} elseif (in_array($statistic->ord_select, $xray2Position)) {
					$multiplier = 2;
				}

				if ($multiplier > 0) {
					$quantityToAdd = $statistic->order_quantity * $multiplier;
					$stats['statistic_complete'] += $quantityToAdd;
				}
			}

			if ($statistic->schedule_status) {
				if (in_array($statistic->ord_select, $ultraSound)) {
					$stats['statistic_ultrasound'] += $statistic->order_quantity;
				}
				if ($statistic->ord_select == "Đo loãng xương") {
					$stats['statistic_bone'] += $statistic->order_quantity;
				}
				if ($statistic->ord_select == "Nhũ Ảnh") {
					$stats['statistic_mammogram'] += $statistic->order_quantity;
				}
			}
		}
		return $stats;
	}
}
