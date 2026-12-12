@php
    $dept = fn ($k) => config("claude.departments.$k.title") ?? $k;
@endphp
<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Trợ lý học việc</title></head>
<body style="margin:0;padding:20px;background:#f4f2eb;font-family:'Segoe UI',Arial,sans-serif;color:#1f1e1d;">
<div style="max-width:680px;margin:0 auto;background:#fff;border-radius:12px;overflow:hidden;border:1px solid #e2ded3;">
    @include('emails.finance._layout_head', ['heading' => 'Trợ lý học việc', 'sub' => $gaps->count() . ' tình huống trợ lý AI chưa làm được, chờ dạy thêm'])
    <div style="padding:22px 24px;font-size:14.5px;line-height:1.6;">
        <p style="margin:0 0 12px;">Các lần nhân viên nhờ mà trợ lý chưa đáp ứng. AI đã viết sẵn bài học cho từng lần — mở trang <b>Trợ lý học việc</b>, xem rồi bấm <b>Đồng ý</b> (hoặc sửa lại) là trợ lý dùng ngay ở cuộc trò chuyện mới.</p>
        @foreach ($gaps as $g)
            <div style="margin-top:10px;padding:10px 12px;border:1px solid #e2ded3;border-radius:10px;">
                <div style="font-size:12.5px;color:#73716c;">{{ optional($g->asked_at)->format('d/m H:i') }} · {{ $dept($g->department) }} · {{ optional($g->user)->display_name }} ·
                    <b style="color:#b42318;">{{ \App\Models\AssistantGap::KINDS[$g->kind] ?? $g->kind }}</b></div>
                <div style="margin-top:4px;"><b>Hỏi:</b> {{ \Illuminate\Support\Str::limit($g->question, 220) }}</div>
                @if ($g->summary)<div style="margin-top:4px;color:#4a4843;">{{ $g->summary }}</div>@endif
                @if ($g->proposed_lesson)<div style="margin-top:6px;padding:8px 10px;border-radius:8px;background:#fdf8f4;font-size:13.5px;"><b style="color:#c96442;">AI đề xuất dạy:</b> Khi {{ $g->proposed_situation }}: {{ $g->proposed_lesson }}</div>
                @elseif ($g->proposal === 'cong_cu')<div style="margin-top:4px;color:#b54708;font-size:13.5px;">Cần làm thêm công cụ: {{ $g->suggestion }}</div>@endif
            </div>
        @endforeach
        <p style="margin:18px 0 0;"><a href="{{ $url }}" style="display:inline-block;padding:9px 16px;border-radius:10px;background:#c96442;color:#fff;text-decoration:none;font-weight:600;">Mở Trợ lý học việc</a></p>
    </div>
</div>
</body>
</html>
