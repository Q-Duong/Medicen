@if ($p->is_abnormal)
    <div class="rk-res rk-res--bad">
        @if (trim((string) $p->findings) !== '')<div>{!! nl2br(e(trim($p->findings))) !!}</div>@endif
        @if (trim((string) $p->conclusion) !== '')<div>{!! nl2br(e(trim($p->conclusion))) !!}</div>@endif
        @if (trim((string) $p->recommendation) !== '')<div class="rk-dn">ĐN: {{ trim($p->recommendation) }}</div>@endif
    </div>
@else
    <span class="rk-res rk-res--ok">{{ trim((string) $p->conclusion) !== '' ? \Illuminate\Support\Str::limit(trim($p->conclusion), 80) : 'Bình thường' }}</span>
@endif
