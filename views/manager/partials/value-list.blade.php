{{--
    One condition of a rule: values chosen from a list, each shown as a tag that can be taken away. The text input is what
    is posted, separated by commas as before; without JavaScript it stays and can be typed into.
    View data: $ui, $name, $label, $value (text), $options (text by value), $other (optional: text of the choice that
    opens the input, for values the list may not know).
--}}
<div class="af-field" data-af-values>
    <span>{{ $label }}</span>
    <input type="text" name="{{ $name }}" maxlength="1000" autocomplete="off" value="{{ $value }}" placeholder="{{ $ui->t('ui_issuer_unchecked') }}" aria-label="{{ $label }}">
    <select hidden aria-label="{{ $label }}">
        <option value="" data-more="{{ $ui->t('ui_issuer_add_value') }}">{{ $ui->t('ui_issuer_unchecked') }}</option>
        <option value="*">{{ $ui->t('ui_issuer_any') }}</option>
        @foreach($options as $code => $text)<option value="{{ $code }}">{{ $text }}</option>@endforeach
        @isset($other)<option value="?">{{ $other }}</option>@endisset
    </select>
    <span class="af-tags" data-remove="{{ $ui->t('ui_issuer_remove_value') }}"></span>
</div>
@once
    <script>
        document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-af-values]').forEach((field) => {
            const [input, select, tags] = [field.querySelector('input'), field.querySelector('select'), field.querySelector('.af-tags')];
            const first = select.options[0], unchecked = first.text;
            const text = (value) => [...select.options].find((o) => o.value.toLowerCase() === value.toLowerCase())?.text ?? value;
            const show = (values) => {
                input.value = values.join(', ');
                first.text = values.length ? first.dataset.more : unchecked;
                select.value = '';
                tags.replaceChildren(...values.map((value) => {
                    const tag = document.createElement('button');
                    tag.type = 'button';
                    tag.className = 'af-badge';
                    tag.textContent = text(value) + ' ×';
                    tag.setAttribute('aria-label', tags.dataset.remove.replace(':value', text(value)));
                    tag.addEventListener('click', () => { show(values.filter((v) => v !== value)); select.focus(); });
                    return tag;
                }));
            };
            const parsed = () => input.value.split(/[\s,;]+/).filter(Boolean);
            const add = () => {
                if (select.value === '?') {
                    select.value = '';
                    input.hidden = false;
                    input.focus();
                    return;
                }
                const values = parsed().filter((v) => v !== '*' && v.toLowerCase() !== select.value.toLowerCase());
                if (select.value) show(select.value === '*' ? ['*'] : [...values, select.value]);
            };
            // Letters typed on a closed list change it at every key ("u", "uk"): only Enter or leaving the field chooses then.
            let typing = false;
            select.addEventListener('pointerdown', () => { typing = false; });
            select.addEventListener('keydown', (event) => {
                typing = event.key !== 'Enter';
                if (event.key === 'Enter' && select.value) { event.preventDefault(); add(); }
            });
            select.addEventListener('change', () => { if (!typing) add(); });
            select.addEventListener('blur', () => { typing = false; add(); });
            input.hidden = true;
            select.hidden = false;
            input.addEventListener('change', () => { input.hidden = true; show(parsed()); });
            show(parsed());
        }));
    </script>
@endonce
