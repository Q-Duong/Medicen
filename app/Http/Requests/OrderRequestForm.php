<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class OrderRequestForm extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->isMethod('post')) {
            return \App\Support\OrderFieldLimits::merge([
                'customer_name' => 'required',
                'customer_phone' => 'required',
                'customer_address' => 'required',
                'ord_cty_name' => 'required',
                'ord_start_day' => 'required',
                'ord_time' => 'required',
                // 'ord_deadline' => 'required',
                'ord_deliver_results' => 'required',
                'order_quantity' => 'required',
                'order_price' => 'required',
            ]);
        } elseif ($this->isMethod('put') || $this->isMethod('patch')) {
            return \App\Support\OrderFieldLimits::merge([
                'customer_name' => 'required',
                // SĐT Việt Nam: 0 + 9 số, hoặc +84 + 9 số
                'customer_phone' => ['required', 'regex:/^(0\d{9}|\+84\d{9})$/'],
                'customer_address' => 'required',
                'ord_cty_name' => 'required',
                'ord_start_day' => 'required',
                'ord_time' => 'required',
                // 'ord_deadline' => 'required',
                'ord_deliver_results' => 'required',
                'order_quantity' => 'required',
                'order_price' => 'required',
            ]);
        }
        return [];
    }

    /** Tên file danh sách nối vào một cột 255 ký tự (sửa đơn: tính cả file đã có) */
    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $old = ['', ''];
            if ($this->isMethod('patch') || $this->isMethod('put')) {
                $d = \Illuminate\Support\Facades\DB::table('orders')->join('order_details', 'order_details.id', '=', 'orders.order_detail_id')
                    ->where('orders.id', (int) $this->route('id'))->first(['ord_list_file', 'ord_list_file_path']);
                $old = [(string) ($d->ord_list_file ?? ''), (string) ($d->ord_list_file_path ?? '')];
            }
            if ($msg = \App\Support\OrderFieldLimits::listFileError((array) $this->input('ord_list_file', []), ...$old)) {
                $v->errors()->add('ord_list_file', $msg);
            }
        });
    }

    public function messages(): array
    {
        return \App\Support\OrderFieldLimits::messages() + [
            'customer_name.required' => 'Vui lòng điền họ và tên',
            'customer_phone.required' => 'Vui lòng điền số điện thoại',
            'customer_phone.regex' => 'Vui lòng kiểm tra lại số điện thoại',
            'customer_phone.numeric' => 'Vui lòng kiểm tra lại số điện thoại',
            'customer_address.required' => 'Vui lòng điền địa chỉ',
            'ord_cty_name.required' => 'Vui lòng điền tên công ty',
            'ord_start_day.required' => 'Vui lòng điền ngày chụp',
            'ord_deadline.required' => 'Vui lòng điền ngày trả kết quả',
            'ord_deliver_results.required' => 'Vui lòng điền thông tin nhận kết quả',
            'ord_time.required' => 'Vui lòng điền giờ khám',
            'order_quantity.required' => 'Vui lòng điền số lượng chụp',
            'order_price.required' => 'Vui lòng điền tổng tiền',
        ];
    }
}
