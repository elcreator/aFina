{{-- Hidden fields of every change: the session's CSRF token and the tab filters to come back to. --}}
<input type="hidden" name="_token" value="{{ $ui->csrf }}">
<input type="hidden" name="return" value="{{ $ui->back() }}">
