@if (session('status'))
    <div class="rk-note rk-note--ok"><i class="fas fa-check-circle"></i> {{ session('status') }}</div>
@endif
@if ($errors->any())
    <div class="sf-alert"><i class="fas fa-exclamation-circle"></i> {{ $errors->first() }}</div>
@endif
