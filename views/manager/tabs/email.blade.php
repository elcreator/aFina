{{-- Which e-mails buyers get, who sends them and aFina's texts. View data: $ui, $data (BuyerMailAdmin::tab), $old, $canManage. --}}
@if(empty($data['installed']))
    @if(!$failure)<p class="af-alert af-warn">{{ $ui->t('ui_mail_not_installed') }}</p>@endif
@else
@php
    $t = $data['template'];
    $purposeName = fn (string $p) => $ui->t('ui_mail_purpose_' . $p);
    $envName = fn (string $e) => $ui->t($e === 'live' ? 'ui_mail_live' : 'ui_mail_test_env');
    $typed = ($old['form'] ?? '') === 'buyer_mail_template' && ($old['purpose'] ?? '') === $t['purpose'] && ($old['language'] ?? '') === $t['language'];
    $subject = $typed ? ($old['subject'] ?? $t['subject']) : $t['subject'];
    $body = $typed ? ($old['body'] ?? $t['body']) : $t['body'];
    // A viewer gets the fields without a form, so that nothing can be submitted.
    $wrap = $canManage ? 'form' : 'div';
    $post = $canManage ? $ui->action('settings/preview') : '';
@endphp
<p class="af-note">{{ $ui->t('ui_mail_intro') }}</p>

@if($data['sender_missing'])
    <p class="af-alert af-warn" role="alert">{{ $ui->t('ui_mail_sender_missing') }}</p>
@endif
@foreach($data['unable'] as $u)
    <p class="af-alert af-warn" role="alert">{{ $ui->t('ui_mail_unable', ['purpose' => $purposeName($u['purpose']), 'environment' => $envName($u['environment'])]) }}</p>
@endforeach

@foreach($data['environments'] as $environment)
    @php($refused = ($old['form'] ?? '') === 'buyer_mail' && ($old['environment'] ?? '') === $environment)
    <h2>{{ $envName($environment) }}</h2>
    <{{ $wrap }} class="af-form" method="post" action="{{ $post }}">
        <input type="hidden" name="_token" value="{{ $canManage ? $ui->csrf : '' }}">
        <input type="hidden" name="return" value="{{ $ui->back() }}">
        <input type="hidden" name="form" value="buyer_mail">
        <input type="hidden" name="environment" value="{{ $environment }}">
        <div class="af-wrap"><table class="af-table">
            <thead><tr><th>{{ $ui->t('ui_mail_purpose') }}</th><th>{{ $ui->t('ui_mail_send') }}</th><th>{{ $ui->t('ui_mail_sender') }}</th></tr></thead>
            <tbody>
            @foreach($data['purposes'][$environment] as $purpose => $set)
                @php($on = $refused ? ($old['on_' . $purpose] ?? '') === '1' : $set['on'])
                @php($sender = $refused ? ($old['sender_' . $purpose] ?? '') : (string) $set['sender'])
                <tr>
                    <td>{{ $purposeName($purpose) }}</td>
                    <td><input type="checkbox" name="on_{{ $purpose }}" value="1" aria-label="{{ $purposeName($purpose) }}: {{ $ui->t('ui_mail_send') }}" @checked($on) @disabled(!$canManage)></td>
                    <td><select name="sender_{{ $purpose }}" aria-label="{{ $purposeName($purpose) }}: {{ $ui->t('ui_mail_sender') }}" @disabled(!$canManage)>
                        @foreach(['', 'afina', 'service'] as $option)
                            <option value="{{ $option }}" @selected($sender === $option)>{{ $ui->t('ui_mail_sender_' . ($option === '' ? 'none' : $option)) }}</option>
                        @endforeach
                    </select></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
        @if($canManage)<button type="submit" class="af-btn is-plain">{{ $ui->t('ui_mail_review') }}</button>@endif
    </{{ $wrap }}>
@endforeach

<h2>{{ $ui->t('ui_mail_services') }}</h2>
@if($data['services'] === [])
    <p class="af-muted">{{ $ui->t('ui_mail_no_services') }}</p>
@else
    <div class="af-wrap"><table class="af-table">
        <thead><tr><th>{{ $ui->t('ui_mail_service') }}</th><th>{{ $ui->t('ui_mail_can_send') }}</th></tr></thead>
        <tbody>
        @foreach($data['services'] as $service)
            <tr>
                <td><code>{{ $service['provider'] }}</code> {{ $service['account'] }} <span class="af-small af-muted">{{ $envName($service['environment']) }}</span></td>
                <td>
                    @if($service['kind'] === 'sender')
                        @foreach($service['problems'] as $purpose => $problem)
                            <div>{{ $purposeName($purpose) }}:
                                @if($problem === null)<span class="af-badge is-ok">{{ $ui->t('ui_mail_can_send') }}</span>
                                @else<span class="af-badge is-warn">{{ $problem === 'UNKNOWN' ? $ui->t('ui_mail_unknown') : $ui->t('ui_mail_cannot', ['code' => $problem]) }}</span>@endif
                            </div>
                        @endforeach
                    @else
                        <p class="af-alert af-warn af-small">{{ $ui->t('ui_mail_' . $service['kind']) }}</p>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table></div>
@endif
<p class="af-note">{{ $ui->t('ui_mail_account_note') }}</p>

@include('aFina::manager.partials.buyer-mail-log', ['log' => $data['log'] ?? null])
@include('aFina::manager.partials.package-mail-log', ['mails' => $data['package_mails'] ?? null])

<h2 id="af-mail-texts">{{ $ui->t('ui_mail_texts') }}</h2>
<p class="af-note">{{ $ui->t('ui_mail_texts_note') }}</p>
<form class="af-filters" method="get" action="{{ $ui->moduleUrl }}#af-mail-texts">
    <input type="hidden" name="tab" value="email">
    <label>{{ $ui->t('ui_mail_purpose') }}
        <select name="purpose">
            @foreach(array_keys($data['purposes']['live']) as $purpose)
                <option value="{{ $purpose }}" @selected($purpose === $t['purpose'])>{{ $purposeName($purpose) }}</option>
            @endforeach
        </select>
    </label>
    <label>{{ $ui->t('ui_mail_language') }}
        <input type="text" name="language" list="af-mail-languages" value="{{ $t['language'] }}" maxlength="12" size="8" title="{{ $ui->t('ui_mail_other_language') }}">
        <datalist id="af-mail-languages">@foreach($t['languages'] as $code)<option value="{{ $code }}"></option>@endforeach</datalist>
    </label>
    <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_mail_open') }}</button>
</form>
<p class="af-small af-muted">
    @if($t['stored']){{ $ui->t('ui_mail_own') }}
    @elseif($t['from'] === $t['language']){{ $ui->t('ui_mail_shipped') }}
    @elseif($t['from'] !== null){{ $ui->t('ui_mail_fallback', ['language' => $t['from']]) }}
    @else{{ $ui->t('ui_mail_none') }}@endif
</p>
<{{ $wrap }} class="af-form" method="post" action="{{ $post }}">
    <input type="hidden" name="_token" value="{{ $canManage ? $ui->csrf : '' }}">
    <input type="hidden" name="return" value="{{ http_build_query(['purpose' => $t['purpose'], 'language' => $t['language']]) }}">
    <input type="hidden" name="form" value="buyer_mail_template">
    <input type="hidden" name="purpose" value="{{ $t['purpose'] }}">
    <input type="hidden" name="language" value="{{ $t['language'] }}">
    <label style="flex:1 1 100%">{{ $ui->t('ui_mail_subject') }}<input type="text" id="af-mail-subject" name="subject" maxlength="{{ $t['max_subject'] }}" value="{{ $subject }}" @readonly(!$canManage)></label>
    <label style="flex:1 1 100%;min-width:0">{{ $ui->t('ui_mail_body', ['max' => $t['max_body']]) }}<textarea id="af-mail-body" name="body" rows="14" @readonly(!$canManage)>{{ $body }}</textarea></label>
    @if($canManage)
        <div class="af-small">{{ $ui->t('ui_mail_placeholders') }}:
            @foreach($t['placeholders'] as $p)<button type="button" class="af-btn is-plain" data-insert="{{ $p }}"><code>{{ $p }}</code></button> @endforeach
        </div>
        <div class="af-small">{{ $ui->t('ui_mail_conditions') }}:
            @foreach($t['conditions'] as $p)<button type="button" class="af-btn is-plain" data-insert="{{ $p }}"><code>{{ $p }}</code></button> @endforeach
        </div>
        <button type="submit" class="af-btn">{{ $ui->t('ui_mail_save') }}</button>
        <button type="submit" class="af-btn is-plain" formaction="{{ $ui->action('email/preview') }}">{{ $ui->t('ui_mail_preview') }}</button>
    @endif
</{{ $wrap }}>
@if($canManage && $t['stored'])
    <form class="af-form" method="post" action="{{ $ui->action('settings/preview') }}">
        <input type="hidden" name="_token" value="{{ $ui->csrf }}">
        <input type="hidden" name="return" value="{{ http_build_query(['purpose' => $t['purpose'], 'language' => $t['language']]) }}">
        <input type="hidden" name="form" value="buyer_mail_template">
        <input type="hidden" name="purpose" value="{{ $t['purpose'] }}">
        <input type="hidden" name="language" value="{{ $t['language'] }}">
        <input type="hidden" name="remove" value="1">
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_mail_reset') }}</button>
    </form>
@endif

<h3>{{ $ui->t('ui_mail_preview_title') }}</h3>
@if($t['draft'])<p class="af-small af-muted">{{ $ui->t('ui_mail_preview_draft') }}</p>@endif
@if($t['problem'] !== null)<p class="af-alert af-error" role="alert">{{ $t['problem'] }}</p>@endif
@if($t['preview'] !== null)
    <p><strong>{{ $t['preview']['subject'] }}</strong></p>
    {{-- Sandboxed: the text is HTML that someone typed. --}}
    <iframe sandbox title="{{ $ui->t('ui_mail_preview_title') }}" style="width:100%;min-height:18rem;border:1px solid #ccc;background:#fff" srcdoc="{{ $t['preview']['body'] }}"></iframe>
@endif

@if($canManage)
    <form class="af-form" method="post" action="{{ $ui->action('email/test') }}">
        <input type="hidden" name="_token" value="{{ $ui->csrf }}">
        <input type="hidden" name="return" value="{{ http_build_query(['purpose' => $t['purpose'], 'language' => $t['language']]) }}">
        <input type="hidden" name="purpose" value="{{ $t['purpose'] }}">
        <input type="hidden" name="language" value="{{ $t['language'] }}">
        <p class="af-small af-muted">{{ $ui->t('ui_mail_test_note') }}</p>
        <button type="submit" class="af-btn is-plain">{{ $ui->t('ui_mail_send_test') }}</button>
    </form>
    {!! $t['editor'] !!}
    <script>
    (function () {
        var last = document.getElementById('af-mail-body'), subject = document.getElementById('af-mail-subject');
        var body = last;
        [body, subject].forEach(function (el) { el.addEventListener('focus', function () { last = el; }); });
        // A rich editor lives in a frame: entering it takes the focus from this window, not to the textarea.
        window.addEventListener('blur', function () {
            setTimeout(function () {
                var active = document.activeElement;
                if (active && active.tagName === 'IFRAME' && body.form.contains(active)) { last = body; }
            }, 0);
        });
        document.querySelectorAll('[data-insert]').forEach(function (button) {
            button.addEventListener('click', function () {
                var rich = window.tinymce && window.tinymce.get('af-mail-body');
                if (rich && !rich.isHidden() && last !== subject) { rich.insertContent(button.dataset.insert); return; }
                var at = last.selectionStart;
                last.value = last.value.slice(0, at) + button.dataset.insert + last.value.slice(last.selectionEnd);
                last.focus();
                last.selectionStart = last.selectionEnd = at + button.dataset.insert.length;
            });
        });
    })();
    </script>
@endif
@endif
