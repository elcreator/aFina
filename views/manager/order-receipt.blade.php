{{-- On sCommerce's order page, next to its payments. No <form>: the page is one already; its inputs have no name, so saving the order does not send them. --}}
<div class="row" data-afina-receipt data-url="{{ $url }}" data-token="{{ $token }}" data-order="{{ $order }}" data-nonce="{{ $nonce }}"
     data-confirm="{{ $ui->t('receipt_confirm') }}" data-failed="{{ $ui->t('receipt_error_failed') }}" data-saved="{{ $ui->t('receipt_saved') }}" data-unsaved="{{ $ui->t('receipt_unsaved') }}">
    <div class="col-12">
        <h3>{{ $ui->t('receipt_title') }}</h3>
        <p class="text-muted">{{ $ui->t('receipt_intro') }}</p>
        <div class="d-flex flex-wrap align-items-end" style="gap:.5rem">
            <label class="mb-0">{{ $ui->t('receipt_amount') }} ({{ $currency }}) <input type="text" inputmode="decimal" size="8" value="{{ $amount }}" data-afina-amount></label>
            <label class="mb-0">{{ $ui->t('receipt_method') }}
                <select data-afina-method>
                    @foreach($methods as $code => $method)<option value="{{ $code }}">{{ $method }}</option>@endforeach
                </select>
            </label>
            <label class="mb-0">{{ $ui->t('receipt_paid_on') }} <input type="date" max="{{ $today }}" value="{{ $today }}" data-afina-paid-on></label>
            <label class="mb-0">{{ $ui->t('receipt_reference') }} <input type="text" size="18" maxlength="191" data-afina-reference></label>
            <label class="mb-0">{{ $ui->t('receipt_note') }} <input type="text" size="24" maxlength="255" data-afina-note></label>
            <button type="button" class="btn btn-sm btn-success" data-afina-record>{{ $ui->t('receipt_record') }}</button>
        </div>
        <p data-afina-message role="status" hidden></p>
        <div class="split my-3"></div>
    </div>
</div>
<script>
(function () {
    const box = document.querySelector('[data-afina-receipt]');
    const payments = document.querySelector('[data-order-payments]');
    if (!box) return;
    if (payments) payments.after(box);
    const field = function (name) { return box.querySelector('[data-afina-' + name + ']'); };
    const button = field('record');
    const order = document.getElementById('form');
    const values = function () {
        return order ? JSON.stringify(Array.from(new FormData(order), function (pair) { return [pair[0], typeof pair[1] === 'string' ? pair[1] : pair[1].name]; })) : '';
    };
    let loaded = values();
    // Editors and pickers of the page fill their fields while it loads.
    window.addEventListener('load', function () { loaded = values(); });
    const say = function (text, failed) {
        const message = field('message');
        message.hidden = false;
        message.className = failed ? 'text-danger' : 'text-success';
        message.textContent = text;
    };
    button.addEventListener('click', async function () {
        const method = field('method');
        const question = box.dataset.confirm.replace('%amount%', function () { return field('amount').value.trim(); })
            .replace('%method%', function () { return method.options[method.selectedIndex].text; });
        if (!window.confirm(values() === loaded ? question : question + '\n\n' + box.dataset.unsaved)) return;
        button.disabled = true;
        const body = new FormData();
        body.set('_token', box.dataset.token);
        body.set('order', box.dataset.order);
        body.set('nonce', box.dataset.nonce);
        body.set('amount', field('amount').value.trim());
        body.set('method', method.value);
        body.set('note', field('note').value.trim());
        body.set('paid_on', field('paid-on').value.trim());
        body.set('reference', field('reference').value.trim());
        try {
            const response = await fetch(box.dataset.url, {method: 'POST', credentials: 'same-origin', body: body, headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'}});
            const result = await response.json();
            say(result.message || box.dataset.failed, !result.success);
            if (result.success) { window.setTimeout(function () { window.location.reload(); }, 700); return; }
        } catch (e) {
            say(box.dataset.failed, true);
        }
        button.disabled = false;
    });
})();
</script>
