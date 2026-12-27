{{--
    A time zone to choose from the list of PHP. Starts empty, so a zone is never saved unseen; a stored name that is no
    longer listed (an older one such as Europe/Kiev) stays selectable. The mappings page has two of these in every row, so
    the page carries the list once and a select takes it over when it is first used. Without JavaScript the zone is typed:
    of two fields with one name PHP takes the last. View data: $name, optional $value.
--}}
@php($value = is_string($value ?? null) ? $value : '')
<select name="{{ $name }}" data-af-zones>
    <option value=""></option>
    @if($value !== '')<option value="{{ $value }}" selected>{{ $value }}</option>@endif
</select>
<noscript><input type="text" name="{{ $name }}" maxlength="64" placeholder="Europe/Bratislava" value="{{ $value }}"></noscript>
@once
    <template id="af-zones">@foreach(\DateTimeZone::listIdentifiers() as $zone)<option value="{{ $zone }}">{{ $zone }}</option>@endforeach</template>
    <script>
        (() => {
            const fill = (event) => {
                const select = event.target.closest?.('select[data-af-zones]');
                if (!select) return;
                select.removeAttribute('data-af-zones');
                const value = select.value;
                const list = document.getElementById('af-zones').content.cloneNode(true);
                if ([...list.children].some((option) => option.value === value)) select.options[1].remove();
                select.append(list);
                select.value = value;
            };
            document.addEventListener('pointerdown', fill, true);
            document.addEventListener('focusin', fill);
        })();
    </script>
@endonce
