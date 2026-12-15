<?php

namespace App\Http\Controllers;

use App\Services\Assistant\NudgeDetector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/** Gợi ý "nhờ trợ lý làm giúp" khi thấy người dùng lặp đi lặp lại một việc (trang gọi mỗi phút) */
class AssistantNudgeController extends Controller
{
    public function check(NudgeDetector $detector): JsonResponse
    {
        return response()->json(['nudge' => $detector->check(Auth::user())]);
    }

    /** Người dùng bấm: nho (mở trợ lý) | de_sau | tat (không nhắc việc này nữa) */
    public function act(Request $request, int $nudge): JsonResponse
    {
        $act = $request->validate(['act' => 'required|in:nho,de_sau,tat'])['act'];
        DB::table('assistant_nudges')->where('id', $nudge)->where('user_id', Auth::id())->update(match ($act) {
            'nho' => ['clicked_at' => now(), 'updated_at' => now()],
            'de_sau' => ['dismissed_at' => now(), 'updated_at' => now()],
            'tat' => ['dismissed_at' => now(), 'muted' => true, 'updated_at' => now()],
        });

        return response()->json(['ok' => true]);
    }
}
