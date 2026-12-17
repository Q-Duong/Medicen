<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use App\Exports\ExcelExport;
use App\Exports\MisaExport;
use App\Http\Requests\OrderClientRequestForm;
use App\Http\Requests\OrderRequestForm;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Unit;
use App\Models\Order;
use App\Models\OrderDetail;
use App\Models\Customer;
use App\Models\Accountant;
use App\Models\ExcelUpload;
use App\Models\HistoryEdit;
use App\Services\Accountant\OrderMoney;
use App\Models\TempFile;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use PDF;

class OrderController extends Controller
{
	//Client
	public function createOrderClient()
	{
		return view('pages.client.order.index');
	}

	public function storeOrderClient(Request $request)
	{
		$this->checkOrder($request);
		DB::beginTransaction();
		try {
			$data = $request->all();
			$ultraSound = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];
			$customer = new Customer();
			$customer->customer_name = $data['customer_name'];
			$customer->customer_phone = $data['customer_phone'];
			$customer->customer_address = $data['customer_address'];
			$customer->customer_note = '';
			$customer->save();

			$orderDetail = new OrderDetail();
			$orderDetail->ord_start_day = $data['ord_start_day'];
			$orderDetail->ord_end_day = $data['ord_end_day'];
			$orderDetail->ord_select = $data['ord_select'];
			$orderDetail->ord_doctor_read = '';
			$orderDetail->ord_film = '';
			$orderDetail->ord_form = 'ko in';
			$orderDetail->ord_print = '';
			$orderDetail->ord_form_print = '';
			$orderDetail->ord_print_result = '';
			$orderDetail->ord_film_sheet = '';
			$orderDetail->ord_note = '';
			$orderDetail->ord_deadline = '';
			$orderDetail->ord_deliver_results = '';
			$orderDetail->ord_cty_name = '';
			$orderDetail->ord_time = '';
			$orderDetail->ord_list_file = '';
			$orderDetail->ord_list_file_path = '';
			$orderDetail->ord_email = '';
			if (in_array($request->ord_select, $ultraSound)) {
				$orderDetail->ord_type = 2;
			} else {
				$orderDetail->ord_type = 1;
			}
			$orderDetail->save();

			$order = new Order();
			$order->customer_id = $customer->id;
			$order->order_detail_id = $orderDetail->id;
			$order->unit_id = 1;
			$order->order_quantity = $data['order_quantity'];
			$order->order_cost = 0;
			$order->order_all_in_one = 0;
			$order->order_price = 0;
			$order->order_discount = 0;
			$order->order_profit = 0;
			$order->status_id = 0;
			$order->schedule_status = 0;
			$order->order_warning = 'Không';
			$order->accountant_updated = 0;
			$order->save();

			$format = explode("-", $data['ord_start_day']);

			$accountant = new Accountant();
			$accountant->order_id = $order->id;
			$accountant->accountant_owe = 0;
			$accountant->accountant_amount_paid = 0;

			if ($format[1] == 10) {
				$accountant->accountant_month = $format[1];
			} else {
				$month = explode("0", $format[1]);
				if (count($month) > 1) {
					$accountant->accountant_month = $month[1];
				} else {
					$accountant->accountant_month = $month[0];
				}
			}
			$accountant->save();

			DB::commit();
			return Redirect::route('order.clients.alert');
		} catch (\Exception $e) {
			DB::rollback();
			return Redirect()->back();
		}
	}

	public function createOrderDetailsClient()
	{
		return view('pages.client.order.index_details');
	}

	public function storeOrderDetailsClient(OrderClientRequestForm $request)
	{
		DB::beginTransaction();
		try {
			$data = $request->all();
			$ultraSound = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];
			$customer = new Customer();
			$customer->customer_name = $data['customer_name'];
			$customer->customer_phone = $data['customer_phone'];
			$customer->customer_address = $data['customer_address'];
			$customer->save();

			$orderDetail = new OrderDetail();
			$orderDetail->ord_start_day = $data['ord_start_day'];
			$orderDetail->ord_end_day = $data['ord_start_day'];
			$orderDetail->ord_select = 'Phổi (1 Tư thế)';
			$orderDetail->ord_film = $data['ord_film'];
			$orderDetail->ord_form = $data['ord_film'] == '' ? 'ko in' : $data['ord_form'];
			// $orderDetail->ord_note = $data['ord_note'];
			$orderDetail->ord_cty_name = $data['ord_cty_name'];
			$orderDetail->ord_time = $data['ord_time'];
			$orderDetail->ord_list_file = '';
			$orderDetail->ord_list_file_path = '';
			$orderDetail->ord_email = '';
			if (in_array($request->ord_select, $ultraSound)) {
				$orderDetail->ord_type = 2;
			} else {
				$orderDetail->ord_type = 1;
			}
			$orderDetail->save();

			$order = new Order();
			$order->customer_id = $customer->id;
			$order->order_detail_id = $orderDetail->id;
			$order->unit_id = 1;
			$order->order_quantity = $data['order_quantity'];
			$order->order_price = 0;
			$order->order_all_in_one = 0;
			$order->order_cost = 0;
			$order->order_discount = 0;
			$order->order_profit = 0;
			$order->status_id = 0;
			$order->schedule_status = 0;
			$order->order_warning = 'Không';
			$order->accountant_updated = 0;
			$order->save();

			// for($i=0 ;$i<=4; $i++){
			//     $car = new CarKTV();
			//     $car->order_id = $order->order_id;
			//     $car->car_name = $i+1;
			// 	$car->car_active = 0;
			// 	$car->car_driver_name = '';
			// 	$car->car_ktv_name_1 = '';
			// 	$car->car_ktv_name_2 = '';
			// 	$car->order_quantity_draft = 0;
			//     $car->save();
			// }

			$format = explode("-", $data['ord_start_day']);

			$accountant = new Accountant();
			$accountant->order_id = $order->id;
			$accountant->accountant_owe = 0;
			$accountant->accountant_amount_paid = 0;

			if ($format[1] == 10) {
				$accountant->accountant_month = $format[1];
			} else {
				$month = explode("0", $format[1]);
				if (count($month) > 1) {
					$accountant->accountant_month = $month[1];
				} else {
					$accountant->accountant_month = $month[0];
				}
			}
			$accountant->save();
			DB::commit();
			return Redirect::route('order.clients.alert');
		} catch (\Exception $e) {
			DB::rollback();
			return Redirect::route('home.index');
		}
	}

	public function successfulRegistration()
	{
		return view('pages.client.successful_medical_registration');
	}

	//Admin

	public function index(Request $request)
	{
		// Thẻ đếm theo trạng thái: theo các ô lọc đang chọn (trừ chính trạng thái)
		$baseQuery = \App\Services\OrderFilters::apply(\App\Services\OrderFilters::base(), $request, ['status_id', 'schedule_status']);

		// 2. Clone Query gốc để đếm động cho thẻ thống kê
		$summary = [
			'all' => (clone $baseQuery)->count(),
			'new' => (clone $baseQuery)->where('orders.status_id', 0)->count(),
			'processing' => (clone $baseQuery)->where('orders.status_id', 1)->count(),
			'schedule' => (clone $baseQuery)->where('orders.status_id', 5)->count(),
			'updated' => (clone $baseQuery)->where('orders.status_id', 2)->count(),
			'revenue_updated' => (clone $baseQuery)->where('orders.status_id', 4)->count(),
			'completed' => (clone $baseQuery)->where('orders.status_id', 3)->count(),
		];

		$getAll = Order::getAll($request);

		// Gợi ý các ô lọc (liên kết với nhau: mỗi ô chỉ còn giá trị có đơn theo các ô khác)
		$filterOptions = \App\Services\OrderFilters::options($request);
		return view('pages.admin.order.index', compact('getAll', 'summary', 'filterOptions'));
	}

	/** Gợi ý các ô lọc danh sách đơn theo các ô đang chọn (trang gọi lại mỗi khi đổi một ô lọc) */
	public function filterOptions(Request $request)
	{
		return response()->json(\App\Services\OrderFilters::options($request));
	}

	public function create(Request $request)
	{
		// Mở từ Nhật ký trao đổi khách: điền sẵn bản nháp AI của đợt (chỉ khi form chưa có dữ liệu nhập lại sau lỗi)
		$dot = (int) $request->query('nhat_ky_dot');
		if ($dot && ($draft = session('sales_draft.' . $dot)) && !session()->hasOldInput()) {
			session()->now('_old_input', $draft['input']);
			session()->now('salesDraft', $draft['meta']);
		}
		$getAllUnit = Unit::orderBy('unit_code', 'ASC')->get();
		return view('pages.admin.order.create')->with(compact('getAllUnit'));
	}

	public function store(OrderRequestForm $request)
	{

		DB::beginTransaction();
		try {
			$data = $request->all();
			// Số ca có thể gõ kèm dấu chấm (1.200): chỉ lấy chữ số
			$data['order_quantity'] = preg_replace('/\D/', '', (string) ($data['order_quantity'] ?? ''));

			$ultraSound = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];

			$customer = new Customer();

			$customer->customer_name = $data['customer_name'];
			$customer->customer_phone = $data['customer_phone'];
			$customer->customer_address = $data['customer_address'];
			$customer->customer_location = $data['customer_location'];
			$customer->save();

			$orderDetail = new OrderDetail();
			$orderDetail->ord_start_day = $data['ord_start_day'];
			$orderDetail->ord_end_day = $data['ord_start_day'];
			$orderDetail->ord_session = $data['ord_session'];
			$orderDetail->ord_select = $data['ord_select'];
			$orderDetail->ord_doctor_read = $data['ord_doctor_read'];
			$orderDetail->ord_film = $data['ord_film'];
			$orderDetail->ord_form = $data['ord_form'];
			$orderDetail->ord_print = $data['ord_print'];
			$orderDetail->ord_form_print = $data['ord_form_print'];
			$orderDetail->ord_print_result = $data['ord_print_result'];
			$orderDetail->ord_film_sheet = $data['ord_film_sheet'];
			$orderDetail->ord_note = $data['ord_note'];
			$orderDetail->ord_deadline = $this->deadlineFunction($data['ord_start_day'], $data['unit_id'], $data['order_quantity']);
			$orderDetail->ord_deliver_results = $data['ord_deliver_results'];
			$orderDetail->ord_cty_name = $data['ord_cty_name'];
			$orderDetail->ord_time = $data['ord_time'];
			$orderDetail->ord_email = $data['ord_email'];
			$get_file = $request->ord_list_file;
			if ($get_file) {
				$name = '';
				$path = '';
				foreach ($get_file as $key => $file) {
					$tmp_file = TempFile::where('filename', $file)->first();
					$name .= $tmp_file->filename . ',';
					$path .= $tmp_file->folder . ',';
					$tmp_file->delete();
				}
				$orderDetail->ord_list_file = substr($name, 0, -1);
				$orderDetail->ord_list_file_path = substr($path, 0, -1);
			} else {
				$orderDetail->ord_list_file = '';
				$orderDetail->ord_list_file_path = '';
			}

			if (in_array($request->ord_select, $ultraSound)) {
				$orderDetail->ord_type = 2;
			} else {
				$orderDetail->ord_type = 1;
			}
			$orderDetail->save();

			$order = new Order();
			$order->customer_id = $customer->id;
			$order->order_detail_id = $orderDetail->id;
			$order->unit_id = $data['unit_id'];
			$order->status_id = 5;
			$order->order_quantity = $data['order_quantity'];
			$order->order_price = formatPrice($data['order_price']);
			$order->order_cost = $data['order_all_in_one'] == 0 ? formatPrice($data['order_cost']) : 0;
			$order->order_all_in_one = $data['order_all_in_one'];
			$order->order_percent_discount = $data['order_percent_discount'];
			$order->order_vat = $data['order_vat'];
			$order->order_discount = 0;
			$order->order_profit = 0;
			$order->schedule_status = 0;
			$order->accountant_updated = 0;
			$order->order_warning = $data['order_warning'];
			$order->order_surcharge = $data['order_surcharge'];
			$order->overnight = $data['overnight'];
			$order->complete = $data['complete'] ?? ($order->complete ?? 0); // nút Cập nhật / Chưa hoàn thành; thiếu thì giữ giá trị cũ
			$order->save();

			if ($request->filled('excel_upload_id')) {
				$upload = ExcelUpload::find($request->excel_upload_id);
				if ($upload && ! $upload->order_id) {
					$upload->syncWithOrder($order->id, (bool) $order->complete);
				}
			}

			$monthFormat = explode("-", $data['ord_start_day']);
			$accountant = new Accountant();
			$accountant->order_id = $order->id;
			$accountant->accountant_owe = formatPrice($data['order_price']);
			$accountant->accountant_amount_paid = 0;
			$accountant->accountant_distance = $data['accountant_distance'];
			if ($monthFormat[1] == 10) {
				$accountant->accountant_month = $monthFormat[1];
			} else {
				$month = explode("0", $monthFormat[1]);
				if (count($month) > 1) {
					$accountant->accountant_month = $month[1];
				} else {
					$accountant->accountant_month = $month[0];
				}
			}
			$accountant->save();

			// Đơn mới: tính Chiết khấu, Lợi nhuận, Còn nợ ngay (cùng công thức trang Công nợ)
			OrderMoney::sync($order, $accountant, OrderMoney::MONEY_FIELDS);

			$history = new HistoryEdit();
			$history->order_id = $order->id;
			$history->user_name = Auth::user()->email;
			$history->history_action = 'Thêm đơn hàng';
			$history->save();
			// Nhóm đi chung: Sale tích các đơn cùng đơn vị, cùng ngày ở form
			$group = $request->filled('group_touched') ? app(\App\Services\OrderGroups::class)->sync($order, (array) $request->input('group_with', [])) : null;
			// Sales đồng ý sửa giá các đơn chung nhóm theo hợp đồng (bậc giá theo tổng số ca của nhóm)
			$repriced = $this->repriceGroup($request, $order);
			DB::commit();
			$msg = 'Thêm đơn hàng thành công' . ($group ? " · nhóm đi chung {$group->code}" : '') . $repriced;
			// Lên đơn từ nhật ký trao đổi khách: nối đợt với đơn, ghi Sales đã sửa gì so với AI, mở đợt kế tiếp
			if ($next = $this->afterSalesDraft($request, $order, $msg)) {
				return $next;
			}
			return Redirect::route('order.index')->with('success', $msg);
		} catch (\Exception $e) {
			DB::rollback();
			return Redirect()->back()->withInput()->with('error', 'Thêm đơn hàng thất bại');
		}
	}

	public function edit($order_id)
	{
		$order = Order::getOneOrder($order_id);
		$files = array_combine(explode(',', $order->ord_list_file), explode(',', $order->ord_list_file_path));
		$getAllUnit = Unit::orderBy('unit_code', 'ASC')->get();
		// Lịch xe hiện tại: nếu đổi ngày / buổi chụp thì lịch này sẽ bị hủy (form hỏi xác nhận trước)
		$schedule = \App\Models\CarKTV::where('order_id', $order_id)->where('car_active', 1)->first();
		// Đơn đã chụp xong: đổi ngày / buổi vẫn giữ lịch (form không hỏi hủy lịch)
		$scheduleKept = $schedule && \App\Services\Schedule\ScheduleCancel::keepsScheduleOnReschedule($order->status_id);
		// Đơn đã hoàn thành: form chỉ xem
		$orderClosed = (int) $order->status_id === Order::STATUS_CLOSED;
		// Đã có số ca thực tế (Kết quả đã cập nhật): khóa số lượng + hình thức in phim
		// Admin (role 0) sửa được mọi ô, trừ đơn đã hoàn thành
		$isAdmin = (int) Auth::user()->role === 0;
		$adminOverride = $isAdmin && !$orderClosed && in_array((int) $order->status_id, array_merge(Order::QTY_LOCKED_STATUSES, OrderMoney::LOCKED_STATUSES), true);
		// Đơn phụ thu ở trạng thái 2: không qua Kết quả nên số lượng do Sale nhập, chưa khóa (khóa khi kế toán cập nhật doanh thu)
		$qtyLocked = !$isAdmin && !((int) $order->order_surcharge === 1 && (int) $order->status_id === 2)
			&& in_array((int) $order->status_id, Order::QTY_LOCKED_STATUSES, true);
		// Đã cập nhật doanh thu / đã chốt: khóa các ô tiền (hiện nhãn "đã khóa" trên từng ô)
		$moneyLocked = $orderClosed || (!$isAdmin && in_array((int) $order->status_id, OrderMoney::LOCKED_STATUSES, true));
		// Nhóm đi chung hiện tại
		$groupId = Order::whereKey($order_id)->value('order_group_id');
		$groupCode = $groupId ? \App\Models\OrderGroup::whereKey($groupId)->value('code') : null;
		$groupMembers = $groupId ? Order::where('order_group_id', $groupId)->where('id', '!=', $order_id)->pluck('id')->all() : [];
		// Kiểm soát giá: đơn lỗ / biên thấp / chiết khấu cao cần kế toán duyệt (Phân tích tài chính → Duyệt giá)
		$priceCheck = app(\App\Services\Accounting\PriceGuard::class)->forOrder((int) $order_id);
		// Cảnh báo khi bấm Lưu (org-order.js): đổi ngày, đơn vị, tiền khi đã xuất hóa đơn, số ca, phụ thu
		$invoice = Accountant::where('order_id', $order_id)->first(['accountant_number', 'accountant_date']);
		$guard = [
			'mode' => 'edit',
			'id' => (int) $order_id,
			'scheduled' => $schedule && !$scheduleKept,
			'scheduleText' => $schedule ? \App\Services\Schedule\ScheduleBoard::carLabel($schedule->car_name) . ', TX ' . ($schedule->car_driver_name ?: '—')
				. ($schedule->car_ktv_name_1 ? ', KTV ' . collect([$schedule->car_ktv_name_1, $schedule->car_ktv_name_2])->filter()->join(', ') : '') : null,
			'shot' => \App\Services\Schedule\ScheduleCancel::keepsScheduleOnReschedule($order->status_id),
			'group' => $groupCode,
			'invoice' => trim((string) ($invoice->accountant_number ?? '')) ?: null,
			'invoiceDate' => $invoice && $invoice->accountant_date ? smartFormatDate($invoice->accountant_date) : null,
			// Giá trị đang lưu (form có thể đang hiện số vừa nhập lại sau lỗi kiểm tra)
			'old' => ['date' => (string) $order->ord_start_day, 'session' => trim((string) $order->ord_session) ?: 'Cả ngày',
				'unit' => (string) $order->unit_id, 'qty' => (int) $order->order_quantity, 'surcharge' => (string) (int) $order->order_surcharge,
				'print' => collect(['ord_doctor_read', 'ord_film', 'ord_form', 'ord_print', 'ord_form_print', 'ord_print_result', 'ord_film_sheet', 'order_warning'])
					->mapWithKeys(fn ($f) => [$f => (string) ($order->{$f} ?? '')])->all()],
			// Ngày chụp còn bao xa (đổi in phim / phiếu sát ngày thì nhắc gấp)
			'today' => now()->toDateString(),
		];
		$this->keepOldInput($order);
		return view('pages.admin.order.edit', compact('order', 'getAllUnit', 'files', 'schedule', 'scheduleKept', 'orderClosed', 'qtyLocked', 'moneyLocked', 'adminOverride', 'groupCode', 'groupMembers', 'priceCheck', 'guard'));
	}

	public function update(OrderRequestForm $request, $order_id)
	{
		$data = $request->all();
		// Số ca có thể gõ kèm dấu chấm (1.200): chỉ lấy chữ số
		$data['order_quantity'] = preg_replace('/\D/', '', (string) ($data['order_quantity'] ?? ''));
		$ultraSound = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];
		$order = Order::findOrFail($order_id);
		// Đơn đã hoàn thành: không sửa gì nữa
		if ($order->isClosed()) {
			return Redirect::route('order.edit', $order_id)->with('error', Order::closedMessage($order_id));
		}
		// Ngày / buổi trước khi sửa: đơn đã xếp xe mà đổi thì phải hủy lịch, đơn về "Chưa lên lịch"
		$oldDetail = OrderDetail::findOrFail($order->order_detail_id);
		$oldStart = (string) $oldDetail->ord_start_day;
		$oldSession = trim((string) $oldDetail->ord_session) ?: 'Cả ngày';
		$oldUnit = $order->unit_id;
		$oldStatus = (int) $order->status_id;
		// Đơn đã cập nhật doanh thu (4) / đã chốt (3) ở trang Công nợ: KHÔNG sửa các ô ảnh hưởng đến tiền,
		// giữ nguyên số trong database (kể cả khi form bị sửa tay gửi lên)
		// Admin (role 0) sửa được cả các ô bị khóa (tiền, số lượng, phần in phim…) — đơn đã hoàn thành đã chặn ở trên
		$isAdmin = (int) Auth::user()->role === 0;
		$moneyLocked = !$isAdmin && OrderMoney::isLocked($order);
		if ($moneyLocked) {
			$data = array_merge($data, OrderMoney::lockedFormValues($order));
		}
		// Đã có số ca thực tế (2: Kết quả đã cập nhật, 4: kế toán đã cập nhật doanh thu): giữ nguyên số lượng và cả phần
		// in phim / in phiếu / cảnh báo trong database (form khóa 2 ô này; gửi tay lên cũng không đổi được)
		if (!$isAdmin && !((int) $order->order_surcharge === 1 && (int) $order->status_id === 2)
			&& in_array((int) $order->status_id, Order::QTY_LOCKED_STATUSES, true)) {
			$data['order_quantity'] = $order->order_quantity;
			// Cả phần in phim / in phiếu / bác sĩ đọc / phim & phiếu / cảnh báo đơn: giữ như cũ
			foreach (Order::PRINT_LOCKED_FIELDS as $f) {
				$data[$f] = $oldDetail->{$f};
			}
			$data['order_warning'] = $order->order_warning;
		}
		$moneyBefore = OrderMoney::snapshot($order);
		$order->unit_id = $data['unit_id'];
		// Trước đây mọi đơn (trừ 5) bị đưa về 1 "Đang xử lý" mỗi lần sửa, kể cả đơn đã cập nhật số ca (2),
		// đã cập nhật doanh thu (4), đã chốt (3). Giờ chỉ đơn mới (0) chuyển sang 1, còn lại giữ nguyên.
		if ((int) $order->status_id === 0) {
			$order->status_id = 1;
		}
		$order->order_quantity = $data['order_quantity'];
		$order->order_price = formatPrice($data['order_price']);
		$order->order_cost = $data['order_all_in_one'] == 0 ? formatPrice($data['order_cost']) : 0;
		$order->order_all_in_one = $data['order_all_in_one'];
		$order->order_percent_discount = $data['order_percent_discount'];
		$order->order_vat = $data['order_vat'];
		$order->order_warning = $data['order_warning'];
		$order->order_surcharge = $data['order_surcharge'];
		$order->overnight = $data['overnight'];
		$order->complete = $data['complete'] ?? ($order->complete ?? 0); // nút Cập nhật / Chưa hoàn thành; thiếu thì giữ giá trị cũ
		$order->save();

		ExcelUpload::where('order_id', $order->id)->first()
			?->syncWithOrder($order->id, (bool) $order->complete);

		$monthFormat = explode("-", $data['ord_start_day']);
		$accountant = Accountant::where('order_id', $order_id)->first();
		$accountant->accountant_distance = $data['accountant_distance'];
		if ($monthFormat[1] == 10) {
			$accountant->accountant_month = $monthFormat[1];
		} else {
			$month = explode("0", $monthFormat[1]);
			if (count($month) > 1) {
				$accountant->accountant_month = $month[1];
			} else {
				$accountant->accountant_month = $month[0];
			}
		}
		$accountant->save();

		// Tiền: chỉ khi các ô tiền thật sự đổi mới tính lại Chiết khấu, Lợi nhuận, Còn nợ (cùng công thức trang Công nợ;
		// Còn nợ = Thành tiền − Đã thanh toán, không còn bị đưa về bằng Thành tiền mỗi lần sửa đơn)
		if (!$moneyLocked) {
			$moneyChanged = OrderMoney::changedFields($moneyBefore, $order);
			OrderMoney::sync($order, $accountant, $moneyChanged);
			// Admin sửa số ca / tiền ở đơn đang có cảnh báo "số ca đổi sau khi cập nhật doanh thu" = đã xử lý
			if ($moneyChanged && $order->qty_changed_from !== null) {
				OrderMoney::clearQtyFlag($order);
				$order->save();
			}
		}

		$customer_id = $order->customer_id;
		$order_detail_id = $order->order_detail_id;

		$customer = Customer::findOrFail($customer_id);
		$customer->customer_name = $data['customer_name'];
		$customer->customer_phone = $data['customer_phone'];
		$customer->customer_address = $data['customer_address'];
		$customer->customer_location = $data['customer_location'];
		$customer->save();

		$orderDetail = OrderDetail::findOrFail($order_detail_id);
		$orderDetail->ord_start_day = $data['ord_start_day'];
		$orderDetail->ord_end_day = $data['ord_start_day'];
		$orderDetail->ord_session = $data['ord_session'];
		$orderDetail->ord_select = $data['ord_select'];
		$orderDetail->ord_doctor_read = $data['ord_doctor_read'];
		$orderDetail->ord_film = $data['ord_film'];
		$orderDetail->ord_form = $data['ord_form'];
		$orderDetail->ord_print = $data['ord_print'];
		$orderDetail->ord_form_print = $data['ord_form_print'];
		$orderDetail->ord_print_result = $data['ord_print_result'];
		$orderDetail->ord_film_sheet = $data['ord_film_sheet'];
		$orderDetail->ord_note = $data['ord_note'];
		$orderDetail->ord_deadline = $this->deadlineFunction($data['ord_start_day'], $data['unit_id'], $data['order_quantity']);
		$orderDetail->ord_deliver_results = $data['ord_deliver_results'];
		$orderDetail->ord_cty_name = $data['ord_cty_name'];
		$orderDetail->ord_time = $data['ord_time'];
		$orderDetail->ord_email = $data['ord_email'];

		$get_file = $request->ord_list_file;
		if ($get_file) {
			$name = '';
			$path = '';
			foreach ($get_file as $key => $file) {
				$tmp_file = TempFile::where('filename', $file)->first();
				$name .= $tmp_file->filename . ',';
				$path .= $tmp_file->folder . ',';
				$tmp_file->delete();
			}
			$orderDetail->ord_list_file = $orderDetail->ord_list_file != '' ? $orderDetail->ord_list_file  . ',' . substr($name, 0, -1) : substr($name, 0, -1);
			$orderDetail->ord_list_file_path = $orderDetail->ord_list_file_path != '' ? $orderDetail->ord_list_file_path . ',' . substr($path, 0, -1) : substr($path, 0, -1);
		}
		if (in_array($request->ord_select, $ultraSound)) {
			$orderDetail->ord_type = 2;
		} else {
			$orderDetail->ord_type = 1;
		}
		$orderDetail->save();

		$history = new HistoryEdit();
		$history->order_id = $order_id;
		$history->user_name = Auth::user()->email;
		$history->history_action = 'Sửa đơn hàng';
		$history->save();

		// Nhóm đi chung: theo lựa chọn trên form; form cũ không có khung nhóm mà đổi ngày / đơn vị thì rời nhóm
		$groups = app(\App\Services\OrderGroups::class);
		$group = null;
		if ($request->filled('group_touched')) {
			$group = $groups->sync($order, (array) $request->input('group_with', []));
		} elseif ($oldStart !== (string) $orderDetail->ord_start_day || (int) $oldUnit !== (int) $order->unit_id) {
			$groups->leave($order);
		}

		$newSession = trim((string) $orderDetail->ord_session) ?: 'Cả ngày';
		$cancelled = null;
		// Đơn đã chụp xong (2/3/4) thì giữ lịch xe (dữ liệu chấm công thật), chỉ đơn chưa chụp mới phải xếp lại
		if (($oldStart !== (string) $orderDetail->ord_start_day || $oldSession !== $newSession)
			&& !\App\Services\Schedule\ScheduleCancel::keepsScheduleOnReschedule($oldStatus)) {
			$cancelled = app(\App\Services\Schedule\ScheduleCancel::class)->cancel($order->fresh(),
				'đổi ngày chụp ' . date('d/m', strtotime($oldStart)) . " {$oldSession} → " . date('d/m', strtotime($orderDetail->ord_start_day)) . " {$newSession}");
		}

		$repriced = $this->repriceGroup($request, $order);

		return Redirect::route('order.index')->with('success', 'Cập nhật thông tin đơn hàng thành công'
			. ($group ? " · nhóm đi chung {$group->code}" : '') . $repriced
			. ($cancelled ? '. Đơn đổi ngày / buổi chụp nên lịch xe cũ (' . \App\Services\Schedule\ScheduleBoard::carLabel($cancelled['car']) . ', TX ' . ($cancelled['driver'] ?: '—') . ') đã được hủy; đơn chuyển về Chưa lên lịch, cần xếp lại.' : ''));
	}

	/** Đơn vừa lưu từ form điền sẵn của nhật ký trao đổi khách (sales_log_booking_id) */
	private function afterSalesDraft(Request $request, Order $order, string $msg)
	{
		$bid = (int) $request->input('sales_log_booking_id');
		$booking = $bid ? \App\Models\SalesLogBooking::find($bid) : null;
		if (!$booking) {
			return null;
		}
		$booking->update(['status' => 'created', 'order_id' => $order->id, 'note' => null, 'resolved_by' => Auth::id(), 'resolved_at' => now()]);
		DB::table('history_edits')->where('order_id', $order->id)->where('history_action', 'Thêm đơn hàng')
			->update(['history_action' => 'Thêm đơn hàng (từ nhật ký trao đổi khách #' . $booking->sales_log_id . ')']);

		// Sales đã sửa những ô nào so với bản AI điền sẵn
		$ai = (array) session()->pull('sales_draft_ai.' . $bid, []);
		session()->forget('sales_draft.' . $bid);
		$labels = array_map(fn ($v) => $v[1], \App\Support\OrderFieldLimits::TEXT) + \App\Support\OrderFieldLimits::NUMBER + ['unit_id' => 'Đơn vị'];
		$money = ['order_cost', 'order_price', 'order_quantity'];
		$changed = [];
		foreach ($ai as $f => $v) {
			if (!isset($labels[$f]) || !$request->has($f)) {
				continue;
			}
			$new = $request->input($f);
			$a = in_array($f, $money, true) ? (int) preg_replace('/\D/', '', (string) $v) : trim((string) $v);
			$b = in_array($f, $money, true) ? (int) preg_replace('/\D/', '', (string) $new) : trim((string) $new);
			if ((string) $a !== (string) $b) {
				$changed[] = $labels[$f] . (preg_match('/phone|email/i', $f) ? '' : ': ' . mb_strimwidth((string) $a, 0, 40, '…') . ' → ' . mb_strimwidth((string) $b, 0, 40, '…'));
			}
		}
		app(\App\Services\Activity\ActivityRecorder::class)->note('AI điền sẵn từ nhật ký trao đổi khách #' . $booking->sales_log_id
			. ($changed ? '; Sales sửa: ' . implode(', ', array_slice($changed, 0, 8)) : '; Sales không sửa ô nào'));

		// Đợt kế tiếp trong hàng chờ
		$queue = array_values(array_diff(array_map('intval', (array) session('sales_draft_queue', [])), [$bid]));
		$queue = \App\Models\SalesLogBooking::whereIn('id', $queue ?: [0])->whereIn('status', ['pending', 'change'])->pluck('id')->all();
		session(['sales_draft_queue' => $queue]);
		if ($queue) {
			return redirect()->route('sales_logs.draft', $queue[0])->with('success', $msg . ' (#' . $order->id . '). Tiếp theo: đợt còn lại.');
		}
		session()->forget('sales_draft_queue');
		$day = optional(\App\Models\SalesLog::find($booking->sales_log_id))->happened_on;

		return redirect()->route('sales_logs.index', $day ? ['ngay' => $day->toDateString()] : [])->with('success', $msg . ' (#' . $order->id . ') từ nhật ký trao đổi khách.');
	}

	/**
	 * Nhật ký xóa đơn: lưu lại toàn bộ thông tin chính của đơn (đơn vị, công ty, ngày, số ca, tiền, lịch xe, nhóm, hóa đơn…)
	 * để còn tra lại sau khi đơn đã mất. SĐT / email không lưu.
	 */
	private function logOrderDeletion(int $orderId, string $reason = ''): void
	{
		$o = Order::getOneOrder($orderId);
		if (!$o) {
			return;
		}
		$unit = Unit::whereKey($o->unit_id)->value('unit_abbreviation');
		$car = \App\Models\CarKTV::where('order_id', $orderId)->where('car_active', 1)->first();
		$group = Order::whereKey($orderId)->value('order_group_id');
		$groupCode = $group ? \App\Models\OrderGroup::whereKey($group)->value('code') : null;
		$date = $o->ord_start_day ? date('d/m/Y', strtotime($o->ord_start_day)) : null;
		$info = array_filter([
			'Đơn vị' => $unit,
			'Tên Cty' => $o->ord_cty_name,
			'Ngày chụp' => $date,
			'Buổi' => $o->ord_session,
			'Giờ chụp' => $o->ord_time,
			'Dịch vụ' => $o->ord_select,
			'Số ca' => $o->order_quantity,
			'Trọn gói' => (int) $o->order_all_in_one ? 'Có' : null,
			'Đơn giá' => $o->order_cost ?: null,
			'Thành tiền' => $o->order_price,
			'Đơn phụ thu' => (int) $o->order_surcharge ? 'Có' : null,
			'Trạng thái' => \App\Services\Activity\TrackedModels::STATUS[(int) $o->status_id] ?? $o->status_id,
			'Người liên hệ' => $o->customer_name,
			'Địa chỉ chụp' => $o->customer_address,
			'Lịch xe' => $car ? \App\Services\Schedule\ScheduleBoard::carLabel($car->car_name) . ', TX ' . ($car->car_driver_name ?: '—')
				. ($car->car_ktv_name_1 ? ', KTV ' . collect([$car->car_ktv_name_1, $car->car_ktv_name_2])->filter()->join(', ') : '') : null,
			'Nhóm đi chung' => $groupCode,
			'Số HĐ' => trim((string) Accountant::where('order_id', $orderId)->value('accountant_number')) ?: null,
			'Đã thanh toán' => $o->accountant_amount_paid ?: null,
			'File danh sách' => $o->ord_list_file ?: null,
			'Ghi chú' => $o->ord_note ? mb_strimwidth(\App\Services\Sales\SalesLogReader::maskContacts(trim((string) $o->ord_note)), 0, 300, '…') : null,
		], fn ($v) => $v !== null && $v !== '');
		if ($reason !== '') {
			$info = ['Lý do xóa' => \App\Services\Sales\SalesLogReader::maskContacts($reason)] + $info;
		}
		$changes = array_map(fn ($v) => [$v, null], $info);
		\App\Models\ActivityLog::record('don_hang', 'xoa',
			'Xóa đơn #' . $orderId . ($unit ? ' (' . $unit . ')' : '') . ($o->ord_cty_name ? ' ' . mb_strimwidth((string) $o->ord_cty_name, 0, 60, '…') : '') . ($date ? ' · chụp ' . $date : '')
				. ($reason !== '' ? ' — lý do: ' . mb_strimwidth(\App\Services\Sales\SalesLogReader::maskContacts($reason), 0, 120, '…') : ''),
			null, $changes);
	}

	/**
	 * Lưu lỗi (dữ liệu không hợp lệ) quay lại form: các ô hiện đúng dữ liệu vừa nhập, không nhảy về số cũ trong database.
	 * Chỉ các ô của form; ô bị khóa (disabled) không gửi lên nên vẫn giữ số đang lưu. Gọi SAU khi đã tính lịch / khóa / cảnh báo theo database.
	 */
	private function keepOldInput($order): void
	{
		$old = session()->getOldInput();
		if (!$old) {
			return;
		}
		$fields = array_merge(array_keys(\App\Support\OrderFieldLimits::TEXT), array_keys(\App\Support\OrderFieldLimits::NUMBER),
			['unit_id', 'overnight', 'order_surcharge', 'order_all_in_one']);
		foreach ($fields as $f) {
			if (!array_key_exists($f, $old) || !is_scalar($old[$f]) && $old[$f] !== null) {
				continue;
			}
			$v = $old[$f];
			// Tiền / số ca: form hiện bằng number_format nên đưa về số
			if (in_array($f, ['order_cost', 'order_price', 'order_quantity'], true)) {
				$v = (int) preg_replace('/\D/', '', (string) $v);
			}
			$order->{$f} = $v;
		}
	}

	/** Form gửi reprice_group = các đơn chung nhóm Sales đồng ý sửa giá theo hợp đồng; trả về đoạn thông báo */
	private function repriceGroup(Request $request, Order $order): string
	{
		$ids = array_filter(array_map('intval', explode(',', (string) $request->input('reprice_group', ''))));
		if (!$ids) {
			return '';
		}
		$done = app(\App\Services\Accounting\ContractPricing::class)->applyGroupRepricing($order, $ids, Auth::user()->email);

		return $done ? '. Đã sửa giá theo hợp đồng cho ' . count($done) . ' đơn chung nhóm: ' . implode('; ', $done) : '';
	}

	/** Người liên hệ (họ tên + SĐT) từng dùng ở các đơn cũ của một đơn vị, mới nhất trước (ô chọn trên form lên đơn) */
	/**
	 * Form đơn nhập tay (Thêm / Sao chép / Sửa): so các ô đang điền với các đơn cũ cùng đơn vị + công ty + loại dịch vụ,
	 * kiểm tra tên công ty (khác cách viết, công ty mới với đơn vị, từng đi với đơn vị khác). Chỉ gợi ý.
	 */
	public function compare(Request $request, \App\Services\Sales\OrderDraftBuilder $builder)
	{
		$unitId = (int) $request->query('unit_id') ?: null;
		$company = trim((string) $request->query('ord_cty_name'));
		$exclude = (int) $request->query('exclude') ?: null;
		$input = (array) $request->query('v', []);
		$history = $builder->history($unitId, $company, 6, $input['ord_select'] ?? null, $exclude);
		$cmp = $builder->compare($input, $history, [], [], false);
		$cc = $company !== '' ? $builder->companyCheckFor($company, $unitId, false, $exclude) : ['warnings' => [], 'suggest' => [], 'yellow_company' => null, 'yellow_unit' => null];

		return response()->json(['compare' => $cmp, 'company' => $cc]);
	}

	public function customerSuggestions(Request $request)
	{
		$unitId = (int) $request->validate(['unit_id' => ['required', 'integer']])['unit_id'];

		return response()->json(DB::table('orders')
			->join('customers', 'customers.id', '=', 'orders.customer_id')
			->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
			->where('orders.unit_id', $unitId)
			->whereRaw("TRIM(COALESCE(customers.customer_name, '')) <> ''")
			->groupBy('customers.customer_name', 'customers.customer_phone')
			->selectRaw('TRIM(customers.customer_name) as name, TRIM(customers.customer_phone) as phone, MAX(order_details.ord_start_day) as last_day, COUNT(*) as orders')
			->orderByDesc('last_day')
			->limit(30)
			->get()
			->map(fn ($c) => ['name' => $c->name, 'phone' => $c->phone, 'last_day' => $c->last_day, 'orders' => (int) $c->orders])
			->unique(fn ($c) => mb_strtolower($c['name']) . '|' . preg_replace('/\D/', '', (string) $c['phone']))
			->values());
	}

	/** Các đơn cùng đơn vị, cùng ngày (khung "Đi chung với đơn khác" trên form lên đơn) */
	public function groupCandidates(Request $request)
	{
		$data = $request->validate([
			'unit_id' => ['required', 'integer'],
			'date' => ['required', 'date_format:Y-m-d'],
			'exclude' => ['nullable', 'integer'],
		]);

		return response()->json(app(\App\Services\OrderGroups::class)
			->candidates((int) $data['unit_id'], $data['date'], $data['exclude'] ?? null)
			->map(fn ($o) => [
				'id' => $o->id,
				'company' => $o->ord_cty_name,
				'session' => $o->ord_session ?: 'Cả ngày',
				'service' => $o->ord_select,
				'quantity' => (int) $o->order_quantity,
				'surcharge' => (int) $o->order_surcharge === 1,
				'group_id' => $o->order_group_id,
				'group_code' => $o->group_code,
				'car' => $o->car_name ? \App\Services\Schedule\ScheduleBoard::carLabel($o->car_name) . ($o->car_driver_name ? ' · TX ' . $o->car_driver_name : '') : null,
			])->values());
	}

	public function copy($order_id)
	{
		$order = Order::getOneOrder($order_id);
		$files = array_combine(explode(',', $order->ord_list_file), explode(',', $order->ord_list_file_path));
		$getAllUnit = Unit::orderBy('unit_code', 'ASC')->get();
		$this->keepOldInput($order);
		return view('pages.admin.order.copy', compact('order', 'getAllUnit', 'files'));
	}
	public function storeCopy(OrderRequestForm $request)
	{
		DB::beginTransaction();
		try {
			$data = $request->all();
			// Số ca có thể gõ kèm dấu chấm (1.200): chỉ lấy chữ số
			$data['order_quantity'] = preg_replace('/\D/', '', (string) ($data['order_quantity'] ?? ''));
			$ultraSound = ['Siêu âm Bụng, Giáp, Vú, Tử Cung, Buồng trứng', 'Siêu âm Tim', 'Siêu âm ĐMC, Mạch Máu Chi Dưới'];
			$customer = new Customer();
			$customer->customer_name = $data['customer_name'];
			$customer->customer_phone = $data['customer_phone'];
			$customer->customer_address = $data['customer_address'];
			$customer->customer_location = $data['customer_location'];
			$customer->save();

			$orderDetail = new OrderDetail();
			$orderDetail->ord_start_day = $data['ord_start_day'];
			$orderDetail->ord_end_day = $data['ord_start_day'];
			$orderDetail->ord_session = $data['ord_session'];
			$orderDetail->ord_select = $data['ord_select'];
			$orderDetail->ord_doctor_read = $data['ord_doctor_read'];
			$orderDetail->ord_film = $data['ord_film'];
			$orderDetail->ord_form = $data['ord_form'];
			$orderDetail->ord_print = $data['ord_print'];
			$orderDetail->ord_form_print = $data['ord_form_print'];
			$orderDetail->ord_print_result = $data['ord_print_result'];
			$orderDetail->ord_film_sheet = $data['ord_film_sheet'];
			$orderDetail->ord_note = $data['ord_note'];
			$orderDetail->ord_deadline = $this->deadlineFunction($data['ord_start_day'], $data['unit_id'], $data['order_quantity']);
			$orderDetail->ord_deliver_results = $data['ord_deliver_results'];
			$orderDetail->ord_cty_name = $data['ord_cty_name'];
			$orderDetail->ord_time = $data['ord_time'];
			$orderDetail->ord_email = $data['ord_email'];
			$get_file = $request->ord_list_file;
			if ($get_file) {
				$name = '';
				$path = '';
				foreach ($get_file as $key => $file) {
					$tmp_file = TempFile::where('filename', $file)->first();
					$name .= $tmp_file->filename . ',';
					$path .= $tmp_file->folder . ',';
					$tmp_file->delete();
				}
				$orderDetail->ord_list_file = substr($name, 0, -1);
				$orderDetail->ord_list_file_path = substr($path, 0, -1);
			} else {
				$orderDetail->ord_list_file = '';
				$orderDetail->ord_list_file_path = '';
			}

			if (in_array($request->ord_select, $ultraSound)) {
				$orderDetail->ord_type = 2;
			} else {
				$orderDetail->ord_type = 1;
			}
			$orderDetail->save();

			$order = new Order();
			$order->customer_id = $customer->id;
			$order->order_detail_id = $orderDetail->id;
			$order->unit_id = $data['unit_id'];
			$order->status_id = 5;
			$order->order_quantity = $data['order_quantity'];
			$order->order_price = formatPrice($data['order_price']);
			$order->order_cost = $data['order_all_in_one'] == 0 ? formatPrice($data['order_cost']) : 0;
			$order->order_all_in_one = $data['order_all_in_one'];
			$order->order_percent_discount = $data['order_percent_discount'];
			$order->order_vat = $data['order_vat'];
			$order->order_discount = 0;
			$order->order_profit = 0;
			$order->schedule_status = 0;
			$order->accountant_updated = 0;
			$order->order_warning = $data['order_warning'];
			$order->order_surcharge = $data['order_surcharge'];
			$order->overnight = $data['overnight'];
			$order->complete = $data['complete'] ?? ($order->complete ?? 0); // nút Cập nhật / Chưa hoàn thành; thiếu thì giữ giá trị cũ
			$order->save();

			$monthFormat = explode("-", $data['ord_start_day']);
			$accountant = new Accountant();
			$accountant->order_id = $order->id;
			$accountant->accountant_owe = formatPrice($data['order_price']);
			$accountant->accountant_distance = $data['accountant_distance'];
			$accountant->accountant_amount_paid = 0;
			if ($monthFormat[1] == 10) {
				$accountant->accountant_month = $monthFormat[1];
			} else {
				$month = explode("0", $monthFormat[1]);
				if (count($month) > 1) {
					$accountant->accountant_month = $month[1];
				} else {
					$accountant->accountant_month = $month[0];
				}
			}
			$accountant->save();

			// Đơn mới: tính Chiết khấu, Lợi nhuận, Còn nợ ngay (cùng công thức trang Công nợ)
			OrderMoney::sync($order, $accountant, OrderMoney::MONEY_FIELDS);

			$history = new HistoryEdit();
			$history->order_id = $order->id;
			$history->user_name = Auth::user()->email;
			$copyFrom = (int) $request->input('copy_from');
			$history->history_action = $copyFrom ? 'Thêm đơn hàng (sao chép từ đơn #' . $copyFrom . ')' : 'Thêm đơn hàng';
			if ($copyFrom) {
				app(\App\Services\Activity\ActivityRecorder::class)->note('sao chép từ đơn #' . $copyFrom);
			}
			$history->save();
			// Nhóm đi chung: Sale tích các đơn cùng đơn vị, cùng ngày ở form
			$group = $request->filled('group_touched') ? app(\App\Services\OrderGroups::class)->sync($order, (array) $request->input('group_with', [])) : null;
			// Sales đồng ý sửa giá các đơn chung nhóm theo hợp đồng (bậc giá theo tổng số ca của nhóm)
			$repriced = $this->repriceGroup($request, $order);
			DB::commit();
			$msg = 'Thêm đơn hàng thành công' . ($group ? " · nhóm đi chung {$group->code}" : '') . $repriced;
			// Lên đơn từ nhật ký trao đổi khách: nối đợt với đơn, ghi Sales đã sửa gì so với AI, mở đợt kế tiếp
			if ($next = $this->afterSalesDraft($request, $order, $msg)) {
				return $next;
			}
			return Redirect::route('order.index')->with('success', $msg);
		} catch (\Exception $e) {
			DB::rollback();
			return Redirect()->back()->withInput()->with('error', 'Thêm đơn hàng thất bại');
		}
	}

	public function destroy(Request $request, $order_id)
	{
		$order = Order::findOrFail($order_id);
		if ($order->isClosed()) {
			return Redirect::route('order.index')->with('error', Order::closedMessage($order_id));
		}
		// Bắt buộc ghi lý do xóa (lưu vào nhật ký hoạt động)
		$reason = trim((string) $request->input('reason'));
		if (mb_strlen($reason) < 5) {
			return Redirect()->back()->with('error', 'Xóa đơn #' . $order_id . ' cần ghi lý do (ít nhất 5 ký tự). Đơn chưa bị xóa.');
		}
		$this->logOrderDeletion((int) $order_id, mb_substr($reason, 0, 500));
		app(\App\Services\OrderGroups::class)->leave($order);
		$order->delete();
		$customer = Customer::findOrFail($order->customer_id);
		$customer->delete();
		$orderDetail = OrderDetail::findOrFail($order->order_detail_id);
		if ($orderDetail->ord_list_file != '') {
			$files = explode(',', $orderDetail->ord_list_file);
			foreach ($files as $file) {
				deleteImageFileDrive($file);
			}
		}
		$orderDetail->delete();
		// Đơn lên từ nhật ký trao đổi khách: ghi hủy vào nhật ký (Sales tích) hoặc để đợt đó quay về "chưa lên đơn" và nhắc
		$booking = \App\Services\Sales\SalesBookingGaps::orderDeleted((int) $order_id, $reason, $request->boolean('update_log'));
		if ($booking) {
			app(\App\Services\Activity\ActivityRecorder::class)->note($request->boolean('update_log')
				? 'đã ghi hủy vào nhật ký trao đổi khách #' . $booking->sales_log_id : 'nhật ký trao đổi khách #' . $booking->sales_log_id . ' chưa cập nhật (sẽ nhắc)');
		}

		return Redirect()->back()->with('success', 'Xóa đơn hàng thành công' . ($booking ? ($request->boolean('update_log') ? ' · đã cập nhật nhật ký trao đổi khách' : ' · đợt này trong nhật ký trao đổi khách sẽ được nhắc lên lại') : ''));
	}

	public function exportExcel(Request $request)
	{
		$filters = $request->all();
		// $year=$request->year;
		// $month=$request->month;
		//$user = Customer::findOrFail($customer_id);
		// return Excel::download(new ExcelExport($customer_id), $user->customer_name.'.xlsx');

		// return Excel::download(new ExcelExport($date), $date.'.xlsx');
		// Bộ phận Kết quả (không có quyền công nợ Kế toán / Sales): chỉ xuất cột không có tiền, bộ lọc chỉ theo các cột đó
		$user = $request->user();
		$resultOnly = !\App\Http\Middleware\PageAccess::allows($user, ['debt_accountant', 'debt_sales']);
		if ($resultOnly) {
			$filters = AccountantController::resultParams($filters) + ['only_scheduled' => 1];

			return Excel::download(new ExcelExport($filters, true), 'Cong-no-ket-qua.xlsx');
		}

		// Nhân viên Sales: không có cột / bộ lọc ngày trả bác sĩ
		$doctorPay = AccountantController::seesDoctorPay($user);
		if (!$doctorPay) {
			unset($filters['accountant_doctor_date_payment']);
		}

		return Excel::download(new ExcelExport($filters, false, $doctorPay), 'Accountant.xlsx');
	}

	public function exportMisa(Request $request)
	{
		// File MISA có tiền / hóa đơn: bộ phận Kết quả không được xuất
		abort_unless(\App\Http\Middleware\PageAccess::allows($request->user(), ['debt_accountant', 'debt_sales']), 403, 'Tài khoản của bạn không có quyền xuất file MISA.');
		$filters = $request->all();

		return Excel::download(new MisaExport($filters), 'Misa.xlsx');
	}


	function weekendPlusDayFunction($dateString, $numberOfDaysAdded)
	{
		$startDay = Carbon::parse($dateString);
		$numberOfWeekends = 0;
		for ($i = 1; $i <= $numberOfDaysAdded; $i++) {
			$ngayKiemTra = $startDay->copy()->addDays($i);
			if ($ngayKiemTra->isWeekend()) {
				$numberOfWeekends++;
			}
		}
		$totalNumberOfDaysAdded = $numberOfDaysAdded + $numberOfWeekends;

		return $startDay->addDays($totalNumberOfDaysAdded)->toDateString();
	}

	public function deadlineFunction($ord_start_day, $unit, $order_quantity)
	{
		$ordStartDay = Carbon::parse($ord_start_day);
		if ($unit == 28 || $unit == 3 || $unit == 87) {
			return $this->weekendPlusDayFunction($ord_start_day, 7);
		}

		if ($ordStartDay->month == '04') {
			$firstDayofThisMonth = $ordStartDay->year . '-04-01';
			$lastDayofThisMonth = $ordStartDay->year . '-04-30';
		} elseif ($ordStartDay->month == '06') {
			$firstDayofThisMonth = $ordStartDay->year . '-06-01';
			$lastDayofThisMonth = $ordStartDay->year . '-06-30';
		} elseif ($ordStartDay->month == '09') {
			$firstDayofThisMonth = $ordStartDay->year . '-09-01';
			$lastDayofThisMonth = $ordStartDay->year . '-00-30';
		} elseif ($ordStartDay->month == '11') {
			$firstDayofThisMonth = $ordStartDay->year . '-11-01';
			$lastDayofThisMonth = $ordStartDay->year . '-11-30';
		} else {
			$firstDayofThisMonth = Carbon::createFromFormat('M Y', $ordStartDay->format('F') . ' ' . $ordStartDay->year)->firstOfMonth()->toDateString();
			$lastDayofThisMonth = Carbon::createFromFormat('M Y', $ordStartDay->format('F') . ' ' . $ordStartDay->year)->endOfMonth()->toDateString();
		}
		$countOrders = Order::getScheduleTechnologist($firstDayofThisMonth, $lastDayofThisMonth)->count();

		if ($order_quantity >= 150 && $countOrders > 40) {
			$deadline = $this->weekendPlusDayFunction($ord_start_day, 7);
		} else {
			$deadline = $this->weekendPlusDayFunction($ord_start_day, 5);
		}
		return $deadline;
	}
}
