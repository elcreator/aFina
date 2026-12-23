{{-- Hidden fields of a decision about a correction ($r): which one, and what the person saw of it. --}}
@include('aFina::manager.partials.form')
<input type="hidden" name="correction" value="{{ $r['id'] }}">
<input type="hidden" name="seen" value="{{ $options['seen'] }}">
@if($with !== null)<input type="hidden" name="with" value="{{ $with }}">@endif
